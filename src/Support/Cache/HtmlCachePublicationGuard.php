<?php

declare(strict_types=1);

namespace Capell\HtmlCache\Support\Cache;

use Capell\Core\Actions\PublicRead\PublishPublicArtefactAction;
use Capell\Core\Contracts\PublicRead\PublicArtefactFence;
use Capell\Core\Data\PublicRead\PublicReadStampData;
use Capell\Core\Exceptions\SiteDomainNotFoundException;
use Capell\Core\Exceptions\UrlSiteDomainNotFoundException;
use Capell\Core\Models\Site;
use Capell\Core\Support\Database\RuntimeSchemaState;
use Capell\Core\Support\PublicRead\PublicArtefactPermit;
use Capell\Frontend\Support\Loader\SiteLoader;
use Capell\Frontend\Support\Loader\SiteResolver;
use Capell\HtmlCache\Models\HtmlCacheModelWithdrawal;
use Capell\HtmlCache\Support\StoredPagesSwitch;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Override;
use RuntimeException;
use Throwable;

/**
 * Rendering happens outside the lock. Only publication and hard invalidation
 * share it, so a render started before withdrawal cannot restore deleted HTML.
 * The lock lives outside the page directory and has no expiring lease.
 */
final class HtmlCachePublicationGuard implements PublicArtefactFence
{
    public const string REQUEST_TOKEN_ATTRIBUTE = 'capell.html_cache.publication_token';

    public const string REQUEST_SITE_ATTRIBUTE = 'capell.html_cache.publication_site';

    public const string REJECTED_ATTRIBUTE = 'capell.html_cache.publication_rejected';

    /** Model keys ("morph:id") a render retrieved, so publication can refuse renders of withdrawn models. */
    public const string RENDERED_MODELS_ATTRIBUTE = 'capell.html_cache.rendered_models';

    /** Access Gate's answer whether the page may be stored, for its own listener too: a Closure(bool=): bool. True reads its rules again. */
    private const string PAGE_MAY_BE_STORED_ATTRIBUTE = 'access_gate.page_may_be_stored';

    private const string PAGE_MAY_BE_STORED = 'capell.access-gate.page-may-be-stored';

    /** The rules a page was rendered under when they change at a known moment, so that no disk copy of it may be made. */
    private const string TIME_BOUNDED_STAMP_ATTRIBUTE = 'capell.html_cache.time_bounded_stamp';

    private const string STAMP_SEPARATOR = '#';

    private const int MODEL_KEY_CHUNK = 500;

    private bool $withdrawalsInstalled = false;

    private bool $withdrawalsProbed = false;

    /** @var Collection<int, Site>|null The sites a request can resolve to, read once per guard (scoped to one request). */
    private ?Collection $sites = null;

    /** @var array<string, true> */
    private static array $heldLocks = [];

    /** @var resource|null The lock handle while exclusive() runs. */
    private mixed $exclusiveHandle = null;

    /** The withdrawal scope for a URL: every query variant of one host and path. */
    public static function urlKey(Request $request): string
    {
        return hash('sha256', mb_strtolower($request->getHost()) . '/' . trim($request->path(), '/'));
    }

    public static function urlKeyForUrl(string $url): string
    {
        return self::urlKey(Request::create($url));
    }

    public static function modelKey(string $morphClass, int|string $modelKey): string
    {
        return $morphClass . ':' . $modelKey;
    }

    /** @return list<string> the models a render retrieved; see RENDERED_MODELS_ATTRIBUTE */
    public static function renderedModelKeys(Request $request): array
    {
        $renderedModels = $request->attributes->get(self::RENDERED_MODELS_ATTRIBUTE, []);

        return is_array($renderedModels) ? array_values(array_filter($renderedModels, is_string(...))) : [];
    }

    public function capture(Request $request): ?string
    {
        if ($request->attributes->has(self::REQUEST_TOKEN_ATTRIBUTE)) {
            return $this->token($request);
        }

        // The revision fence is taken first, before anything renders. The site
        // is then resolved from the request, because capture runs ahead of the
        // frontend: another site's schedule must not bound this site's stamp.
        $token = $this->snapshot(self::urlKey($request));
        $mayBeStored = $this->askAccessGate();
        $siteId = $this->requestSiteId($request);
        $token = $token === null ? null : $token . self::STAMP_SEPARATOR . PublicReadDiskCopyPolicy::buildKey($siteId);
        $stamp = PublicReadDiskCopyPolicy::stamp($siteId);

        $request->attributes->set(self::REQUEST_TOKEN_ATTRIBUTE, $token);

        if ($stamp?->validUntil instanceof CarbonImmutable) {
            $request->attributes->set(self::TIME_BOUNDED_STAMP_ATTRIBUTE, $stamp);
        }

        if ($mayBeStored instanceof Closure) {
            $request->attributes->set(self::PAGE_MAY_BE_STORED_ATTRIBUTE, $mayBeStored);
        }

        return $token;
    }

    /**
     * Whether a page may still go out to shared caches with a public header of
     * its own. It was not stored here, so nothing asked Access Gate since it
     * was made: its rules are read once more. False when they changed or
     * cannot be read.
     */
    public function mayStayPublic(Request $request): bool
    {
        try {
            $answer = $request->attributes->get(self::PAGE_MAY_BE_STORED_ATTRIBUTE) ?? $this->askAccessGate();

            return ! $answer instanceof Closure || $answer(true) === true;
        } catch (Throwable $throwable) {
            UnwritableFolder::report($throwable);

            return false;
        }
    }

    /**
     * The moment before which every copy of this page has to be gone, for a page
     * that is not stored here only because its rules change then. Null when it
     * may not be kept at all: the rules or the content changed while it was made,
     * or they cannot be read. The same questions publish() asks before it writes.
     */
    public function publicUntil(Request $request): ?CarbonImmutable
    {
        $token = $this->token($request);
        $builtUnder = $request->attributes->get(self::TIME_BOUNDED_STAMP_ATTRIBUTE);

        if ($token === null || ! $builtUnder instanceof PublicReadStampData) {
            return null;
        }

        try {
            // Answered from the reading the fresh stamp makes.
            $mayBeStored = $this->askAccessGate();
            $fresh = PublicReadDiskCopyPolicy::freshStamp($this->requestSiteId($request));

            return $fresh?->key() === $builtUnder->key()
                && (! $mayBeStored instanceof Closure || $mayBeStored() === true)
                && $this->snapshot(self::urlKey($request)) === explode(self::STAMP_SEPARATOR, $token, 2)[0]
                    ? $builtUnder->validUntil
                    : null;
        } catch (Throwable $throwable) {
            UnwritableFolder::report($throwable);

            return null;
        }
    }

    public function token(Request $request): ?string
    {
        $token = $request->attributes->get(self::REQUEST_TOKEN_ATTRIBUTE);

        return is_string($token) ? $token : null;
    }

    /** The newest model withdrawal when this request began to be rendered, or null when nothing was noted then. */
    public function withdrawalsBefore(Request $request): ?int
    {
        $sequence = explode('|', explode(self::STAMP_SEPARATOR, $this->token($request) ?? '', 2)[0], 4)[3] ?? null;

        return is_numeric($sequence) ? (int) $sequence : null;
    }

    /** The newest model withdrawal there is now. */
    public function withdrawalSequence(): int
    {
        if (! $this->withdrawalsInstalled()) {
            return 0;
        }

        $sequence = HtmlCacheModelWithdrawal::query()->max('id');

        return is_numeric($sequence) ? (int) $sequence : 0;
    }

    /**
     * A token binds the site-wide generation, the URL's withdrawal counter when
     * a URL is given, and the model withdrawal sequence. A targeted withdrawal
     * advances only the counters of the URLs it removes and the sequence of the
     * models it withdraws, so it rejects renders of those URLs and renders that
     * retrieved those models without rejecting any other publish.
     */
    public function snapshot(?string $urlKey = null): ?string
    {
        try {
            return $this->locked(function ($handle) use ($urlKey): string {
                $generation = $this->generation($handle);

                return implode('|', [
                    $generation,
                    $urlKey ?? '',
                    $urlKey === null ? '' : (string) ($this->urlCounters()[$urlKey] ?? 0),
                    (string) $this->withdrawalSequence(),
                ]);
            });
        } catch (Throwable $throwable) {
            UnwritableFolder::report($throwable);

            return null;
        }
    }

    /**
     * Publishes through Core's PublishPublicArtefactAction, the one fenced
     * path for copies served without Laravel: under this guard's lock (the
     * lock every withdrawal holds) it checks the public-read stamp the render
     * was built under against a fresh one (refusing changed or time-bounded
     * rules), then this guard's own generation and URL counter, then writes
     * with the permit the page cache store requires.
     *
     * @param  Closure(PublicArtefactPermit): bool  $publish
     * @param  list<string>  $renderedModelKeys  models the render retrieved; see modelKey()
     */
    public function publish(?string $token, Closure $publish, array $renderedModelKeys = []): bool
    {
        if ($token === null || StoredPagesSwitch::extensionIsOff()) {
            return false;
        }

        $parts = explode(self::STAMP_SEPARATOR, $token, 2);
        $builtUnder = PublicReadStampData::fromKey($parts[1] ?? '');
        // Answered under the lock, from the reading Core's fresh stamp makes there.
        $mayBeStored = $this->askAccessGate();

        try {
            return PublishPublicArtefactAction::run($this, PublicReadDiskCopyPolicy::siteId(), $builtUnder, [], function (PublicArtefactPermit $permit) use ($parts, $publish, $renderedModelKeys, $mayBeStored): bool {
                if ($mayBeStored instanceof Closure && $mayBeStored() !== true) {
                    return false;
                }

                [$generation, $urlKey, $counter, $sequence] = array_pad(explode('|', $parts[0], 4), 4, null);

                $handle = $this->exclusiveHandle;

                if ($handle === null) {
                    throw new RuntimeException('HTML cache copies are published only under the publication guard lock.');
                }

                if (! hash_equals($this->generation($handle), (string) $generation)) {
                    return false;
                }

                if ($urlKey !== null && $urlKey !== '' && (string) ($this->urlCounters()[$urlKey] ?? 0) !== $counter) {
                    return false;
                }

                // Tokens from before model fencing carry no sequence; treat them as the oldest.
                if ($this->anyWithdrawnAfter($renderedModelKeys, is_numeric($sequence) ? (int) $sequence : 0)) {
                    return false;
                }

                // A page is worth storing without the note; the failure is still reported.
                rescue(static fn () => PublicFilesNote::write(resolve(HtmlCacheStore::class)->root()));

                return $publish($permit);
            });
        } catch (Throwable $throwable) {
            UnwritableFolder::report($throwable);

            return false;
        }
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $invalidate
     * @return T
     */
    public function invalidate(Closure $invalidate): mixed
    {
        return $this->locked(function ($handle) use ($invalidate): mixed {
            $this->rotate($handle);

            return $invalidate();
        });
    }

    /**
     * Withdraw one URL's artefacts under the lock, advancing the site-wide
     * generation only when something was actually removed.
     *
     * The generation exists so a render that started before a withdrawal cannot
     * republish what the withdrawal removed. An empty disk does not prove no
     * render of this URL is in flight: one may have captured its token and not
     * yet written. So a no-op withdrawal still advances this URL's counter,
     * rejecting its in-flight renders, without rotating the site-wide
     * generation, which would reject every concurrent publish. Per-request
     * retirements of non-HTML and redirect responses starved stale refreshes
     * exactly that way.
     *
     * Data changes keep using invalidate(): a render that read the old data may
     * be running for any URL. A null key withdraws without fencing anything
     * when nothing was removed; use it only for cleanup that follows this
     * caller's own guarded publish of the same URL.
     *
     * @param  Closure(): bool  $withdraw
     */
    public function withdraw(?string $urlKey, Closure $withdraw): bool
    {
        return $this->locked(function ($handle) use ($urlKey, $withdraw): bool {
            try {
                $removed = $withdraw();
            } catch (Throwable $throwable) {
                // A partial deletion is unknowable; stay conservative.
                $this->rotate($handle);

                throw $throwable;
            }

            if ($removed) {
                $this->rotate($handle);
            } elseif ($urlKey !== null) {
                $counters = $this->urlCounters();
                $counters[$urlKey] = ($counters[$urlKey] ?? 0) + 1;
                $this->writeUrlCounters($counters);
            }

            return $removed;
        });
    }

    /**
     * Fence a targeted withdrawal without rotating the site-wide generation.
     *
     * Each model key records a withdrawal whose sequence is newer than every
     * token captured so far, rejecting renders that retrieved that model
     * before the withdrawal, and whose time lets a dependency index recorded
     * late detect that its page may hold withdrawn content. Each URL key's
     * counter advances, rejecting renders of that URL holding an older token.
     * Renders of other URLs that did not retrieve the models still publish.
     *
     * @param  list<string>  $urlKeys  see urlKey()
     * @param  list<string>  $modelKeys  see modelKey()
     */
    public function fence(array $urlKeys, array $modelKeys = []): void
    {
        if ($modelKeys !== []) {
            if (! $this->withdrawalsInstalled()) {
                throw new RuntimeException('The HTML cache model withdrawal table is not installed.');
            }

            $withdrawnAt = CarbonImmutable::now();
            foreach (array_chunk(array_values(array_unique($modelKeys)), self::MODEL_KEY_CHUNK) as $chunk) {
                HtmlCacheModelWithdrawal::query()->insert(array_map(
                    static fn (string $modelKey): array => ['model_key' => $modelKey, 'withdrawn_at' => $withdrawnAt],
                    $chunk,
                ));
            }
        }

        if ($urlKeys === []) {
            return;
        }

        $this->locked(function () use ($urlKeys): void {
            $counters = $this->urlCounters();
            foreach (array_unique($urlKeys) as $urlKey) {
                $counters[$urlKey] = ($counters[$urlKey] ?? 0) + 1;
            }

            $this->writeUrlCounters($counters);
        });
    }

    public function withdrawalsInstalled(): bool
    {
        if ($this->withdrawalsInstalled) {
            return true;
        }

        // Only a positive answer is remembered: an installed table does not
        // disappear. The first answer comes from the request's shared schema
        // probe (migrations forget it); every later one is read afresh, so a
        // table installed meanwhile is found. A probe that fails throws.
        $installed = resolve(RuntimeSchemaState::class)->hasTableOrFail(
            (new HtmlCacheModelWithdrawal)->getTable(),
            refresh: $this->withdrawalsProbed,
        );
        $this->withdrawalsProbed = true;

        return $this->withdrawalsInstalled = $installed;
    }

    /**
     * Delete artefacts that fence() has already protected, under the lock and
     * without rotating the site-wide generation. A failure part-way through is
     * unknowable, so it rotates to stay conservative.
     *
     * @param  Closure(): bool  $withdraw
     */
    public function withdrawFenced(Closure $withdraw): bool
    {
        return $this->locked(function ($handle) use ($withdraw): bool {
            try {
                return $withdraw();
            } catch (Throwable $throwable) {
                $this->rotate($handle);

                throw $throwable;
            }
        });
    }

    /**
     * Whether any of the models was withdrawn at or after the given time.
     *
     * @param  list<string>  $modelKeys  see modelKey()
     */
    public function anyWithdrawnSince(array $modelKeys, CarbonInterface $since): bool
    {
        if ($modelKeys === [] || ! $this->withdrawalsInstalled()) {
            return false;
        }

        return array_any(array_chunk(array_values(array_unique($modelKeys)), self::MODEL_KEY_CHUNK), fn ($chunk) => HtmlCacheModelWithdrawal::query()->whereIn('model_key', $chunk)->where('withdrawn_at', '>=', $since)->exists());
    }

    public function lockPath(): string
    {
        $root = Storage::disk('page_cache')->path('');
        File::ensureDirectoryExists($root, 0775, true);
        $root = realpath($root);

        if ($root === false) {
            throw new RuntimeException('Unable to resolve the HTML cache directory.');
        }

        $configuredPath = config('capell-html-cache.deployment.publication_lock_path');

        if (config('capell-html-cache.deployment.shared_page_cache', false) === true
            && (! is_string($configuredPath) || $configuredPath === '')) {
            throw new RuntimeException('A shared HTML cache requires a shared publication_lock_path outside the page cache directory.');
        }

        $path = is_string($configuredPath) && $configuredPath !== ''
            ? $configuredPath
            : storage_path('framework/cache/html-cache-publication/' . hash('sha256', $root) . '.lock');

        File::ensureDirectoryExists(dirname($path), 0775, true);
        $parent = realpath(dirname($path));
        $existingPath = realpath($path);

        if ($parent === false || ($existingPath === false && is_link($path))) {
            throw new RuntimeException('Unable to resolve the HTML cache publication lock.');
        }

        $path = $existingPath !== false ? $existingPath : $parent . '/' . basename($path);

        if (str_starts_with(rtrim($path, '/'), rtrim($root, '/') . '/') || $path === rtrim($root, '/')) {
            throw new RuntimeException('The HTML cache publication lock must be outside the page cache directory.');
        }

        return $path;
    }

    #[Override]
    public function exclusive(Closure $callback): mixed
    {
        return $this->locked(function ($handle) use ($callback): mixed {
            $this->exclusiveHandle = $handle;

            try {
                return $callback();
            } finally {
                $this->exclusiveHandle = null;
            }
        });
    }

    #[Override]
    public function fenceIdentity(): string
    {
        return 'html-cache:' . $this->lockPath();
    }

    /**
     * Whether any of the models was withdrawn after the render that noted this sequence began. Exact, and free of clocks.
     *
     * @param  list<string>  $modelKeys  see modelKey()
     */
    public function anyWithdrawnAfter(array $modelKeys, int $sequence): bool
    {
        if ($modelKeys === [] || ! $this->withdrawalsInstalled()) {
            return false;
        }

        return array_any(array_chunk(array_values(array_unique($modelKeys)), self::MODEL_KEY_CHUNK), fn ($chunk) => HtmlCacheModelWithdrawal::query()->whereIn('model_key', $chunk)->where('id', '>', $sequence)->exists());
    }

    /** Access Gate is optional, so its question is found by name. Null without it, or with a version that asks by itself. */
    private function askAccessGate(): ?Closure
    {
        if (! app()->bound(self::PAGE_MAY_BE_STORED)) {
            return null;
        }

        $ask = app()->make(self::PAGE_MAY_BE_STORED);
        $answer = $ask instanceof Closure ? $ask() : null;

        return $answer instanceof Closure ? $answer : static fn (): bool => false;
    }

    /** The site the request is served by, retained on the request so the stamp and the publish agree. */
    private function requestSiteId(Request $request): ?int
    {
        if ($request->attributes->has(self::REQUEST_SITE_ATTRIBUTE)) {
            $retained = $request->attributes->get(self::REQUEST_SITE_ATTRIBUTE);

            return is_int($retained) ? $retained : null;
        }

        $siteId = PublicReadDiskCopyPolicy::siteId();

        if ($siteId === null) {
            try {
                [$site] = SiteResolver::resolve($request->fullUrl(), $this->sites ??= SiteLoader::getSites());
                $key = $site instanceof Site ? $site->getKey() : null;
                $siteId = is_int($key) ? $key : null;
            } catch (SiteDomainNotFoundException|UrlSiteDomainNotFoundException) {
                // An address with no site keeps the all-sites stamp, which is the stricter one.
                $siteId = null;
            } catch (Throwable $throwable) {
                // A site that cannot be loaded is a configuration fault to fix, so it is reported;
                // the request keeps the all-sites stamp.
                UnwritableFolder::report($throwable);

                $siteId = null;
            }
        }

        $request->attributes->set(self::REQUEST_SITE_ATTRIBUTE, $siteId);

        return $siteId;
    }

    /**
     * @template T
     *
     * @param  Closure(resource): T  $operation
     * @return T
     */
    private function locked(Closure $operation): mixed
    {
        $lockPath = $this->lockPath();

        $identity = null;
        // The lock-file prune can remove an unused root's lock while this process waits on it;
        // the handle then locks an inode nobody else shares, so it reopens, a bounded number of times.
        $handle = HtmlCacheLockFile::lock($lockPath, true, 'HTML cache publication lock', static function (mixed $handle) use (&$identity): void {
            $metadata = fstat($handle);

            if ($metadata === false) {
                throw new RuntimeException('Unable to identify the HTML cache publication lock.');
            }

            $identity = $metadata['dev'] . ':' . $metadata['ino'];

            // A second handle to our own locked inode blocks forever. Refuse
            // nested publication/invalidation, including across guard instances.
            if (isset(self::$heldLocks[$identity])) {
                throw new RuntimeException('Cannot reacquire the HTML cache publication lock within the same operation.');
            }
        });

        if (! is_resource($handle) || ! is_string($identity)) {
            if (is_resource($handle)) {
                flock($handle, LOCK_UN);
                fclose($handle);
            }

            throw new RuntimeException('Unable to acquire the HTML cache publication lock.');
        }

        self::$heldLocks[$identity] = true;

        try {
            return $operation($handle);
        } finally {
            unset(self::$heldLocks[$identity]);
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /** @param resource $handle */
    private function generation(mixed $handle): string
    {
        rewind($handle);
        $token = stream_get_contents($handle);

        if ($token === '') {
            return $this->rotate($handle);
        }

        if (! is_string($token) || preg_match('/^[a-f0-9]{64}$/D', $token) !== 1) {
            throw new RuntimeException('The HTML cache publication generation is unreadable.');
        }

        return $token;
    }

    /** @return array<string, int> */
    private function urlCounters(): array
    {
        $path = $this->lockPath() . '.urls';
        $decoded = is_file($path) ? json_decode((string) file_get_contents($path), true) : [];

        return is_array($decoded) ? array_filter($decoded, is_int(...)) : [];
    }

    /** @param array<string, int> $counters */
    private function writeUrlCounters(array $counters): void
    {
        $path = $this->lockPath() . '.urls';

        if ($counters === []) {
            if (is_file($path) && ! unlink($path)) {
                throw new RuntimeException('Unable to reset the HTML cache URL withdrawal counters.');
            }

            return;
        }

        // Replace atomically: a torn file would read as empty and re-validate old tokens.
        $temporary = $path . '.' . bin2hex(random_bytes(4));
        if (file_put_contents($temporary, json_encode($counters, JSON_THROW_ON_ERROR)) === false || ! rename($temporary, $path)) {
            @unlink($temporary);

            throw new RuntimeException('Unable to record the HTML cache URL withdrawal counters.');
        }
    }

    /** @param resource $handle */
    private function rotate(mixed $handle): string
    {
        // A new generation already rejects every older token, so per-URL
        // counters restart; this keeps the counter file bounded.
        $this->writeUrlCounters([]);
        $token = bin2hex(random_bytes(32));
        rewind($handle);

        if (! ftruncate($handle, 0) || fwrite($handle, $token) !== strlen($token) || ! fflush($handle)) {
            throw new RuntimeException('Unable to advance the HTML cache publication generation.');
        }

        return $token;
    }
}
