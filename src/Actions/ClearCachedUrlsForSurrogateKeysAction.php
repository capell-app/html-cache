<?php

declare(strict_types=1);

namespace Capell\HtmlCache\Actions;

use Capell\Core\Models\Page;
use Capell\Core\Models\SiteDomain;
use Capell\Frontend\Support\Cache\SurrogateKeyNormalizer;
use Capell\HtmlCache\Data\EdgeCachePurgeData;
use Capell\HtmlCache\Exceptions\StoredPagesClearOverdueException;
use Capell\HtmlCache\Models\CachedModelUrl;
use Capell\HtmlCache\Support\Cache\HtmlCachePathResolver;
use Capell\HtmlCache\Support\Cache\HtmlCachePublicationGuard;
use Capell\HtmlCache\Support\Cache\HtmlCacheStore;
use Carbon\CarbonImmutable;
use Closure;
use Generator;
use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Http\Request;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsJob;
use Lorisleiva\Actions\Concerns\AsObject;
use Lorisleiva\Actions\Decorators\JobDecorator;
use RuntimeException;
use Throwable;

/**
 * Clears each address of a site once, however many records its page shows. The
 * site is fenced once, before anything is deleted: a page made from then on
 * read the new content, so it is stored while the rest is still being cleared.
 *
 * A save clears in its own process; see OutdatedStoredPages. A clear that an
 * earlier version queued works for less than a minute, then queues the rest
 * behind the jobs that wait already.
 *
 * @method static int run(array<int, string> $surrogateKeys)
 */
final class ClearCachedUrlsForSurrogateKeysAction implements ShouldBeUnique
{
    use AsFake;
    use AsJob;
    use AsObject;

    /** Well inside a worker's default timeout (60 seconds) and a queue's default retry_after (90 seconds). */
    public const int SECONDS_PER_JOB = 40;

    private const int ADDRESSES_PER_BATCH = 200;

    public bool $jobDeleteWhenMissingModels = true;

    /**
     * A clear stops by itself long before this. It only bounds one that hangs,
     * and must stay below the queue connection's retry_after on a host that
     * raised it.
     */
    public int $jobTimeout = 900;

    /** What an attempt cleared stays cleared, so the next one only does the rest. */
    public int $jobTries = 3;

    /** @var list<int> */
    public array $jobBackoff = [5, 30];

    /** The lock is released when the clear starts, so this only matters when a waiting job is lost. */
    public int $jobUniqueFor = 600;

    /**
     * Clears in this process, and gives up with a StoredPagesClearOverdueException when that takes too long.
     *
     * @param  array<int, string>  $surrogateKeys
     */
    public static function before(CarbonImmutable $deadline, array $surrogateKeys): int
    {
        return self::make()->clear($surrogateKeys, deadline: $deadline, handOver: static fn (): never => throw new StoredPagesClearOverdueException);
    }

    /**
     * @param  array<int, string>  $surrogateKeys
     */
    public function asJob(JobDecorator $job, array $surrogateKeys, int $afterId = 0, ?int $untilId = null): void
    {
        // Released before anything is read, so a change saved from here on queues a clear of its own.
        $this->releaseUniqueLock($job);

        $this->clear($surrogateKeys, $afterId, $untilId, CarbonImmutable::now()->addSeconds(self::SECONDS_PER_JOB));
    }

    /**
     * @param  array<int, string>  $surrogateKeys
     */
    public function getJobUniqueId(array $surrogateKeys, int $afterId = 0, ?int $untilId = null): string
    {
        $keys = array_values(array_unique($surrogateKeys));
        sort($keys);

        return hash('sha256', json_encode([$keys, $afterId, $untilId], JSON_THROW_ON_ERROR));
    }

    /**
     * @param  array<int, string>  $surrogateKeys
     */
    public function handle(array $surrogateKeys): int
    {
        return $this->clear($surrogateKeys);
    }

    /**
     * @param  array<int, string>  $surrogateKeys
     */
    private function queueJob(array $surrogateKeys, int $afterId = 0, ?int $untilId = null): void
    {
        try {
            self::dispatch($surrogateKeys, $afterId, $untilId);
        } catch (Throwable $throwable) {
            // The queue refused the job, so nothing waits: the next change must be able to queue one.
            $this->releaseUniqueLock(self::makeJob($surrogateKeys, $afterId, $untilId));

            throw $throwable;
        }
    }

    private function releaseUniqueLock(JobDecorator $job): void
    {
        try {
            new UniqueLock(resolve(Repository::class))->release($job);
        } catch (Throwable) {
            // An unreachable lock store must not cost the clear itself; the lock expires on its own.
        }
    }

    /**
     * An address that cannot be cleared does not keep the others: they are
     * cleared, and then the first failure is thrown.
     *
     * @param  array<int, string>  $surrogateKeys
     * @param  int  $afterId  the index row this clear got to
     * @param  int|null  $untilId  the newest index row when the site was fenced; a page noted later is fresh. Null until then
     * @param  Closure(array<int, string>, int=, int=): void|null  $handOver  takes what is left once the deadline has passed
     */
    private function clear(array $surrogateKeys, int $afterId = 0, ?int $untilId = null, ?CarbonImmutable $deadline = null, ?Closure $handOver = null): int
    {
        // Somebody waits then: nothing may run past the deadline, whether it cleared something or not.
        $givesUp = $handOver instanceof Closure;
        $handOver ??= $this->queueJob(...);
        $cleared = 0;
        $failure = null;
        $resolver = resolve(ResolveCachedUrlsForSurrogateKeysAction::class);
        $siteIds = $resolver->siteIds($surrogateKeys);
        $isOverdue = static fn (): bool => $deadline instanceof CarbonImmutable && CarbonImmutable::now()->greaterThanOrEqualTo($deadline);

        if ($untilId === null) {
            if ($siteIds !== []) {
                // A render may hold a token before either its directory or index
                // exists. Fence it even when there are no artefacts to discover.
                resolve(HtmlCachePublicationGuard::class)->invalidate(static fn (): null => null);
            }

            $untilId = $this->newestRowId($siteIds);
            $pageMorphClass = (new Page)->getMorphClass();

            $pageIds = $resolver->pageIds($surrogateKeys);
            $surrogateKeys = array_values(array_filter($surrogateKeys, static fn (string $key): bool => preg_match('/^page-\d+$/', $key) !== 1));

            foreach ($pageIds as $index => $pageId) {
                $cleared += $this->attempt(static fn (): int => ClearCachedUrlsForModelAction::run($pageMorphClass, $pageId, deadline: $givesUp ? $deadline : null), $failure);
                $left = [...array_map(static fn (int $id): string => 'page-' . $id, array_slice($pageIds, $index + 1)), ...$surrogateKeys];

                if ($left !== [] && $isOverdue()) {
                    $handOver($left);

                    return $this->finish($cleared, $failure);
                }
            }
        }

        foreach (array_chunk($this->addressRowIds($siteIds, $afterId, $untilId), self::ADDRESSES_PER_BATCH) as $rowIds) {
            $cleared += PurgeEdgeCacheAction::batch(function () use ($rowIds, $isOverdue, &$afterId, &$failure): int {
                $clearedInBatch = 0;

                foreach (CachedModelUrl::query()->whereKey($rowIds)->orderBy('id')->get() as $cachedUrl) {
                    $clearedInBatch += $this->attempt(static fn (): int => (int) ClearCachedUrlAction::run($cachedUrl, allPorts: true, prefenced: true), $failure);
                    $afterId = $cachedUrl->id;

                    if ($isOverdue()) {
                        break;
                    }
                }

                return $clearedInBatch;
            });

            if ($isOverdue()) {
                $handOver($surrogateKeys, $afterId, $untilId);

                return $this->finish($cleared, $failure);
            }
        }

        $sweptBefore = $cleared;

        foreach ($this->sweepUnindexedPages($siteIds, $failure) as $clearedPages) {
            $cleared += $clearedPages;

            // A sweep that removes nothing would be the same again, so it runs to its end.
            if (($givesUp || $cleared > $sweptBefore) && $isOverdue()) {
                $handOver($surrogateKeys, $untilId, $untilId);

                return $this->finish($cleared, $failure);
            }
        }

        $this->purgeSiteWideEdgeTags($surrogateKeys);

        return $this->finish($cleared, $failure);
    }

    private function finish(int $cleared, ?Throwable $failure): int
    {
        if ($failure instanceof Throwable) {
            throw $failure;
        }

        return $cleared;
    }

    /**
     * @param  Closure(): int  $clear
     */
    private function attempt(Closure $clear, ?Throwable &$failure): int
    {
        try {
            return $clear();
        } catch (Throwable $throwable) {
            report_if($failure instanceof Throwable, $throwable);

            $failure ??= $throwable;

            return 0;
        }
    }

    /**
     * @param  list<int>  $siteIds
     */
    private function newestRowId(array $siteIds): int
    {
        $newest = $siteIds === [] ? null : CachedModelUrl::query()->whereIn('site_id', $siteIds)->max('id');

        return is_numeric($newest) ? (int) $newest : 0;
    }

    /**
     * One index row for each address, the oldest. The others go with it.
     *
     * @param  list<int>  $siteIds
     * @return list<int>
     */
    private function addressRowIds(array $siteIds, int $afterId, int $untilId): array
    {
        if ($siteIds === [] || $afterId >= $untilId) {
            return [];
        }

        return array_values(CachedModelUrl::query()
            ->toBase()
            ->selectRaw('min(id) as address_row_id')
            ->whereIn('site_id', $siteIds)
            ->groupBy('url_hash', 'site_id', 'site_domain_id')
            ->havingRaw('min(id) > ? and min(id) <= ?', [$afterId, $untilId])
            ->orderBy('address_row_id')
            ->pluck('address_row_id')
            ->map(static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0)
            ->all());
    }

    /**
     * Pages without model dependencies never enter the URL index, and a page
     * stored just before the fence may not be in it yet.
     *
     * @param  list<int>  $siteIds
     * @return Generator<int, int> the pages cleared by each step
     */
    private function sweepUnindexedPages(array $siteIds, ?Throwable &$failure): Generator
    {
        $store = resolve(HtmlCacheStore::class);
        $paths = resolve(HtmlCachePathResolver::class);
        // Wildcard mappings have no concrete root. Their indexed request URLs
        // were cleared above; never invent an origin for unindexed port copies.
        // A domain for both http and https has a root for each.
        $domains = SiteDomain::query()->withTrashed()
            ->whereIn('site_id', $siteIds)
            ->whereNotNull('domain')
            ->get()
            ->flatMap(static fn (SiteDomain $domain): array => ($domain->getAttributes()['scheme'] ?? null) !== null
                ? [$domain]
                : [(clone $domain)->forceFill(['scheme' => 'http']), (clone $domain)->forceFill(['scheme' => 'https'])]);
        foreach ($domains as $domain) {
            if (! $paths->hasSafeKey($domain->root_url)) {
                continue;
            }

            if (! $paths->hasTrustedHost($domain->root_url)) {
                // Switched off, or no longer trusted: nothing at that host is public any more.
                $host = mb_strtolower((string) $domain->domain);

                yield $this->attempt(static function () use ($store, $host): int {
                    $result = $store->deleteHosts(static fn (string $stored): bool => $stored === $host);
                    throw_unless($result->successful(), RuntimeException::class, sprintf('Unable to clear the pages of a host the application does not trust: %s', implode(', ', $result->failures())));

                    return count($result->deletedDirectories);
                }, $failure);

                continue;
            }

            yield from $this->clearUnindexedStandardPages($domain, $store, $paths, $failure);

            foreach ($store->portDirectories($paths->directoryForSiteDomain($domain)) as $directory) {
                if (preg_match('/^~port-(\d+)\//', $directory, $matches) !== 1
                    || ! CanClearHtmlCachePortCopyAction::run(Request::create($domain->scheme . '://' . $domain->domain . ':' . $matches[1] . '/'), $domain, entireMount: true)) {
                    continue;
                }

                $files = $store->allFiles($directory);
                if ($files !== []) {
                    $store->deleteDirectory($directory);

                    yield count(array_filter($files, static fn (string $file): bool => str_ends_with($file, '.html')));
                }
            }
        }
    }

    /**
     * URL clears never purge the site- or lang- tags every response carries,
     * so a site or language invalidation sends them here, once. That also
     * reaches edge copies of pages that never entered the URL index.
     *
     * @param  array<int, string>  $surrogateKeys
     */
    private function purgeSiteWideEdgeTags(array $surrogateKeys): void
    {
        $tags = array_values(array_filter(
            SurrogateKeyNormalizer::normalize($surrogateKeys),
            static fn (string $key): bool => preg_match('/^(?:site-\d+|lang-[A-Za-z0-9_-]+)$/', $key) === 1,
        ));

        if ($tags !== []) {
            PurgeEdgeCacheAction::dispatchAfterCommit(new EdgeCachePurgeData(tags: $tags));
        }
    }

    /**
     * @return Generator<int, int>
     */
    private function clearUnindexedStandardPages(SiteDomain $domain, HtmlCacheStore $store, HtmlCachePathResolver $paths, ?Throwable &$failure): Generator
    {
        $origin = Request::create($domain->root_url);
        if ($paths->nonStandardPortForRequest($origin) !== null) {
            return;
        }

        $root = $paths->rootForRequest($origin, $domain);
        $directory = $paths->directoryForSiteDomain($domain);
        $files = $store->allFiles($directory);
        if ($directory !== $root) {
            // A mounted homepage is beside its directory: /selected -> selected.html.
            $homepage = $paths->pathForRequestUrl($domain->full_url, $domain);
            foreach ($store->files(dirname($homepage)) as $file) {
                if ($this->isHomepageArtefact($file, $homepage)) {
                    $files[] = $file;
                }
            }
        }

        $mounts = [];
        foreach (SiteDomain::query()->withTrashed()->where('domain', $domain->domain)->get() as $mount) {
            if ($paths->rootForRequest(Request::create($mount->root_url), $mount) === $root) {
                $mounts[$paths->directoryForSiteDomain($mount)] = $paths->pathForRequestUrl($mount->full_url, $mount);
            }
        }

        uksort($mounts, static fn (string $left, string $right): int => strlen($right) <=> strlen($left));

        // One instance for the whole sweep: it loads the host's domains and index once.
        $canClear = CanClearHtmlCachePortCopyAction::make();

        foreach (array_unique($files) as $file) {
            if (! $store->isSafePagePath($file, $root)) {
                continue;
            }

            $relative = substr($file, strlen($root) + 1);
            $pagePath = preg_replace('/(?:~f?[a-f0-9]{16})?(?:\.404)?\.(?:html|json|xml)(?:\.fragments\.json)?$/', '', $relative) ?? $relative;
            foreach ($mounts as $mountDirectory => $homepage) {
                if (! str_starts_with($file, $mountDirectory . '/') && ! $this->isHomepageArtefact($file, $homepage)) {
                    continue;
                }

                // Suffix-looking mount names are literal URL bytes. Never strip
                // /neighbour.404.html back into the root site's /neighbour.
                $mountPath = substr($mountDirectory, strlen($root) + 1);
                if ($mountPath !== '' && $pagePath !== $mountPath && ! str_starts_with($pagePath, $mountPath . '/')) {
                    $pagePath = $mountPath;
                }

                break;
            }

            $path = implode('/', array_map(rawurlencode(...), explode('/', $pagePath)));
            $request = Request::create($origin->getSchemeAndHttpHost() . '/' . $path);
            // A nested mount can belong to another site on the same origin.
            if ($canClear->handle($request, $domain)) {
                yield $this->attempt(static fn (): int => (int) ($store->deletePage($file, $root, prefenced: true) && str_ends_with($file, '.html')), $failure);
            } else {
                yield 0;
            }
        }
    }

    private function isHomepageArtefact(string $file, string $homepage): bool
    {
        $stem = substr($homepage, 0, -strlen('.html'));

        return preg_match('/^' . preg_quote($stem, '/') . '(?:~f?[a-f0-9]{16})?(?:\.404)?\.(?:html|json|xml)(?:\.fragments\.json)?$/', $file) === 1;
    }
}
