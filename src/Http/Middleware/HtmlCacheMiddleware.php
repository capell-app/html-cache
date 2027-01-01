<?php

declare(strict_types=1);

namespace Capell\HtmlCache\Http\Middleware;

use Capell\Core\Contracts\Pageable;
use Capell\Core\Models\Language;
use Capell\Core\Models\Site;
use Capell\Frontend\Actions\AssertPublicHtmlContainsNoAuthoringSurfaceAction;
use Capell\Frontend\Contracts\CacheBypassResolver;
use Capell\Frontend\Contracts\FrontendContextReader;
use Capell\Frontend\Contracts\HtmlMinifier;
use Capell\Frontend\Data\RenderHookFragmentCacheData;
use Capell\Frontend\Support\Cache\PrivateFrontendResponse;
use Capell\Frontend\Support\Cache\SurrogateKeyNormalizer;
use Capell\Frontend\Support\Render\RenderHookFragmentRegistry;
use Capell\Frontend\Support\Render\RenderHookRegistry;
use Capell\Frontend\Support\Security\PublicHtmlSafetyInspector;
use Capell\HtmlCache\Actions\BuildHtmlCacheEligibilityReportAction;
use Capell\HtmlCache\Actions\BuildHtmlCacheOriginDecisionAction;
use Capell\HtmlCache\Actions\InspectEdgeCachePurgeReadinessAction;
use Capell\HtmlCache\Actions\RecordHtmlCacheHitAction;
use Capell\HtmlCache\Actions\RecordHtmlCacheRequestObservationAction;
use Capell\HtmlCache\Actions\RenderCoalescedHtmlCacheMissAction;
use Capell\HtmlCache\Actions\RenderWithinHtmlCacheBudgetAction;
use Capell\HtmlCache\Actions\ResolveEdgeCacheTagsAction;
use Capell\HtmlCache\Actions\RetireCachedUrlAction;
use Capell\HtmlCache\Actions\ScheduleOriginStaleCachedUrlRefreshAction;
use Capell\HtmlCache\Data\HtmlCacheEligibilityReportData;
use Capell\HtmlCache\Data\HtmlCacheOriginDecisionData;
use Capell\HtmlCache\Enums\HtmlCacheEligibilityReason;
use Capell\HtmlCache\Enums\HtmlCacheRenderLockStatus;
use Capell\HtmlCache\Support\AccessGate\ActiveAccessGateAreaResolver;
use Capell\HtmlCache\Support\Cache\AnonymousSessionPages;
use Capell\HtmlCache\Support\Cache\CacheableResponseCookieStripper;
use Capell\HtmlCache\Support\Cache\ConfiguredHtmlCacheBypassRules;
use Capell\HtmlCache\Support\Cache\HtmlCachePublicationGuard;
use Capell\HtmlCache\Support\Cache\LivewireRuntimeInspector;
use Capell\HtmlCache\Support\Cache\PageCache;
use Capell\HtmlCache\Support\Cache\PrivateRoutes\PrivateApplicationRoute;
use Capell\HtmlCache\Support\Cache\PublicResponseCachePolicy;
use Capell\HtmlCache\Support\Cache\SignedInVisitor;
use Capell\HtmlCache\Support\Cache\StatelessPaginationRequest;
use Capell\HtmlCache\Support\Cache\UnwritableFolder;
use Capell\HtmlCache\Support\Cache\UserSetDuringRequest;
use Capell\HtmlCache\Support\Extensions\ExtensionCacheSafetyResolver;
use Capell\HtmlCache\Support\StoredPagesSwitch;
use Carbon\CarbonImmutable;
use Closure;
use Exception;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class HtmlCacheMiddleware
{
    public const string INTERNAL_BYPASS_ATTRIBUTE = 'capell.html_cache.authenticated_internal_bypass';

    public const string BYPASS_CACHE_READ_ATTRIBUTE = 'capell.html_cache.bypass_cache_read';

    public const string CACHE_WRITE_SUCCEEDED_ATTRIBUTE = 'capell.html_cache.cache_write_succeeded';

    public const string ORIGIN_DECISION_ATTRIBUTE = 'capell.html_cache.origin_decision';

    public const string STALE_CACHE_ID_ATTRIBUTE = 'capell.html_cache.stale_cache_id';

    public const string STALE_CACHE_CLAIM_TOKEN_ATTRIBUTE = 'capell.html_cache.stale_cache_claim_token';

    public const string SYNTHETIC_RENDER_ATTRIBUTE = 'capell.html_cache.synthetic_render';

    public const string SUPPRESS_INLINE_EDGE_PURGE_ATTRIBUTE = 'capell.html_cache.suppress_inline_edge_purge';

    public const string ELIGIBILITY_REPORT_ATTRIBUTE = 'capell.html_cache.eligibility_report';

    public const string FRAGMENT_CACHE_DATA_ATTRIBUTE = 'capell.html_cache.fragment_cache_data';

    public const string FRAGMENT_RENDER_FAILED_ATTRIBUTE = 'capell.html_cache.fragment_render_failed';

    /** The visitor's own numbers, taken out of the address by capell-html-cache.bypass.ignored_query_parameters. */
    public const string REMOVED_QUERY_VALUES_ATTRIBUTE = 'capell.html_cache.removed_query_values';

    public const string PRIVATE_RESPONSE_ATTRIBUTE = 'capell.html_cache.private_response';

    public const string SHELL_VERIFICATION_ATTRIBUTE = 'capell.html_cache.shell_verification';

    /**
     * Whether the visitor was signed in when the request reached the cache. Captured before
     * rendering, because the frontend's anonymous-render middleware clears the request's user
     * resolver for cacheable pages, so a later $request->user() no longer shows the visitor.
     */
    public const string SIGNED_IN_ATTRIBUTE = 'capell.html_cache.signed_in';

    /** Shared-cache directives that CDNs honour ahead of Cache-Control. */
    private const array EDGE_CACHE_HEADERS = ['CDN-Cache-Control', 'Cloudflare-CDN-Cache-Control', 'Surrogate-Control'];

    /** Access Gate's mark on a request for a page behind a gate, whatever let the visitor through. */
    private const string ACCESS_GATE_ATTRIBUTE = 'access_gate.protected';

    private const string RENDER_BUDGET_EXHAUSTED_ATTRIBUTE = 'capell.html_cache.render_budget_exhausted';

    private const string INCOMING_SESSION_COOKIE_ATTRIBUTE = 'capell.html_cache.incoming_session_cookie';

    public function handle(Request $request, Closure $next): Response
    {
        // Nothing renews a stored page while the extension is off, so none is served or written.
        if (StoredPagesSwitch::extensionIsOff()) {
            return $next($request);
        }

        $renderMilliseconds = null;
        $render = static function (Request $request) use ($next, &$renderMilliseconds): Response {
            $startedAt = hrtime(true);
            try {
                return $next($request);
            } finally {
                // Measure actual downstream rendering, excluding coalescing
                // lock waits, cache writes and telemetry delivery.
                $renderMilliseconds = ($renderMilliseconds ?? 0) + (hrtime(true) - $startedAt) / 1_000_000;
            }
        };
        $response = resolve(AuthorizeInternalHtmlCacheBypass::class)->handle(
            $request,
            fn (Request $request): Response => $this->handleRequest($request, $render),
        );

        // Recording runs after the response has been sent: its lookups and
        // counter update must not add latency to a cache hit.
        defer(static fn () => RecordHtmlCacheRequestObservationAction::run($request, $response, $renderMilliseconds));

        if ($request->isMethod('HEAD')) {
            $response->setContent('');
        }

        return $response;
    }

    private function handleRequest(Request $request, Closure $next): Response
    {
        // An application route is visitor-specific for everyone, so it is decided before the
        // cache is read: an older shared copy must never be served in its place.
        // A request already marked private holds one visitor's output: it skips the cache too.
        if ($this->isPrivateApplicationRoute($request) || $request->attributes->get(PrivateFrontendResponse::ATTRIBUTE) === true) {
            $request->attributes->set(self::ORIGIN_DECISION_ATTRIBUTE, new HtmlCacheOriginDecisionData);
            $request->attributes->set(self::CACHE_WRITE_SUCCEEDED_ATTRIBUTE, false);
            // No request ever evicts or purges shared copies: copies stored before a route became
            // private are retired once, on deploy, by capell:html-cache:retire-private-routes.
            $response = $next($request);

            return $this->privateNoStore($response, $request);
        }

        $response = $this->resolveResponse($request, $next);

        // Core can also mark output a route renders, and the gate before a page marks it once the
        // page is known. Every branch, including disabled caching and custom bypasses, must leave
        // it out of shared caches.
        if (PrivateFrontendResponse::isMarked($request, $response) || $this->isMarkedByAccessGate($request)) {
            return $this->privateNoStore($response, $request);
        }

        return $response;
    }

    private function isPrivateApplicationRoute(Request $request): bool
    {
        $route = $request->route();

        return $route instanceof Route && PrivateApplicationRoute::is($route);
    }

    private function resolveResponse(Request $request, Closure $next): Response
    {
        $request->attributes->set(self::ORIGIN_DECISION_ATTRIBUTE, new HtmlCacheOriginDecisionData);
        $request->attributes->set(self::CACHE_WRITE_SUCCEEDED_ATTRIBUTE, false);
        $request->attributes->set(self::INCOMING_SESSION_COOKIE_ATTRIBUTE, $this->hasSessionCookie($request));
        // Every session guard counts, not only the default one: a visitor signed in through a
        // customer or panel guard is still a signed-in visitor (SignedInVisitor).
        $request->attributes->set(self::SIGNED_IN_ATTRIBUTE, SignedInVisitor::detect($request));

        if (resolve(ConfiguredHtmlCacheBypassRules::class)->shouldBypass($request)) {
            $response = $next($request);
            $this->retireOriginResponse($request, $response);

            return $this->privateNoStore($response, $request);
        }

        if ($this->shouldBypassForAccessGate($request)) {
            // Gate/browser state is visitor-specific, not an anonymous URL policy change.
            return $this->privateNoStore($next($request), $request);
        }

        if (resolve(CacheBypassResolver::class)->shouldBypass()) {
            // The retirement guard also excludes this request-specific bypass. A custom binding
            // decides only whether the page cache is skipped: a signed-in render must still stay
            // out of shared caches whatever header the route sends.
            $response = $next($request);

            return $this->isSignedInRequest($request) ? $this->privateNoStore($response, $request) : $response;
        }

        if (config('capell-html-cache.enabled', true) !== true) {
            // RemoveLeftoverStoredCopiesAction removes what is stored; explicit clears still derive their keys.
            if ($request->attributes->get(self::SYNTHETIC_RENDER_ATTRIBUTE) === true) {
                return $next($request);
            }

            // With caching switched off, a plain public page keeps the headers its route sent, because the static
            // export withholds any no-store response and a plain page is not per-visitor output. Fragments are still
            // captured, and the page is inspected as a cached one would be, so a page holding a per-visitor fragment,
            // an authoring surface or a session token is sent no-store and stays out of every shared copy.
            $response = $this->renderWithFragmentCapture($request, $next);

            if ($this->containsUnsafeSharedHtml($request, $response)) {
                return $this->privateNoStore($response, $request);
            }

            return $this->applyCacheHeaders($request, $response, keepOriginHeaders: true);
        }

        if ($this->requestsMarkdownRepresentation($request)) {
            // Markdown negotiation serves a different representation from the same address. The store only holds
            // the HTML one, so this client reaches the application, and its response must not retire the HTML entry
            // that other clients are still served from.
            $response = $next($request);

            return $this->shouldBypassHttpCache($request, $response)
                ? $this->privateNoStore($response, $request)
                : $this->applyCacheHeaders($request, $response);
        }

        $forceCacheReadBypass = $this->shouldForceCacheReadBypass($request);

        if (! $forceCacheReadBypass && $this->shouldBypassCacheRead($request)) {
            $response = $next($request);
            // Keep visitor and unsafe-key exclusions in the shared retirement guard.
            $this->retireOriginResponse($request, $response);
            $request->attributes->set(
                self::ELIGIBILITY_REPORT_ATTRIBUTE,
                BuildHtmlCacheEligibilityReportAction::run($request, $response, inspectCacheState: false),
            );

            if ($this->shouldBypassHttpCache($request, $response)) {
                return $this->privateNoStore($response, $request);
            }

            return $this->applyCacheHeaders($request, $response);
        }

        $pageCache = resolve(PageCache::class);

        if (! $forceCacheReadBypass) {
            $cachedPage = $pageCache->getCachePage($request);

            if (is_string($cachedPage)) {
                $response = $this->cachedPageResponse($pageCache, $request, $cachedPage, Response::HTTP_OK);
                $this->recordCacheHit($request, strlen((string) $response->getContent()));

                return $response;
            }

            $cachedErrorPage = $pageCache->getCacheErrorPage($request);

            if (is_string($cachedErrorPage)) {
                $this->recordCacheHit($request, strlen($cachedErrorPage));

                return $this->cachedPageResponse($pageCache, $request, $cachedErrorPage, 404, PageCache::ERROR_EXTENSION);
            }
        }

        if ($this->isSignedInVisitor($request)) {
            // A signed-in visitor reads the shared copy but never writes it: only an anonymous
            // render may become the copy every visitor is served.
            return $this->renderVisitorMissPrivately($request, $next);
        }

        if ($this->hasIncomingSessionCookie($request) && resolve(AnonymousSessionPages::class)->matches($request)) {
            // The layout around a declared page may still print this session's token, basket or last
            // address, so its visitor reads the shared copy but never writes it.
            return $this->renderVisitorMissPrivately($request, $next);
        }

        if (! $forceCacheReadBypass && ! $request->isMethod('HEAD') && $this->shouldCoalesce($request)) {
            $lock = Cache::lock(
                'capell-html-cache:render:' . hash('sha256', $request->fullUrl()),
                $this->positiveConfigInteger('capell-html-cache.request_coalescing.lock_seconds', 15),
            );
            $coalescedResponse = HtmlCacheRenderLockStatus::Contended;
            $coalescingRequired = true;

            try {
                try {
                    $lock->block($this->positiveConfigInteger('capell-html-cache.request_coalescing.wait_seconds', 3));
                } catch (LockTimeoutException $exception) {
                    throw $exception;
                } catch (Throwable $throwable) {
                    UnwritableFolder::noteOrThrow($throwable);

                    return $this->handleCacheMiss($pageCache, $request, $next);
                }

                try {
                    // The owner may have marked this URL uncacheable while we waited.
                    $coalescingRequired = $this->shouldCoalesce($request);

                    if ($coalescingRequired) {
                        $coalescedResponse = RenderCoalescedHtmlCacheMissAction::run(
                            $request,
                            fn (): Response => $this->handleCoalescedCacheMiss($pageCache, $request, $next),
                        );
                    }
                } finally {
                    try {
                        $lock->release();
                    } catch (Throwable $throwable) {
                        // The lock ends by itself, and the page is ready.
                        UnwritableFolder::noteOrThrow($throwable);
                    }
                }
            } catch (LockTimeoutException) {
                // Recheck both published bytes and the owner's negative marker.
            }

            if ($coalescedResponse instanceof Response) {
                return $coalescedResponse;
            }

            $cachedResponse = $this->cachedResponseAfterWaiting($pageCache, $request);

            if ($cachedResponse instanceof Response) {
                return $cachedResponse;
            }

            if (! $coalescingRequired || $coalescedResponse === HtmlCacheRenderLockStatus::Unavailable || ! $this->shouldCoalesce($request)) {
                return $this->handleCacheMiss($pageCache, $request, $next);
            }

            return $this->coalescingRetryResponse($request);
        }

        return $this->handleCacheMiss($pageCache, $request, $next);
    }

    /**
     * The shared marker can change or expire while this request waits.
     *
     * @phpstan-impure
     */
    private function shouldCoalesce(Request $request): bool
    {
        if (config('capell-html-cache.request_coalescing.enabled', true) !== true
            || config('capell-html-cache.write_enabled', true) !== true) {
            return false;
        }

        try {
            return Cache::get($this->uncacheableMarkerKey($request)) !== true;
        } catch (Throwable $throwable) {
            UnwritableFolder::report($throwable);

            return false;
        }
    }

    private function uncacheableMarkerKey(Request $request): string
    {
        return 'capell-html-cache:render:uncacheable:' . hash('sha256', $request->fullUrl());
    }

    private function handleCoalescedCacheMiss(PageCache $pageCache, Request $request, Closure $next): Response
    {
        $cachedResponse = $this->cachedResponseAfterWaiting($pageCache, $request);

        if ($cachedResponse instanceof Response) {
            return $cachedResponse;
        }

        try {
            return $this->handleCacheMiss($pageCache, $request, $next);
        } finally {
            // A budget refusal rendered nothing, so it says nothing about cacheability.
            if ($request->attributes->get(self::CACHE_WRITE_SUCCEEDED_ATTRIBUTE) !== true
                && $request->attributes->get(self::RENDER_BUDGET_EXHAUSTED_ATTRIBUTE) !== true) {
                try {
                    Cache::put(
                        $this->uncacheableMarkerKey($request),
                        true,
                        $this->positiveConfigInteger('capell-html-cache.request_coalescing.uncacheable_seconds', 5),
                    );
                } catch (Throwable $throwable) {
                    UnwritableFolder::report($throwable);
                }
            }
        }
    }

    private function handleCacheMiss(PageCache $pageCache, Request $request, Closure $next): Response
    {
        resolve(HtmlCachePublicationGuard::class)->capture($request);
        $response = RenderWithinHtmlCacheBudgetAction::run(
            fn (): Response => $this->renderWithFragmentCapture($request, $next),
        );

        if (! $response instanceof Response) {
            // Every render slot stayed busy: answer cheaply instead of queueing
            // another heavy render onto a saturated worker pool.
            $request->attributes->set(self::RENDER_BUDGET_EXHAUSTED_ATTRIBUTE, true);

            return $this->coalescingRetryResponse($request);
        }

        $response = $this->stripCookiesForCacheableAnonymousRequest($request, $response);

        if ($this->containsUnsafeSharedHtml($request, $response)) {
            // Inspect the origin policy before privateNoStore adds middleware directives.
            $this->retireOriginResponse($request, $response);
            $response->headers->set('X-Frontend-Cache', 'BYPASS');

            return $this->privateNoStore($response, $request);
        }

        if ($this->repeatsRemovedQueryValue($request, $response)) {
            // A template that reads the address by itself printed this visitor's number. Theirs alone, so not stored.
            $response->headers->set('X-Frontend-Cache', 'BYPASS');

            return $this->privateNoStore($response, $request);
        }

        $cacheable = $this->cacheResponse($pageCache, $request, $response);
        if ($cacheable && ! $request->isMethod('HEAD')) {
            $request->attributes->set(self::ORIGIN_DECISION_ATTRIBUTE, new HtmlCacheOriginDecisionData(cacheWriteSucceeded: true));
        }

        $request->attributes->set(self::CACHE_WRITE_SUCCEEDED_ATTRIBUTE, $cacheable && ! $request->isMethod('HEAD'));
        $response->headers->set('X-Frontend-Cache', 'MISS');

        if ($request->attributes->get(HtmlCachePublicationGuard::REJECTED_ATTRIBUTE) === true) {
            return $this->privateNoStore($response, $request);
        }

        $publicUntil = $cacheable ? null : $this->publicUntil($request);

        if ($cacheable || $publicUntil instanceof CarbonImmutable) {
            $this->stripConfiguredCookies($response);
        }

        return $this->applyCacheHeaders(
            $request,
            $response,
            forcePublic: $cacheable && ! $this->hasFragmentCacheData($request),
            publicUntil: $publicUntil,
        );
    }

    /**
     * When the copies of a page that could be stored but for a scheduled change of the
     * public-read rules have to be gone. A file on disk has no end of its own, a copy in a
     * browser or shared cache has. Null for a page that is kept out for any other reason.
     */
    private function publicUntil(Request $request): ?CarbonImmutable
    {
        if ($this->eligibilityReport($request)->reasons !== [HtmlCacheEligibilityReason::PublicReadTimeBounded]) {
            return null;
        }

        return resolve(HtmlCachePublicationGuard::class)->publicUntil($request);
    }

    private function cachedResponseAfterWaiting(PageCache $pageCache, Request $request): ?Response
    {
        $cachedPage = $pageCache->getCachePage($request);

        if (is_string($cachedPage)) {
            $response = $this->cachedPageResponse($pageCache, $request, $cachedPage, Response::HTTP_OK);
            $this->recordCacheHit($request, strlen((string) $response->getContent()));

            return $response;
        }

        $cachedErrorPage = $pageCache->getCacheErrorPage($request);

        if (is_string($cachedErrorPage)) {
            $this->recordCacheHit($request, strlen($cachedErrorPage));

            return $this->cachedPageResponse($pageCache, $request, $cachedErrorPage, Response::HTTP_NOT_FOUND, PageCache::ERROR_EXTENSION);
        }

        return null;
    }

    private function recordCacheHit(Request $request, int $bytesServed): void
    {
        if ($request->isMethod('HEAD')) {
            return;
        }

        RecordHtmlCacheHitAction::run($request, $bytesServed);
        ScheduleOriginStaleCachedUrlRefreshAction::run($request->fullUrl());
    }

    private function containsUnsafeSharedHtml(Request $request, Response $response): bool
    {
        if (! str_contains((string) $response->headers->get('Content-Type'), 'text/html')) {
            return false;
        }

        $content = $this->sharedContent($request, $response);

        try {
            $inspector = resolve(PublicHtmlSafetyInspector::class);

            if (! $this->hasMatchingSafeInspection($request, $content)
                && $inspector->containsAuthoringSurface($content)) {
                return $this->rejectSharedHtml($request, HtmlCacheEligibilityReason::UnsafePublicOutput);
            }

            if (! method_exists($inspector, 'containsBakedCsrfToken')) {
                return $this->rejectSharedHtml($request, HtmlCacheEligibilityReason::BakedSessionTokenInspectorUnavailable);
            }

            if ($inspector->containsBakedCsrfToken($content)) {
                return $this->rejectSharedHtml($request, HtmlCacheEligibilityReason::BakedSessionToken);
            }

            // Livewire will still add its script to this response, but with this visitor's token in it.
            return LivewireRuntimeInspector::isMissingFrom($content)
                && $this->rejectSharedHtml($request, HtmlCacheEligibilityReason::LivewireRuntimeMissing);
        } catch (Throwable) {
            return $this->rejectSharedHtml($request, HtmlCacheEligibilityReason::UnsafePublicOutput);
        }
    }

    private function repeatsRemovedQueryValue(Request $request, Response $response): bool
    {
        $values = $request->attributes->get(self::REMOVED_QUERY_VALUES_ATTRIBUTE);
        $content = is_array($values) && $values !== [] ? $this->sharedContent($request, $response) . $response->getContent() : '';

        // A real number has only signs that look the same in HTML, in an address and in a script. Anybody can put other
        // signs in an address, and those cannot be looked for in every way of writing them.
        return $content !== '' && array_any((array) $values, static fn (mixed $value): bool => ! is_string($value)
            || preg_match('/^[A-Za-z0-9._~-]*$/D', $value) !== 1
            || ($value !== '' && stripos($content, $value) !== false));
    }

    private function rejectSharedHtml(Request $request, HtmlCacheEligibilityReason $reason): bool
    {
        $request->attributes->set(self::ORIGIN_DECISION_ATTRIBUTE, new HtmlCacheOriginDecisionData(rejectionReason: $reason));

        return true;
    }

    private function hasMatchingSafeInspection(Request $request, string $content): bool
    {
        return $request->attributes->get(AssertPublicHtmlContainsNoAuthoringSurfaceAction::SAFE_INSPECTION_PASSED_ATTRIBUTE) === true
            && $request->attributes->get(AssertPublicHtmlContainsNoAuthoringSurfaceAction::SAFE_INSPECTION_HASH_ATTRIBUTE) === hash('xxh128', $content);
    }

    private function retireOriginResponse(Request $request, Response $response): void
    {
        if ($request->isMethod('HEAD')) {
            return;
        }

        $request->attributes->set(self::ORIGIN_DECISION_ATTRIBUTE, BuildHtmlCacheOriginDecisionAction::run($request, $response));

        try {
            RetireCachedUrlAction::run($request, $response);
        } catch (Throwable $throwable) {
            UnwritableFolder::noteOrThrow($throwable);
        }
    }

    private function privateNoStore(Response $response, Request $request): Response
    {
        // Consumers must retain the origin decision: these safety headers are
        // not evidence that the anonymous URL has become permanently private.
        $request->attributes->set(self::PRIVATE_RESPONSE_ATTRIBUTE, true);
        $response->headers->set('Cache-Control', 'private, no-store');

        // Each CDN reads its own directive ahead of Cache-Control, so every one is told not to store.
        foreach (self::EDGE_CACHE_HEADERS as $header) {
            $response->headers->set($header, 'no-store');
        }

        $response->headers->set('Pragma', 'no-cache');
        $response->headers->set('Expires', '0');

        return $response;
    }

    private function shouldBypassForAccessGate(Request $request): bool
    {
        if ($this->isMarkedByAccessGate($request)) {
            return true;
        }

        if (resolve(ActiveAccessGateAreaResolver::class)->hasBrowserToken($request)) {
            return true;
        }

        return resolve(ActiveAccessGateAreaResolver::class)->hasActiveArea();
    }

    private function isMarkedByAccessGate(Request $request): bool
    {
        return $request->attributes->get(self::ACCESS_GATE_ATTRIBUTE) === true;
    }

    private function shouldBypassHttpCache(Request $request, Response $response): bool
    {
        if (($request->query->count() > 0 && ! StatelessPaginationRequest::isCacheableVariant($request))
            || $this->isInertiaRequest($request)
            || $response->isServerError()) {
            return true;
        }

        return ! resolve(PublicResponseCachePolicy::class)->isCacheable($response);
    }

    private function requestsMarkdownRepresentation(Request $request): bool
    {
        return ($request->isMethod('GET') || $request->isMethod('HEAD'))
            && in_array('text/markdown', $request->getAcceptableContentTypes(), true);
    }

    private function shouldBypassCacheRead(Request $request): bool
    {
        if (! $request->isMethod('GET') && ! $request->isMethod('HEAD')) {
            return true;
        }

        if (! app()->environment('production') && $request->query->has('without_html_cache')) {
            return true;
        }

        if ($request->query->count() > 0 && ! StatelessPaginationRequest::isCacheableVariant($request)) {
            return true;
        }

        if (resolve(ConfiguredHtmlCacheBypassRules::class)->shouldBypass($request)) {
            return true;
        }

        if ($request->headers->has('X-Livewire') || $this->isInertiaRequest($request)) {
            return true;
        }

        if ($request->query->has('signature') || $request->headers->has('Authorization')) {
            return true;
        }

        // Last, because it may look the page up.
        return $this->isSignedInVisitor($request)
            ? $this->signedInVisitorRequiresPrivateRender($request)
            : $this->sessionCookieRequiresPrivateResponse($request) && ! $this->sessionVisitorMayReadStoredCopy($request);
    }

    /**
     * A signed-out visitor with a session may be served the stored copy of a declared page. This only
     * decides the read: anything rendered for them stays private (sessionCookieRequiresPrivateResponse).
     */
    private function sessionVisitorMayReadStoredCopy(Request $request): bool
    {
        if (! $request->hasSession() || SignedInVisitor::detect($request) || $this->isPrivateSessionPath($request)) {
            return false;
        }

        $pageCache = resolve(PageCache::class);

        // A flashed message, validation error or old form input shows only in a fresh render. The
        // page lookup comes last: without a stored copy to serve, there is nothing to look up.
        return ! $pageCache->sessionHasUserState($request)
            && $pageCache->hasStoredCopy($request)
            && resolve(AnonymousSessionPages::class)->matches($request);
    }

    private function isPrivateSessionPath(Request $request): bool
    {
        $privatePaths = config('capell-html-cache.anonymous_session_cookie.private_paths', []);

        return is_array($privatePaths) && $privatePaths !== [] && $request->is(...$privatePaths);
    }

    private function isSignedInVisitor(Request $request): bool
    {
        return $request->attributes->get(self::SIGNED_IN_ATTRIBUTE) === true;
    }

    /**
     * A signed-in visitor is served the shared copy: what differs per visitor comes from
     * fragments rendered for this request, or is fetched after the page loads. The copy is
     * skipped only where it cannot stand in for this visitor's page.
     */
    private function signedInVisitorRequiresPrivateRender(Request $request): bool
    {
        // Opt-out that restores a private render for every signed-in visitor.
        if (config('capell-html-cache.cache_skip_authenticated', false) === true) {
            return true;
        }

        // Paths the application declared hold per-session state.
        if ($this->isPrivateSessionPath($request)) {
            return true;
        }

        // A message or old form input flashed by the previous request appears only in a fresh
        // render, and serving the shared copy would let the session age it out unseen.
        return $this->sessionHasFlashData($request);
    }

    private function sessionHasFlashData(Request $request): bool
    {
        if (! $request->hasSession()) {
            return false;
        }

        $session = $request->session();

        return $session->get('_flash.old', []) !== [] || $session->get('_flash.new', []) !== [];
    }

    private function renderVisitorMissPrivately(Request $request, Closure $next): Response
    {
        // No render lock, uncacheable marker or retirement: one visitor's render says nothing
        // about the anonymous copy, and must not hold up or evict it.
        $response = $next($request);
        $request->attributes->set(
            self::ELIGIBILITY_REPORT_ATTRIBUTE,
            BuildHtmlCacheEligibilityReportAction::run($request, $response, inspectCacheState: false),
        );
        $response->headers->set('X-Frontend-Cache', 'BYPASS');

        return $this->privateNoStore($response, $request);
    }

    private function shouldForceCacheReadBypass(Request $request): bool
    {
        return $request->attributes->get(self::BYPASS_CACHE_READ_ATTRIBUTE) === true;
    }

    private function isInertiaRequest(Request $request): bool
    {
        if ($request->headers->has('X-Inertia')) {
            return true;
        }

        if ($request->headers->has('X-Inertia-Version')) {
            return true;
        }

        if ($request->headers->has('X-Inertia-Partial-Component')) {
            return true;
        }

        if ($request->headers->has('X-Inertia-Partial-Data')) {
            return true;
        }

        return $request->headers->has('X-Inertia-Reset');
    }

    private function cacheResponse(PageCache $pageCache, Request $request, Response $response): bool
    {
        // Failed fragment rendering is transient and must preserve the previous shell.
        if ($request->attributes->get(self::FRAGMENT_RENDER_FAILED_ATTRIBUTE) === true) {
            return false;
        }

        // Visitor-specific output never becomes a shared artefact. Only the request marker is
        // checked here: an origin no-store header still takes the retirement path below.
        if ($request->attributes->get(PrivateFrontendResponse::ATTRIBUTE) === true) {
            return false;
        }

        // The gate is asked while the page is made, after the cache was read. Its page is never
        // stored, and a copy from before is taken away: a refresh could only fail on it for good.
        if ($this->isMarkedByAccessGate($request)) {
            $request->attributes->set(self::ORIGIN_DECISION_ATTRIBUTE, new HtmlCacheOriginDecisionData(retirementReason: HtmlCacheEligibilityReason::AccessGated));

            if (! $request->isMethod('HEAD') && $pageCache->hasStoredCopy($request)) {
                RetireCachedUrlAction::run($request, $response);
            }

            return false;
        }

        // Deterministic origin policy changes must retire before any write-only rejection.
        $report = BuildHtmlCacheEligibilityReportAction::run($request, $response, inspectCacheState: false);
        $request->attributes->set(self::ELIGIBILITY_REPORT_ATTRIBUTE, $report);

        if (! $report->eligible) {
            $this->retireOriginResponse($request, $response);

            return false;
        }

        $fragmentRegistry = $this->fragmentRegistry();

        if ($fragmentRegistry?->references() !== []) {
            if (! str_contains((string) $response->headers->get('Content-Type'), 'text/html')) {
                return false;
            }

            if (! $this->hasFragmentCacheData($request)) {
                return false;
            }
        }

        if ($request->isMethod('HEAD')) {
            return true;
        }

        if (UnwritableFolder::isNoted()) {
            return false;
        }

        try {
            return $pageCache->cache($request, $response);
        } catch (Throwable $throwable) {
            UnwritableFolder::report($throwable);

            return false;
        }
    }

    private function renderWithFragmentCapture(Request $request, Closure $next): Response
    {
        $fragmentRegistry = $this->fragmentRegistry();

        if (! $fragmentRegistry instanceof RenderHookFragmentRegistry) {
            return $next($request);
        }

        $fragmentRegistry->beginCapture();

        try {
            $response = $next($request);
            $captured = (string) $response->getContent();

            if ($fragmentRegistry->references() === []) {
                return $response;
            }

            try {
                $response->setContent($fragmentRegistry->renderLive(
                    $captured,
                    resolve(RenderHookRegistry::class),
                    static fn (): string => '',
                ));
            } catch (Throwable $throwable) {
                report($throwable);
                $request->attributes->set(self::FRAGMENT_RENDER_FAILED_ATTRIBUTE, true);
                $response->setContent($this->removeFragmentTokens($captured, $fragmentRegistry));

                return $response;
            }

            if ($fragmentRegistry->hasFailures()) {
                $request->attributes->set(self::FRAGMENT_RENDER_FAILED_ATTRIBUTE, true);

                return $response;
            }

            try {
                $fragmentCache = $fragmentRegistry->prepareCache(
                    $captured,
                    static fn (string $html): string => resolve(HtmlMinifier::class)->minify($html),
                );
                $request->attributes->set(self::FRAGMENT_CACHE_DATA_ATTRIBUTE, $fragmentCache);
            } catch (Throwable $throwable) {
                report($throwable);
                $request->attributes->set(self::FRAGMENT_RENDER_FAILED_ATTRIBUTE, true);
            }

            return $response;
        } finally {
            $fragmentRegistry->endCapture();
        }
    }

    private function fragmentRegistry(): ?RenderHookFragmentRegistry
    {
        return app()->bound(RenderHookFragmentRegistry::class)
            ? resolve(RenderHookFragmentRegistry::class)
            : null;
    }

    private function hasFragmentCacheData(Request $request): bool
    {
        return $request->attributes->get(self::FRAGMENT_CACHE_DATA_ATTRIBUTE) instanceof RenderHookFragmentCacheData;
    }

    private function sharedContent(Request $request, Response $response): string
    {
        $fragmentCache = $request->attributes->get(self::FRAGMENT_CACHE_DATA_ATTRIBUTE);

        return $fragmentCache instanceof RenderHookFragmentCacheData
            ? $fragmentCache->shell
            : (string) $response->getContent();
    }

    private function removeFragmentTokens(string $content, RenderHookFragmentRegistry $fragmentRegistry): string
    {
        foreach ($fragmentRegistry->references() as $reference) {
            $content = str_replace($reference->token, '', $content);
        }

        return $content;
    }

    private function cachedPageResponse(PageCache $pageCache, Request $request, string $content, int $statusCode, string $extension = '.html'): Response
    {
        if ($request->isMethod('HEAD')) {
            return $this->cacheHitResponse(
                $request,
                '',
                $statusCode,
                fragmented: $pageCache->hasCacheFragmentData($request, $extension),
                storedContent: $content,
            );
        }

        $fragmentCache = $pageCache->getCacheFragmentData($request, $extension);

        if (! $fragmentCache instanceof RenderHookFragmentCacheData) {
            return $this->cacheHitResponse($request, $content, $statusCode);
        }

        if ($request->attributes->get(self::SHELL_VERIFICATION_ATTRIBUTE) === true) {
            return $this->cacheHitResponse($request, $fragmentCache->shell, $statusCode, fragmented: true);
        }

        try {
            $fragmentRegistry = $this->fragmentRegistry();
            $renderHookRegistry = app()->bound(RenderHookRegistry::class) ? resolve(RenderHookRegistry::class) : null;

            if (! $fragmentRegistry instanceof RenderHookFragmentRegistry || ! $renderHookRegistry instanceof RenderHookRegistry) {
                throw new RuntimeException('Render hook fragment services are unavailable for a fragmented cache hit.');
            }

            $content = $fragmentRegistry->renderCached(
                $fragmentCache,
                $renderHookRegistry,
                static fn (): string => '',
            );
        } catch (Throwable $throwable) {
            report($throwable);
            $content = $fragmentCache->shell;
        }

        return $this->cacheHitResponse($request, $content, $statusCode, fragmented: true);
    }

    /**
     * @param  string|null  $storedContent  the stored bytes when the answer leaves them out, as it does for HEAD
     */
    private function cacheHitResponse(Request $request, string $content, int $statusCode, bool $fragmented = false, ?string $storedContent = null): Response
    {
        $response = $this->stripConfiguredCookies(response($content, $statusCode));
        $response->headers->set('Content-Type', 'text/html');
        $response->headers->set('X-Frontend-Cache', 'HIT');

        // The shared bytes are safe for anyone, but a signed-in response also carries the
        // visitor's refreshed session cookie, so no shared cache may store it.
        if ($fragmented || $this->isSignedInVisitor($request)) {
            return $this->privateNoStore($response, $request);
        }

        $response = $this->applyCacheHeaders($request, $response, forcePublic: true);

        // The bytes name the copy. One made again differs, and a page that was withdrawn or closed
        // never gets here, so nobody is told to keep a copy that is no longer the public one.
        if ($statusCode === Response::HTTP_OK) {
            $response->setEtag(hash('xxh128', $storedContent ?? $content), weak: true);
            $response->isNotModified($request);
        }

        return $response;
    }

    private function coalescingRetryResponse(Request $request): Response
    {
        return $this->privateNoStore(response(
            __('capell-html-cache::cache.retry'),
            Response::HTTP_SERVICE_UNAVAILABLE,
            [
                'Content-Type' => 'text/plain; charset=UTF-8',
                'Retry-After' => $this->positiveConfigInteger('capell-html-cache.request_coalescing.wait_seconds', 3),
            ],
        ), $request);
    }

    private function applyCacheHeaders(
        Request $request,
        Response $response,
        bool $applySurrogateKey = true,
        bool $forcePublic = false,
        bool $keepOriginHeaders = false,
        ?CarbonImmutable $publicUntil = null,
    ): Response {
        if (! $forcePublic && $request->attributes->get(self::FRAGMENT_RENDER_FAILED_ATTRIBUTE) === true) {
            return $this->privateNoStore($response, $request);
        }

        if (! $forcePublic && $this->hasFragmentCacheData($request)) {
            return $this->privateNoStore($response, $request);
        }

        if (! $forcePublic && $this->shouldBypassHttpCache($request, $response)) {
            return $this->privateNoStore($response, $request);
        }

        if (! $forcePublic && $this->eligibilityReport($request)->hasReason(HtmlCacheEligibilityReason::PackageCacheBlocking)) {
            return $this->privateNoStore($response, $request);
        }

        if (! $forcePublic && $this->eligibilityReport($request)->hasReason(HtmlCacheEligibilityReason::PackageSensitiveOutput)) {
            return $this->privateNoStore($response, $request);
        }

        if (! $forcePublic && (
            (! $request->isMethod('GET') && ! $request->isMethod('HEAD'))
            || $this->isSignedInRequest($request)
        )) {
            return $this->privateNoStore($response, $request);
        }

        if (! $forcePublic && str_contains((string) $response->headers->get('Cache-Control'), 'public')) {
            return resolve(HtmlCachePublicationGuard::class)->mayStayPublic($request)
                ? $this->capRouteStaleWhileRevalidate($response)
                : $this->privateNoStore($response, $request);
        }

        if ($keepOriginHeaders) {
            return $response;
        }

        $cacheControl = $forcePublic
            ? sprintf('public, s-maxage=%d, max-age=%d, stale-while-revalidate=%d', $this->sharedMaxAge(), $this->browserMaxAge(), $this->staleWhileRevalidateSeconds())
            : $this->cacheControlUntil($publicUntil);

        if ($cacheControl === null) {
            return $this->privateNoStore($response, $request);
        }

        if (! $forcePublic) {
            // A CDN reads its own directive first, and nobody has shortened that one.
            foreach (self::EDGE_CACHE_HEADERS as $header) {
                $response->headers->remove($header);
            }
        }

        $response->headers->set('Cache-Control', $cacheControl);
        $vary = implode(', ', config('capell-html-cache.cache_vary_headers', ['Accept-Encoding']));

        // Stale refresh validates this response again after middleware has written it.
        if (trim($vary) === '') {
            $response->headers->remove('Vary');
        } else {
            $response->headers->set('Vary', $vary);
        }

        if ($applySurrogateKey) {
            $this->applySurrogateKey($request, $response);
        }

        return $response;
    }

    /**
     * A lifetime that is over before the moment, with no stale use after it. Ages count whole
     * seconds, so one is kept back. The page is not in the store's index either, so an edit may
     * not purge it from a CDN: another reason to allow no stale copy.
     */
    private function cacheControlUntil(?CarbonImmutable $moment): ?string
    {
        $seconds = $moment instanceof CarbonImmutable
            ? $moment->getTimestamp() - CarbonImmutable::now()->getTimestamp() - 1
            : 0;

        return $seconds < 1 ? null : sprintf(
            'public, s-maxage=%d, max-age=%d, must-revalidate',
            min($this->sharedMaxAge(), $seconds),
            min($this->browserMaxAge(), $seconds),
        );
    }

    private function applySurrogateKey(Request $request, Response $response): void
    {
        $keys = [];

        try {
            $context = resolve(FrontendContextReader::class);

            if ($context->page() instanceof Pageable) {
                $keys[] = 'page-' . $context->page()->getKey();
            }

            if ($context->site() instanceof Site) {
                $keys[] = 'site-' . $context->site()->getKey();
            }

            if ($context->language() instanceof Language) {
                $keys[] = 'lang-' . $context->language()->code;
            }
        } catch (Exception) {
            // Frontend context is optional for non-page responses.
        }

        $keys = [
            ...$keys,
            ...ResolveEdgeCacheTagsAction::run($request),
            ...resolve(ExtensionCacheSafetyResolver::class)->cacheTags(),
        ];

        $keys = SurrogateKeyNormalizer::normalize($keys);

        if ($keys !== []) {
            // Cache-Tag is consumed and removed by Cloudflare. Surrogate-Key is
            // forwarded to visitors by every other edge, so it is opt-in for
            // deployments whose proxy strips it. Purges build their own keys.
            if (config('capell-html-cache.expose_surrogate_key_header', false) === true) {
                $response->headers->set('Surrogate-Key', implode(' ', $keys));
            }

            $response->headers->set('Cache-Tag', implode(',', $keys));
        }
    }

    private function eligibilityReport(Request $request): HtmlCacheEligibilityReportData
    {
        $report = $request->attributes->get(self::ELIGIBILITY_REPORT_ATTRIBUTE);

        if ($report instanceof HtmlCacheEligibilityReportData) {
            return $report;
        }

        $report = BuildHtmlCacheEligibilityReportAction::run($request, inspectCacheState: false);
        $request->attributes->set(self::ELIGIBILITY_REPORT_ATTRIBUTE, $report);

        return $report;
    }

    private function hasSessionCookie(Request $request): bool
    {
        $sessionCookieName = config('session.cookie');

        return is_string($sessionCookieName)
            && $sessionCookieName !== ''
            && $request->cookies->has($sessionCookieName);
    }

    private function hasIncomingSessionCookie(Request $request): bool
    {
        return $request->attributes->get(self::INCOMING_SESSION_COOKIE_ATTRIBUTE, false) === true;
    }

    private function sessionCookieRequiresPrivateResponse(Request $request): bool
    {
        if (! $this->hasIncomingSessionCookie($request)) {
            return false;
        }

        if ($this->isSignedInVisitor($request) || SignedInVisitor::detect($request)) {
            return true;
        }

        if ($this->isPrivateSessionPath($request)) {
            return true;
        }

        $sharedPaths = config('capell-html-cache.anonymous_session_cookie.shared_paths', []);

        return ! is_array($sharedPaths) || $sharedPaths === [] || ! $request->is(...$sharedPaths);
    }

    private function stripCookiesForCacheableAnonymousRequest(Request $request, Response $response): Response
    {
        if ((! $request->isMethod('GET') && ! $request->isMethod('HEAD')) || $this->sessionCookieRequiresPrivateResponse($request) || $request->headers->has('Authorization')) {
            return $response;
        }

        if (! in_array($response->getStatusCode(), [Response::HTTP_OK, Response::HTTP_NOT_FOUND], true)) {
            return $response;
        }

        if (! resolve(ExtensionCacheSafetyResolver::class)->isPublicCacheSafe()) {
            return $response;
        }

        return $this->stripConfiguredCookies($response);
    }

    private function stripConfiguredCookies(Response $response): Response
    {
        return CacheableResponseCookieStripper::strip($response);
    }

    private function sharedMaxAge(): int
    {
        $configuredSharedMaxAge = config('capell-html-cache.http_cache.shared_max_age');

        if (is_numeric($configuredSharedMaxAge)) {
            return max(0, (int) $configuredSharedMaxAge);
        }

        $configuredCacheTtl = config('capell-html-cache.cache_ttl');
        $cacheTtl = is_numeric($configuredCacheTtl) ? max(0, (int) $configuredCacheTtl) : 3600;

        return intdiv($cacheTtl, 6);
    }

    private function browserMaxAge(): int
    {
        return $this->nonNegativeConfigInteger('capell-html-cache.http_cache.browser_max_age', 60);
    }

    private function isSignedInRequest(Request $request): bool
    {
        // A remember-me cookie signs the visitor in without a session cookie on the request,
        // so a route's own public header must not let a signed-in render reach a shared cache.
        return $this->sessionCookieRequiresPrivateResponse($request)
            || $request->headers->has('Authorization')
            || $this->isSignedInVisitor($request)
            || SignedInVisitor::detect($request)
            || UserSetDuringRequest::detect($request);
    }

    /**
     * A route that sends its own public header keeps its ages, but its stale window is held to
     * the same bound as ours: without a ready edge purge nothing removes a withdrawn page.
     */
    private function capRouteStaleWhileRevalidate(Response $response): Response
    {
        $routeValue = $response->headers->getCacheControlDirective('stale-while-revalidate');

        if (! is_string($routeValue) || ! ctype_digit($routeValue)) {
            return $response;
        }

        $cap = $this->staleWhileRevalidateSeconds();

        if ((int) $routeValue > $cap) {
            $response->headers->addCacheControlDirective('stale-while-revalidate', (string) $cap);
        }

        return $response;
    }

    private function staleWhileRevalidateSeconds(): int
    {
        $staleWhileRevalidate = $this->nonNegativeConfigInteger('capell-html-cache.http_cache.stale_while_revalidate', 86400);

        if ($this->edgePurgeIsReady()) {
            return $staleWhileRevalidate;
        }

        // Without a working edge purge nothing removes a withdrawn page from shared caches,
        // so they may only keep serving it for this short window after it expires.
        return min(
            $staleWhileRevalidate,
            $this->nonNegativeConfigInteger('capell-html-cache.http_cache.unpurged_stale_while_revalidate', 60),
        );
    }

    private function edgePurgeIsReady(): bool
    {
        $readiness = InspectEdgeCachePurgeReadinessAction::run();

        return $readiness->driver !== 'null' && $readiness->isReady();
    }

    private function nonNegativeConfigInteger(string $key, int $default): int
    {
        $value = config($key, $default);

        return is_numeric($value) ? max(0, (int) $value) : $default;
    }

    private function positiveConfigInteger(string $key, int $default): int
    {
        return max(1, $this->nonNegativeConfigInteger($key, $default));
    }
}
