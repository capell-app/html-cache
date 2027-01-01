<?php

declare(strict_types=1);

namespace Capell\HtmlCache\Actions;

use Capell\Admin\Support\SiteScope;
use Capell\Core\Actions\ResolvePublicPageableMorphTypesAction;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\HtmlCache\Data\HtmlCacheRequestMetricsData;
use Capell\HtmlCache\Data\UncachedPageData;
use Capell\HtmlCache\Data\UncachedPagesData;
use Capell\HtmlCache\Models\CachedModelUrl;
use Capell\HtmlCache\Models\StaleCachedUrl;
use Capell\HtmlCache\Support\Cache\HtmlCachePathResolver;
use Capell\HtmlCache\Support\Telemetry\HtmlCacheRequestObservationStore;
use Illuminate\Contracts\Database\Eloquent\Builder as BuilderContract;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\LazyCollection;
use InvalidArgumentException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use RuntimeException;
use Throwable;

/**
 * @phpstan-type MissingCopy array{pageUrlId: int, siteDomainId: int|null, url: string, urlHash: string, path: string|null, issues: list<string>, metrics: HtmlCacheRequestMetricsData|null}
 *
 * @method static UncachedPagesData run(int $page = 1)
 */
final class BuildUncachedPagesAction
{
    use AsFake;
    use AsObject;

    public const int PER_PAGE = 50;

    private const int CHUNK = 100;

    public function handle(int $page = 1): UncachedPagesData
    {
        $missing = $this->withoutStoredCopy();
        usort($missing, static fn (array $left, array $right): int => UncachedPagesData::slowestFirst(
            $left['metrics']?->lastRenderMilliseconds,
            $left['url'],
            $right['metrics']?->lastRenderMilliseconds,
            $right['url'],
        ));

        $total = count($missing);
        $page = max(1, min($page, (int) ceil($total / self::PER_PAGE)));

        return new UncachedPagesData(
            pages: $this->describe(array_slice($missing, ($page - 1) * self::PER_PAGE, self::PER_PAGE)),
            total: $total,
            page: $page,
            perPage: self::PER_PAGE,
        );
    }

    /**
     * Every address without a usable copy. Only the file and the recorded time are looked at here, because this goes
     * through all pages of the sites. What is said about a page is looked up for those that are shown.
     *
     * @return list<MissingCopy>
     */
    private function withoutStoredCopy(): array
    {
        $missing = [];

        foreach ($this->publicAddresses()->lazy(self::CHUNK)->chunk(self::CHUNK) as $pageUrls) {
            $observed = [];

            foreach ($pageUrls as $pageUrl) {
                $domains = $this->domains($pageUrl);

                if ($domains->isEmpty()) {
                    $missing['missing-domain:' . $pageUrl->id] = [
                        'pageUrlId' => $pageUrl->id, 'siteDomainId' => null, 'url' => $pageUrl->url,
                        'urlHash' => '', 'path' => null, 'issues' => [], 'metrics' => null,
                    ];

                    continue;
                }

                foreach ($domains as $domain) {
                    $pageUrl->setRelation('siteDomain', $domain);
                    $request = Request::create($pageUrl->fullUrl());
                    [$path, $issues] = $this->inspectFile($request, $domain);

                    if ($issues === []) {
                        continue;
                    }

                    $url = $request->getUri();
                    $missing[$url] = [
                        'pageUrlId' => $pageUrl->id, 'siteDomainId' => $domain->id, 'url' => $url,
                        'urlHash' => CachedModelUrl::hashUrl($url), 'path' => $path, 'issues' => $issues, 'metrics' => null,
                    ];
                    $observed[HtmlCacheRequestObservationStore::pageUrlHash($pageUrl)] = $url;
                }
            }

            foreach ($this->metrics(array_keys($observed), $pageUrls) as $hash => $metrics) {
                $url = $observed[$hash] ?? null;

                if ($url !== null && isset($missing[$url])) {
                    $missing[$url]['metrics'] = $metrics;
                }
            }
        }

        return array_values($missing);
    }

    /**
     * @param  list<string>  $hashes
     * @param  LazyCollection<int, PageUrl>  $pageUrls
     * @return array<string, HtmlCacheRequestMetricsData>
     */
    private function metrics(array $hashes, LazyCollection $pageUrls): array
    {
        try {
            return resolve(HtmlCacheRequestObservationStore::class)->readMany(
                $hashes,
                array_values($pageUrls->map(static fn (PageUrl $pageUrl): int => (int) $pageUrl->site_id)->unique()->all()),
                array_values($pageUrls->map(static fn (PageUrl $pageUrl): int => (int) $pageUrl->language_id)->unique()->all()),
            );
        } catch (Throwable $throwable) {
            // The list is still right without the measured times.
            report($throwable);

            return [];
        }
    }

    /** @return Builder<PageUrl> */
    private function publicAddresses(): Builder
    {
        return SiteScope::applyForCurrentActor(PageUrl::query(), denyWhenMissingActor: true)
            ->enabled()
            ->whereHas('site', fn (Builder $site): Builder => $site->enabled())
            // The types are named, because an uninstalled extension leaves its addresses behind and its type has no class.
            ->whereHasMorph('pageable', ResolvePublicPageableMorphTypesAction::run(), fn (BuilderContract $page): BuilderContract => $page
                ->whereIn('blueprint_id', Blueprint::query()->enabled()->accessible()->select('id'))
                // A draft or a page whose date has not come has nothing to store yet.
                ->publishedDate())
            ->with('site.siteDomains')
            ->orderBy('id');
    }

    /** @return Collection<int, SiteDomain> */
    private function domains(PageUrl $pageUrl): Collection
    {
        throw_unless($pageUrl->site instanceof Site, RuntimeException::class, 'The public URL no longer has an accessible site.');

        return $pageUrl->site->siteDomains->where('status', true)->where('language_id', $pageUrl->language_id);
    }

    /** @return array{string|null, list<string>} the path of the copy, and what is wrong with it */
    private function inspectFile(Request $request, SiteDomain $domain): array
    {
        try {
            $path = resolve(HtmlCachePathResolver::class)->pathForRequestUrl($request, $domain);

            return [$path, $this->entryReasons(Storage::disk('page_cache'), $path)];
        } catch (InvalidArgumentException) {
            return [null, ['unsafe_request_path']];
        } catch (Throwable) {
            return [null, ['cache_inspection_failed']];
        }
    }

    /**
     * @param  list<MissingCopy>  $rows
     * @return list<UncachedPageData>
     */
    private function describe(array $rows): array
    {
        $pageUrls = PageUrl::query()->with(['site.siteDomains', 'pageable'])->findMany(array_column($rows, 'pageUrlId'))->keyBy('id');
        $hashes = array_values(array_filter(array_column($rows, 'urlHash')));
        $refreshes = StaleCachedUrl::query()->whereIn('url_hash', $hashes)->oldest('updated_at')->oldest('id')->get()
            ->keyBy(static fn (StaleCachedUrl $stale): string => $stale->url_hash . ':' . $stale->site_id . ':' . $stale->language_id);
        // Hit batches update every dependency row; summing would count each hit repeatedly.
        $copies = CachedModelUrl::query()->whereIn('url_hash', $hashes)
            ->selectRaw('url_hash, site_id, language_id, MAX(hit_count) as hit_count, MAX(cached_at) as cached_at')
            ->groupBy('url_hash', 'site_id', 'language_id')->get()
            ->keyBy(static fn (CachedModelUrl $cached): string => $cached->url_hash . ':' . $cached->site_id . ':' . $cached->language_id);
        $described = [];

        foreach ($rows as $row) {
            $pageUrl = $pageUrls->get($row['pageUrlId']);

            // Removed since the addresses were read.
            if (! $pageUrl instanceof PageUrl || ! $pageUrl->site instanceof Site) {
                continue;
            }

            $key = $row['urlHash'] . ':' . $pageUrl->site_id . ':' . $pageUrl->language_id;
            $described[] = $this->describeRow($row, $pageUrl, $pageUrl->site, $refreshes->get($key), $copies->get($key));
        }

        return $described;
    }

    /** @param MissingCopy $row */
    private function describeRow(array $row, PageUrl $pageUrl, Site $site, ?StaleCachedUrl $refresh, ?CachedModelUrl $copy): UncachedPageData
    {
        $domain = $site->siteDomains->firstWhere('id', $row['siteDomainId']);

        if (! $domain instanceof SiteDomain) {
            return new UncachedPageData($pageUrl->id, $pageUrl->url, $site->name, ['missing_site_domain'], null, null, null, 0);
        }

        $pageUrl->setRelation('siteDomain', $domain);
        $report = BuildAnonymousHtmlCacheEligibilityReportAction::run(Request::create($row['url']), pageUrl: $pageUrl, inspectCacheState: false, readMetrics: false);
        $metrics = $row['metrics'];
        $issues = $row['issues'];

        if (! $refresh instanceof StaleCachedUrl) {
            $issues[] = 'no_recorded_attempt';
        } elseif ($row['path'] !== null && $refresh->cache_path !== null && $refresh->cache_path !== $row['path']) {
            $issues[] = 'cache_path_mismatch';
        }

        return new UncachedPageData(
            pageUrlId: $pageUrl->id,
            url: $row['url'],
            site: $site->name,
            reasons: $report->reasonCodes(),
            refreshStatus: $refresh?->status,
            lastError: $refresh?->last_error,
            lastCachedAt: $copy?->cached_at?->toIso8601String(),
            cachedHits: (int) ($copy->hit_count ?? 0),
            lastRenderMilliseconds: $metrics?->lastRenderMilliseconds,
            hitRate: $metrics?->hitRate,
            cacheIssues: $issues,
            metricsObservedSince: $metrics?->observedSince,
        );
    }

    /** @return list<string> */
    private function entryReasons(Filesystem $disk, string $path): array
    {
        if (! $disk->exists($path)) {
            return ['cache_entry_missing'];
        }

        $reasons = [];
        $ttl = config('capell-html-cache.filesystem_ttl_seconds', config('capell-html-cache.cache_ttl', 3600));
        $ttl = is_numeric($ttl) ? max(0, (int) $ttl) : 3600;
        if ($ttl > 0 && $disk->lastModified($path) <= now()->subSeconds($ttl)->timestamp) {
            $reasons[] = 'cache_entry_expired';
        }

        if ($disk->size($path) === 0) {
            $reasons[] = 'cache_entry_empty';
        }

        return $reasons;
    }
}
