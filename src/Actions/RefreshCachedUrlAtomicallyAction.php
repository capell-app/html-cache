<?php

declare(strict_types=1);

namespace Capell\HtmlCache\Actions;

use Capell\Core\Actions\LoadSiteDomainFromUrlAction;
use Capell\Core\Models\SiteDomain;
use Capell\Frontend\Data\RenderHookFragmentCacheData;
use Capell\HtmlCache\Data\EdgeCachePurgeData;
use Capell\HtmlCache\Data\HtmlCacheEligibilityReportData;
use Capell\HtmlCache\Data\HtmlCacheOriginDecisionData;
use Capell\HtmlCache\Enums\HtmlCacheEligibilityReason;
use Capell\HtmlCache\Exceptions\StaleCachedUrlClaimSupersededException;
use Capell\HtmlCache\Exceptions\StaleCachedUrlNotApplicableException;
use Capell\HtmlCache\Http\Middleware\HtmlCacheMiddleware;
use Capell\HtmlCache\Models\CachedModelUrl;
use Capell\HtmlCache\Models\StaleCachedUrl;
use Capell\HtmlCache\Support\AccessGate\ActiveAccessGateAreaResolver;
use Capell\HtmlCache\Support\Cache\HtmlCacheFilesystem;
use Capell\HtmlCache\Support\Cache\HtmlCachePathResolver;
use Capell\HtmlCache\Support\Cache\HtmlCachePublicationGuard;
use Capell\HtmlCache\Support\Cache\PageCache;
use Capell\HtmlCache\Support\Cache\StatelessPaginationRequest;
use Capell\HtmlCache\Support\ModelServing\RetrievedModelStore;
use Closure;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use RuntimeException;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;
use Symfony\Component\HttpFoundation\Response;

/**
 * @method static void run(StaleCachedUrl $staleCachedUrl, bool $suppressInlineEdgePurge = false)
 */
final class RefreshCachedUrlAtomicallyAction
{
    use AsFake;
    use AsObject;

    /** Stored pages were cleared twice while this one was made. It is worth another try once that is over. */
    public const string REJECTED_BY_A_CLEAR = 'the publication guard rejected the render twice because the cache generation advanced during each render';

    public function handle(StaleCachedUrl $staleCachedUrl, bool $suppressInlineEdgePurge = false): void
    {
        // Validate before resolving the domain: missing domains can still have canonical artefacts.
        $request = $this->requestForStaleCachedUrl($staleCachedUrl);
        if ($request->query->count() > 0 && ! StatelessPaginationRequest::isCacheableVariant($request)) {
            throw new RuntimeException('Unsupported query parameters have no HTML cache path.');
        }

        $this->assertStoredCachePathsAreSafe($staleCachedUrl);

        $request->attributes->set(HtmlCacheMiddleware::SUPPRESS_INLINE_EDGE_PURGE_ATTRIBUTE, $suppressInlineEdgePurge);
        $resolved = LoadSiteDomainFromUrlAction::run($staleCachedUrl->url);
        $siteDomain = is_array($resolved) ? $resolved[0] : null;

        if (! $siteDomain instanceof SiteDomain) {
            if (config('capell-html-cache.enabled', true) !== true || config('capell-html-cache.write_enabled', true) !== true) {
                throw new RuntimeException('Unable to retire obsolete HTML cache while cache writes are disabled.');
            }

            $this->assertStaleCachedUrlClaimIsCurrent($staleCachedUrl);
            $this->deleteConfirmedObsoleteCache($staleCachedUrl, $suppressInlineEdgePurge);

            return;
        }

        $previousRequest = resolve('request');

        try {
            $response = $this->renderOrigin($request);

            if ($request->attributes->get(HtmlCachePublicationGuard::REJECTED_ATTRIBUTE) === true
                && ! $this->isDeclinedNotFoundWrite($request, $response)) {
                // The generation advanced while this render ran, so the page is unproven
                // rather than wrong. Render once more under a fresh token inside the same
                // claim before counting the row as a failure. A declined 404 write is not a
                // generation problem and is retired below instead of rendered again; any
                // other declined write (a failed 200 write may be transient) still gets this
                // second render.
                $request = $this->requestForStaleCachedUrl($staleCachedUrl);
                $request->attributes->set(HtmlCacheMiddleware::SUPPRESS_INLINE_EDGE_PURGE_ATTRIBUTE, $suppressInlineEdgePurge);
                $response = $this->renderOrigin($request);
            }

            if ($response->isServerError()) {
                throw new RuntimeException(sprintf('Unable to refresh stale HTML cache for "%s"; response status was %d.', $staleCachedUrl->url, $response->getStatusCode()));
            }

            $this->assertStaleCachedUrlClaimIsCurrent($staleCachedUrl);
            $this->retireRejectedNotFound($request, $response, $staleCachedUrl, $suppressInlineEdgePurge);
            $this->retireAddressWithoutStorablePage($request, $response, $staleCachedUrl, $suppressInlineEdgePurge);

            $retirementReason = RetireCachedUrlAction::run($request, $response, $staleCachedUrl, $suppressInlineEdgePurge)
                ?? $this->retireUnguardedOriginResponse($request, $response, $staleCachedUrl, $suppressInlineEdgePurge);
            $rejectionReason = $retirementReason ?? $this->writeCacheFromRefreshResponse($request, $response, $staleCachedUrl, $suppressInlineEdgePurge);

            if ($rejectionReason instanceof HtmlCacheEligibilityReason) {
                $message = sprintf(
                    'Unable to refresh stale HTML cache for "%s"; response was not cacheable. Reason: %s. Status: %d. Content-Type: %s. Cache-Control: %s. Vary: %s. Cookies: %d. Query count: %d.',
                    $staleCachedUrl->url,
                    $rejectionReason->value,
                    $response->getStatusCode(),
                    (string) $response->headers->get('Content-Type'),
                    (string) $response->headers->get('Cache-Control'),
                    json_encode($response->headers->all('Vary'), JSON_THROW_ON_ERROR),
                    count($response->headers->getCookies()),
                    $request->query->count(),
                );

                if ($retirementReason instanceof HtmlCacheEligibilityReason) {
                    throw new StaleCachedUrlNotApplicableException($rejectionReason, $message);
                }

                if ($rejectionReason === HtmlCacheEligibilityReason::StaleClaimInvalid) {
                    // The row was marked again after the post-render claim check; the newer mark refreshes it.
                    throw new StaleCachedUrlClaimSupersededException($message);
                }

                // A page that bakes a visitor's token into its HTML (a Livewire page) is refused by the
                // shared cache on every render, yet its URL is still tracked and so is marked stale. With
                // no stored copy there is nothing stale to regenerate; a stored copy still fails so it is
                // never left serving. A page without the script its components need is never worth
                // keeping, and neither is an older copy of it, so both go and visitors get it live.
                if ($rejectionReason === HtmlCacheEligibilityReason::LivewireRuntimeMissing
                    || ($rejectionReason === HtmlCacheEligibilityReason::BakedSessionToken
                        && ! $this->hasStoredCopy($staleCachedUrl))) {
                    $this->evictUnstoredPageScope($staleCachedUrl, $suppressInlineEdgePurge);

                    throw new StaleCachedUrlNotApplicableException($rejectionReason, $message);
                }

                throw new RuntimeException($message);
            }

            $this->assertStaleCachedUrlClaimIsCurrent($staleCachedUrl);
            $this->deleteAlternateStatusFile($staleCachedUrl, $response);
        } finally {
            app()->instance('request', $previousRequest);
        }
    }

    /**
     * Runs a deletion inside the publication lock: take the row lock and re-check the claim before
     * any file is removed, so a newer owner's page survives.
     *
     * @return Closure(Closure(): bool): bool
     */
    private function underClaim(StaleCachedUrl $staleCachedUrl, string $supersededMessage): Closure
    {
        $claimToken = $staleCachedUrl->claim_token;

        return static fn (Closure $delete): bool => DB::transaction(static function () use ($staleCachedUrl, $claimToken, $delete, $supersededMessage): bool {
            $current = StaleCachedUrl::query()
                ->whereKey($staleCachedUrl->getKey())
                ->lockForUpdate()
                ->first();

            if (! $current instanceof StaleCachedUrl
                || $current->status !== StaleCachedUrl::STATUS_PROCESSING
                || ! is_string($claimToken)
                || $current->claim_token !== $claimToken) {
                throw new StaleCachedUrlClaimSupersededException($supersededMessage);
            }

            return $delete();
        });
    }

    /**
     * Not applicable means nothing is stored: evict the URL's whole scope, including the variant
     * copies a vary header files under other keys, which the row's own paths do not name. A copy
     * left behind would keep serving, and a terminal row is no longer picked up by expiry.
     */
    private function evictUnstoredPageScope(StaleCachedUrl $staleCachedUrl, bool $suppressInlineEdgePurge): void
    {
        resolve(RetireCachedUrlAction::class)->evict(
            $staleCachedUrl->url,
            $staleCachedUrl->cache_path,
            $staleCachedUrl->error_cache_path,
            $staleCachedUrl->site_id,
            $staleCachedUrl->site_domain_id,
            $suppressInlineEdgePurge,
            // An older copy stands under the address itself, without what finding the page added to the query.
            $this->requestForStaleCachedUrl($staleCachedUrl),
            $this->underClaim($staleCachedUrl, sprintf('Unable to finish "%s" as not applicable; stale row claim is no longer current.', $staleCachedUrl->url)),
        );
    }

    private function hasStoredCopy(StaleCachedUrl $staleCachedUrl): bool
    {
        $disk = Storage::disk('page_cache');

        return array_any([$staleCachedUrl->cache_path, $staleCachedUrl->error_cache_path], fn (?string $cachePath): bool => is_string($cachePath) && $cachePath !== '' && $disk->exists(HtmlCacheFilesystem::normalizeRelativePath($cachePath)));
    }

    private function assertStoredCachePathsAreSafe(StaleCachedUrl $staleCachedUrl): void
    {
        $disk = Storage::disk('page_cache');

        foreach ([$staleCachedUrl->cache_path, $staleCachedUrl->error_cache_path] as $cachePath) {
            // Missing historical paths retain the publication and retirement paths' own requirements.
            if (! is_string($cachePath) || $cachePath === '') {
                continue;
            }

            $relativePath = HtmlCacheFilesystem::normalizeRelativePath($cachePath);
            HtmlCacheFilesystem::assertContainedPath($disk->path($relativePath), $disk->path(''));
        }
    }

    private function isDeclinedNotFoundWrite(Request $request, Response $response): bool
    {
        return $response->getStatusCode() === Response::HTTP_NOT_FOUND
            && $request->attributes->get(PageCache::WRITE_DECLINED_ATTRIBUTE) === true;
    }

    private function renderOrigin(Request $request): Response
    {
        resolve(HtmlCachePublicationGuard::class)->capture($request);
        app()->instance('request', $request);
        resolve(RetrievedModelStore::class)->startRender();

        $kernel = resolve(HttpKernel::class);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);

        return $response;
    }

    /**
     * A 404 refresh whose cache write was declined although the response was eligible
     * cannot be repeated into success: the error page cap refuses the slot, the write
     * fails, or the middleware declines before publishing and records no reason. 404
     * statuses never carry a deterministic retirement reason, so the generic path would
     * fail the row, and the queued job, on every retry while the stale bytes kept
     * serving. Evict the stale artefacts so the next request renders live and finish
     * the row as not applicable so it stays visible.
     *
     * Anything that may still change on a retry stays retryable: a moved publication
     * generation (rejected without a declined write), a reclaimed row, a failed
     * fragment, disabled writes, and any response with a recorded ineligibility,
     * rejection or retirement reason (a non-accepted status says nothing about the
     * URL's lasting policy).
     */
    private function retireRejectedNotFound(Request $request, Response $response, StaleCachedUrl $staleCachedUrl, bool $suppressInlineEdgePurge): void
    {
        $decision = HtmlCacheOriginDecisionData::forRequest($request);
        $report = $request->attributes->get(HtmlCacheMiddleware::ELIGIBILITY_REPORT_ATTRIBUTE);
        $generationMoved = $request->attributes->get(HtmlCachePublicationGuard::REJECTED_ATTRIBUTE) === true
            && $request->attributes->get(PageCache::WRITE_DECLINED_ATTRIBUTE) !== true;

        if ($response->getStatusCode() !== Response::HTTP_NOT_FOUND
            || ! $decision instanceof HtmlCacheOriginDecisionData
            || ! $report instanceof HtmlCacheEligibilityReportData
            || ! $report->eligible
            || $decision->cacheWriteSucceeded
            || $decision->retirementReason instanceof HtmlCacheEligibilityReason
            || $decision->rejectionReason instanceof HtmlCacheEligibilityReason
            || config('capell-html-cache.enabled', true) !== true
            || config('capell-html-cache.write_enabled', true) !== true
            || $request->attributes->get(HtmlCacheMiddleware::FRAGMENT_RENDER_FAILED_ATTRIBUTE) === true
            || $generationMoved) {
            return;
        }

        $underClaim = $this->underClaim($staleCachedUrl, sprintf('Unable to retire the cached 404 for "%s"; stale row claim is no longer current.', $staleCachedUrl->url));

        resolve(RetireCachedUrlAction::class)->evict(
            $staleCachedUrl->url,
            $staleCachedUrl->cache_path,
            $staleCachedUrl->error_cache_path,
            $staleCachedUrl->site_id,
            $staleCachedUrl->site_domain_id,
            $suppressInlineEdgePurge,
            $request,
            $underClaim,
        );

        throw new StaleCachedUrlNotApplicableException(
            HtmlCacheEligibilityReason::UncacheableResponseStatus,
            sprintf('Retired the cached 404 for "%s"; its refreshed response was not accepted for caching and no policy change was recorded, so the next request renders live.', $staleCachedUrl->url),
        );
    }

    /**
     * Every page a visitor is shown is tracked, stored or not. When an anonymous visitor gets
     * no page that may be stored, failing the row would fail every later refresh, and with it
     * every upgrade. A copy from before must not go on serving what the address now keeps back,
     * so copy and tracking both go. The next visit that may be stored brings the address back.
     *
     * While the whole site is down the answer says nothing about the page, so its copy stays.
     */
    private function retireAddressWithoutStorablePage(Request $request, Response $response, StaleCachedUrl $staleCachedUrl, bool $suppressInlineEdgePurge): void
    {
        $reason = $this->reasonToKeepNoCopy($request, $response);

        if (! $reason instanceof HtmlCacheEligibilityReason
            || config('capell-html-cache.enabled', true) !== true
            || config('capell-html-cache.write_enabled', true) !== true
            || app()->isDownForMaintenance()) {
            return;
        }

        $this->evictUnstoredPageScope(
            $staleCachedUrl,
            $suppressInlineEdgePurge || $request->attributes->get(HtmlCacheMiddleware::SUPPRESS_INLINE_EDGE_PURGE_ATTRIBUTE) === true,
        );

        throw new StaleCachedUrlNotApplicableException($reason, sprintf(
            'Removed "%s" from the stored pages; an anonymous visitor gets no page there that may be stored. Status: %d. Reason: %s.',
            $staleCachedUrl->url,
            $response->getStatusCode(),
            $reason->value,
        ));
    }

    private function reasonToKeepNoCopy(Request $request, Response $response): ?HtmlCacheEligibilityReason
    {
        // Deleted, closed, or sent elsewhere: to a gate, a sign-in page or another address.
        if (in_array($response->getStatusCode(), [
            Response::HTTP_FOUND,
            Response::HTTP_SEE_OTHER,
            Response::HTTP_TEMPORARY_REDIRECT,
            Response::HTTP_UNAUTHORIZED,
            Response::HTTP_FORBIDDEN,
            Response::HTTP_GONE,
        ], true)) {
            return HtmlCacheEligibilityReason::UncacheableResponseStatus;
        }

        $report = $request->attributes->get(HtmlCacheMiddleware::ELIGIBILITY_REPORT_ATTRIBUTE);

        // No page of a site is stored while one of its gates is still to open or close.
        if ($report instanceof HtmlCacheEligibilityReportData && $report->hasReason(HtmlCacheEligibilityReason::PublicReadTimeBounded)) {
            return HtmlCacheEligibilityReason::PublicReadTimeBounded;
        }

        // This address asks for nothing: that was checked before the page was made. Finding a further page of a list
        // (/blog/2) puts its number into the query, and such a page is never stored. The request itself is asked: a page
        // turned away for a token in its HTML has no report.
        if ($request->query->count() > 0 && ! StatelessPaginationRequest::isCacheableVariant($request)) {
            return HtmlCacheEligibilityReason::QueryStringPresent;
        }

        // Nor while the default access area is active: the middleware then passes every page by.
        return $response->getStatusCode() === Response::HTTP_OK && resolve(ActiveAccessGateAreaResolver::class)->hasActiveArea()
            ? HtmlCacheEligibilityReason::ExplicitCacheBypass
            : null;
    }

    /**
     * A route outside the cache middleware records no origin decision, so its
     * headers are provably the origin's own. Build the decision here and evict
     * through the single retirement path when it declares a lasting policy; the
     * builder already limits that to accepted statuses with a deterministic reason.
     */
    private function retireUnguardedOriginResponse(Request $request, Response $response, StaleCachedUrl $staleCachedUrl, bool $suppressInlineEdgePurge): ?HtmlCacheEligibilityReason
    {
        if (HtmlCacheOriginDecisionData::forRequest($request) instanceof HtmlCacheOriginDecisionData) {
            return null;
        }

        $reason = BuildHtmlCacheOriginDecisionAction::run($request, $response)->retirementReason;

        if (! $reason instanceof HtmlCacheEligibilityReason || ! $reason->isDeterministicForStaleRefresh($response->getStatusCode())) {
            return null;
        }

        // Only a response that is not a page may be retired here. An HTML page
        // that lost the cache middleware renders Laravel's default private
        // headers, and treating that as policy would silently uncache the site.
        if (! in_array($reason, [HtmlCacheEligibilityReason::NonHtmlResponse, HtmlCacheEligibilityReason::RedirectUrl], true)) {
            return null;
        }

        resolve(RetireCachedUrlAction::class)->evict(
            $staleCachedUrl->url,
            $staleCachedUrl->cache_path,
            $staleCachedUrl->error_cache_path,
            $staleCachedUrl->site_id,
            $staleCachedUrl->site_domain_id,
            $suppressInlineEdgePurge,
            $request,
        );

        return $reason;
    }

    private function requestForStaleCachedUrl(StaleCachedUrl $staleCachedUrl): Request
    {
        $url = $staleCachedUrl->url;
        $components = parse_url($url);
        $host = $components['host'] ?? null;
        $path = $components['path'] ?? '/';
        $query = $components['query'] ?? null;
        $scheme = $components['scheme'] ?? 'https';

        if (! is_string($host) || $host === '' || ! is_string($path)) {
            throw new RuntimeException(sprintf('Unable to refresh stale HTML cache for invalid URL "%s".', $url));
        }

        $uri = $query === null ? $path : $path . '?' . $query;
        $port = $components['port'] ?? ($scheme === 'http' ? 80 : 443);
        $hostHeader = in_array($port, [80, 443], true) ? $host : sprintf('%s:%d', $host, $port);

        $request = Request::create($uri, SymfonyRequest::METHOD_GET, server: [
            'HTTP_HOST' => $hostHeader,
            'SERVER_NAME' => $host,
            'SERVER_PORT' => $port,
            'HTTPS' => $scheme === 'https' ? 'on' : 'off',
        ]);
        // Symfony fills in English, and a site that sends visitors to their language would redirect every other page.
        $request->headers->remove('Accept-Language');
        $request->attributes->set(HtmlCacheMiddleware::BYPASS_CACHE_READ_ATTRIBUTE, true);
        $request->attributes->set(HtmlCacheMiddleware::STALE_CACHE_ID_ATTRIBUTE, $staleCachedUrl->getKey());
        $request->attributes->set(HtmlCacheMiddleware::STALE_CACHE_CLAIM_TOKEN_ATTRIBUTE, $staleCachedUrl->claim_token);
        $request->attributes->set(HtmlCacheMiddleware::SYNTHETIC_RENDER_ATTRIBUTE, true);

        return $request;
    }

    private function writeCacheFromRefreshResponse(Request $request, Response $response, StaleCachedUrl $staleCachedUrl, bool $suppressInlineEdgePurge): ?HtmlCacheEligibilityReason
    {
        if (config('capell-html-cache.write_enabled', true) !== true) {
            return HtmlCacheEligibilityReason::CacheWriteDisabled;
        }

        if (! $this->staleRefreshClaimIsCurrent($request)) {
            return HtmlCacheEligibilityReason::StaleClaimInvalid;
        }

        if ($request->attributes->get(HtmlCacheMiddleware::FRAGMENT_RENDER_FAILED_ATTRIBUTE) === true) {
            throw new RuntimeException(sprintf('Unable to refresh stale HTML cache for "%s"; a marked render fragment failed.', $staleCachedUrl->url));
        }

        $originDecision = HtmlCacheOriginDecisionData::forRequest($request);
        if (! $originDecision instanceof HtmlCacheOriginDecisionData) {
            throw new RuntimeException(sprintf('Unable to refresh stale HTML cache for "%s"; the route did not run the HTML cache middleware.', $staleCachedUrl->url));
        }

        if (! $originDecision->cacheWriteSucceeded) {
            // Disabled middleware preserves artefacts and records no eligibility report.
            if (config('capell-html-cache.enabled', true) !== true) {
                return HtmlCacheEligibilityReason::CacheDisabled;
            }

            if ($originDecision->rejectionReason instanceof HtmlCacheEligibilityReason) {
                return $originDecision->rejectionReason;
            }

            if ($request->attributes->get(PageCache::WRITE_DECLINED_ATTRIBUTE) === true) {
                throw new RuntimeException(sprintf('Unable to refresh stale HTML cache for "%s"; the cache write was refused or failed while the publication generation was unchanged; response status was %d.', $staleCachedUrl->url, $response->getStatusCode()));
            }

            if ($request->attributes->get(HtmlCachePublicationGuard::REJECTED_ATTRIBUTE) === true) {
                throw new RuntimeException(sprintf('Unable to refresh stale HTML cache for "%s"; ' . self::REJECTED_BY_A_CLEAR . '; response status was %d.', $staleCachedUrl->url, $response->getStatusCode()));
            }

            throw new RuntimeException(sprintf('Unable to refresh stale HTML cache for "%s"; origin rendering or cache publication was rejected without a terminal cache policy change; response status was %d.', $staleCachedUrl->url, $response->getStatusCode()));
        }

        $pageCache = resolve(PageCache::class);

        throw_unless(
            ! $request->attributes->get(HtmlCacheMiddleware::FRAGMENT_CACHE_DATA_ATTRIBUTE) instanceof RenderHookFragmentCacheData
            || $pageCache->getCacheFragmentData(
                $request,
                $response->getStatusCode() === Response::HTTP_NOT_FOUND ? PageCache::ERROR_EXTENSION : '.html',
            ) instanceof RenderHookFragmentCacheData,
            RuntimeException::class,
            sprintf('Unable to refresh stale HTML cache for "%s"; fragmented cache metadata was not published.', $staleCachedUrl->url),
        );

        if (! $suppressInlineEdgePurge) {
            PurgeEdgeCacheAction::dispatchAfterCommit(new EdgeCachePurgeData(urls: [$staleCachedUrl->url]));
        }

        return null;
    }

    private function staleRefreshClaimIsCurrent(Request $request): bool
    {
        $staleCachedUrlId = $request->attributes->get(HtmlCacheMiddleware::STALE_CACHE_ID_ATTRIBUTE);
        $claimToken = $request->attributes->get(HtmlCacheMiddleware::STALE_CACHE_CLAIM_TOKEN_ATTRIBUTE);

        if (! is_numeric($staleCachedUrlId) || ! is_string($claimToken) || $claimToken === '') {
            return false;
        }

        return StaleCachedUrl::query()
            ->whereKey((int) $staleCachedUrlId)
            ->where('status', StaleCachedUrl::STATUS_PROCESSING)
            ->where('claim_token', $claimToken)
            ->exists();
    }

    private function assertStaleCachedUrlClaimIsCurrent(StaleCachedUrl $staleCachedUrl): void
    {
        $claimToken = $staleCachedUrl->claim_token;

        if (! is_string($claimToken) || $claimToken === '') {
            throw new RuntimeException(sprintf('Unable to refresh stale HTML cache for "%s"; stale row claim was missing.', $staleCachedUrl->url));
        }

        $claimIsCurrent = StaleCachedUrl::query()
            ->whereKey($staleCachedUrl->getKey())
            ->where('status', StaleCachedUrl::STATUS_PROCESSING)
            ->where('claim_token', $claimToken)
            ->exists();

        if (! $claimIsCurrent) {
            throw new StaleCachedUrlClaimSupersededException(sprintf('Unable to refresh stale HTML cache for "%s"; stale row claim is no longer current.', $staleCachedUrl->url));
        }
    }

    /**
     * A row that never had an owning site domain (a URL whose host or scheme matches
     * none) has no domain path prefix, so its cache key is exactly the domain-less path
     * of the URL itself. Every stale producer leaves those paths empty, and without them
     * eviction refuses and the row fails on every run until maximum-age expiry. A row
     * that recorded a domain which no longer exists keeps the refusal: its historical
     * prefix is unknown.
     */
    private function deleteConfirmedObsoleteCache(StaleCachedUrl $staleCachedUrl, bool $suppressInlineEdgePurge): void
    {
        $cachePath = $staleCachedUrl->cache_path;
        $errorCachePath = $staleCachedUrl->error_cache_path;

        if ($staleCachedUrl->site_id === null && $staleCachedUrl->site_domain_id === null) {
            $paths = resolve(HtmlCachePathResolver::class);
            $cachePath = is_string($cachePath) && $cachePath !== '' ? $cachePath : $paths->pathForRequestUrl($staleCachedUrl->url);
            $errorCachePath = is_string($errorCachePath) && $errorCachePath !== '' ? $errorCachePath : $paths->pathForRequestUrl($staleCachedUrl->url, error: true);
        }

        resolve(RetireCachedUrlAction::class)->evict(
            $staleCachedUrl->url,
            $cachePath,
            $errorCachePath,
            $staleCachedUrl->site_id,
            $staleCachedUrl->site_domain_id,
            $suppressInlineEdgePurge,
        );
    }

    /**
     * A status change leaves the other status's artefacts behind under historical,
     * fragment and variant keys, and the middleware prefers a surviving 200 file.
     * Evict the URL's whole scope inside one publication-guarded operation that keeps
     * the page this refresh just published, so a concurrent clear is never undone.
     */
    private function deleteAlternateStatusFile(StaleCachedUrl $staleCachedUrl, Response $response): void
    {
        $cachePath = $staleCachedUrl->cache_path;
        $errorCachePath = $staleCachedUrl->error_cache_path;

        if (! is_string($cachePath) || $cachePath === '' || ! is_string($errorCachePath) || $errorCachePath === '') {
            return;
        }

        $domain = $staleCachedUrl->site_domain_id === null ? null : SiteDomain::withTrashed()->find($staleCachedUrl->site_domain_id);
        $request = $this->requestForStaleCachedUrl($staleCachedUrl);
        // Publication writes under the URL's current key; historical rows may store an older name.
        $published = resolve(HtmlCachePathResolver::class)->pathForRequestUrl($request, $domain, error: $response->getStatusCode() === Response::HTTP_NOT_FOUND);
        $storedPaths = Schema::hasTable((new CachedModelUrl)->getTable())
            ? array_values(CachedModelUrl::query()
                ->where('url_hash', CachedModelUrl::hashUrl($staleCachedUrl->url))
                ->where('site_id', $staleCachedUrl->site_id)
                ->where('site_domain_id', $staleCachedUrl->site_domain_id)
                ->pluck('path')
                ->filter(static fn (mixed $path): bool => is_string($path) && $path !== '')
                ->all())
            : [];

        DeleteCachedUrlArtefactsAction::run(
            $request,
            $domain,
            [$cachePath, $errorCachePath],
            $storedPaths,
            includeVariants: true,
            preserve: [$published],
            // The page was published under this refresh's token; clearing stale
            // alternates that are already absent changes nothing worth fencing.
            // Fencing the URL would reject concurrent refreshes of its query
            // variants, which share the per-URL counter.
            rotateWhenUnchanged: false,
            fenceUrlWhenUnchanged: false,
        );
    }
}
