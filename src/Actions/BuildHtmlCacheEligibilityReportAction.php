<?php

declare(strict_types=1);

namespace Capell\HtmlCache\Actions;

use Capell\Core\Contracts\Pageable;
use Capell\Core\Enums\UrlTypeEnum;
use Capell\Core\Models\PageUrl;
use Capell\Frontend\Actions\AssertPublicRenderContractAction;
use Capell\Frontend\Data\RenderHookFragmentCacheData;
use Capell\Frontend\Support\Render\RenderHookFragmentRegistry;
use Capell\Frontend\Support\Security\PublicHtmlSafetyInspector;
use Capell\HtmlCache\Data\HtmlCacheEligibilityReportData;
use Capell\HtmlCache\Enums\HtmlCacheEligibilityReason;
use Capell\HtmlCache\Http\Middleware\HtmlCacheMiddleware;
use Capell\HtmlCache\Models\CachedModelUrl;
use Capell\HtmlCache\Models\StaleCachedUrl;
use Capell\HtmlCache\Support\Cache\ConfiguredHtmlCacheBypassRules;
use Capell\HtmlCache\Support\Cache\HtmlCachePathResolver;
use Capell\HtmlCache\Support\Cache\PageCache;
use Capell\HtmlCache\Support\Cache\PublicResponseCachePolicy;
use Capell\HtmlCache\Support\Cache\SignedInVisitor;
use Capell\HtmlCache\Support\Cache\StatelessPaginationRequest;
use Capell\HtmlCache\Support\Cache\UserSetDuringRequest;
use Capell\HtmlCache\Support\Extensions\ExtensionCacheSafetyResolver;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * @method static HtmlCacheEligibilityReportData run(Request $request, ?Response $response = null, ?PageUrl $pageUrl = null, bool $inspectCacheState = true)
 */
final class BuildHtmlCacheEligibilityReportAction
{
    use AsFake;
    use AsObject;

    public function handle(Request $request, ?Response $response = null, ?PageUrl $pageUrl = null, bool $inspectCacheState = true): HtmlCacheEligibilityReportData
    {
        $reasons = [
            ...$this->requestReasons($request, $response instanceof Response),
            ...$this->configurationReasons(),
            ...$this->packageReasons(),
            ...$this->staleClaimReasons($request),
            ...$this->pageUrlReasons($pageUrl),
            ...($response instanceof Response ? $this->responseReasons($request, $response) : []),
        ];

        $reasons = $this->deduplicateReasons($reasons);

        // PageCache reads may delete expired files; inventories supply scoped metadata separately.
        $cachedUrl = $inspectCacheState ? $this->latestCachedUrl($request) : null;
        $staleCachedUrl = $inspectCacheState ? $this->latestStaleCachedUrl($request) : null;
        $cacheState = $inspectCacheState ? $this->cacheState($request, $cachedUrl, $staleCachedUrl) : 'unknown';

        return new HtmlCacheEligibilityReportData(
            url: $request->getUri(),
            eligible: $reasons === [],
            reasons: $reasons,
            blockingPackages: resolve(ExtensionCacheSafetyResolver::class)->blockingPackageNames(),
            cacheTags: resolve(ExtensionCacheSafetyResolver::class)->cacheTags(),
            cacheState: $cacheState,
            stale: $staleCachedUrl instanceof StaleCachedUrl && ! $staleCachedUrl->isTerminal(),
            lastCachedAt: $cachedUrl?->cached_at?->toIso8601String(),
            fragmented: $this->fragmentKeys() !== [],
            fragmentKeys: $this->fragmentKeys(),
            // Runtime eligibility is a hot path; only scoped inspections read metrics.
            requestMetrics: $pageUrl instanceof PageUrl ? ReadHtmlCacheRequestMetricsAction::run($request, $pageUrl) : null,
        );
    }

    /**
     * @return list<HtmlCacheEligibilityReason>
     */
    public function requestReasons(Request $request, bool $forCacheWrite = false): array
    {
        $reasons = [];

        if (! $request->isMethod('GET') && ! $request->isMethod('HEAD')) {
            $reasons[] = HtmlCacheEligibilityReason::NonGetRequest;
        }

        if ($request->query->has('signature')) {
            $reasons[] = HtmlCacheEligibilityReason::SignedPreviewRequest;
        } elseif ($request->query->count() > 0 && ! StatelessPaginationRequest::isCacheableVariant($request)) {
            $reasons[] = HtmlCacheEligibilityReason::QueryStringPresent;
        }

        if ($request->headers->has('X-Livewire')) {
            $reasons[] = HtmlCacheEligibilityReason::LivewireRequest;
        }

        if ($this->isInertiaRequest($request)) {
            $reasons[] = HtmlCacheEligibilityReason::InertiaRequest;
        }

        if ($request->headers->has('Authorization')) {
            $reasons[] = HtmlCacheEligibilityReason::AuthorizationHeaderPresent;
        }

        if (resolve(ConfiguredHtmlCacheBypassRules::class)->shouldBypass($request)) {
            $reasons[] = HtmlCacheEligibilityReason::ConfiguredBypassRule;
        }

        if ($this->isVisitorSpecificRequest($request, $forCacheWrite)) {
            $reasons[] = HtmlCacheEligibilityReason::AuthenticatedOrSessionRequest;
        }

        return $reasons;
    }

    /**
     * @return list<HtmlCacheEligibilityReason>
     */
    private function configurationReasons(): array
    {
        if (config('capell-html-cache.enabled', true) !== true) {
            return [HtmlCacheEligibilityReason::CacheDisabled];
        }

        if (config('capell-html-cache.write_enabled', true) !== true) {
            return [HtmlCacheEligibilityReason::CacheWriteDisabled];
        }

        return [];
    }

    /**
     * @return list<HtmlCacheEligibilityReason>
     */
    private function packageReasons(): array
    {
        return resolve(ExtensionCacheSafetyResolver::class)->blockingReasonCodes();
    }

    /**
     * @return list<HtmlCacheEligibilityReason>
     */
    private function staleClaimReasons(Request $request): array
    {
        $staleCachedUrlId = $request->attributes->get(HtmlCacheMiddleware::STALE_CACHE_ID_ATTRIBUTE);
        $claimToken = $request->attributes->get(HtmlCacheMiddleware::STALE_CACHE_CLAIM_TOKEN_ATTRIBUTE);

        if ($staleCachedUrlId === null && $claimToken === null) {
            return [];
        }

        if (! is_numeric($staleCachedUrlId) || ! is_string($claimToken) || $claimToken === '') {
            return [HtmlCacheEligibilityReason::StaleClaimInvalid];
        }

        $claimIsCurrent = StaleCachedUrl::query()
            ->whereKey((int) $staleCachedUrlId)
            ->where('status', StaleCachedUrl::STATUS_PROCESSING)
            ->where('claim_token', $claimToken)
            ->exists();

        return $claimIsCurrent ? [] : [HtmlCacheEligibilityReason::StaleClaimInvalid];
    }

    /**
     * @return list<HtmlCacheEligibilityReason>
     */
    private function pageUrlReasons(?PageUrl $pageUrl): array
    {
        if (! $pageUrl instanceof PageUrl) {
            return [];
        }

        $reasons = [];

        if ($pageUrl->siteDomain === null) {
            $reasons[] = HtmlCacheEligibilityReason::MissingSiteDomain;
        }

        if ($pageUrl->type === UrlTypeEnum::Redirect || $pageUrl->type === UrlTypeEnum::Redirect->value) {
            $reasons[] = HtmlCacheEligibilityReason::RedirectUrl;
        }

        if (! $pageUrl->pageable instanceof Pageable) {
            $reasons[] = HtmlCacheEligibilityReason::UnpublishedPage;
        }

        return $reasons;
    }

    /**
     * @return list<HtmlCacheEligibilityReason>
     */
    private function responseReasons(Request $request, Response $response): array
    {
        $reasons = [];

        if (! in_array($response->getStatusCode(), [Response::HTTP_OK, Response::HTTP_NOT_FOUND], true)) {
            $reasons[] = HtmlCacheEligibilityReason::UncacheableResponseStatus;
        }

        if (! str_contains((string) $response->headers->get('Content-Type'), 'text/html')) {
            $reasons[] = HtmlCacheEligibilityReason::NonHtmlResponse;
        }

        $reasons = [...$reasons, ...resolve(PublicResponseCachePolicy::class)->reasons($response)];

        if ($this->containsAuthoringSurface($request, $response)) {
            $reasons[] = HtmlCacheEligibilityReason::UnsafePublicOutput;
        }

        $bakedSessionTokenReason = $this->bakedSessionTokenReason($request, $response);

        if ($bakedSessionTokenReason instanceof HtmlCacheEligibilityReason) {
            $reasons[] = $bakedSessionTokenReason;
        }

        if ($response->getStatusCode() !== Response::HTTP_NOT_FOUND && ! $this->frontendContextShouldCache()) {
            $reasons[] = HtmlCacheEligibilityReason::FrontendContextNotCacheable;
        }

        $pageCacheReason = resolve(PageCache::class)->rejectionReason($request, $response);

        if ($pageCacheReason instanceof HtmlCacheEligibilityReason) {
            $reasons[] = $pageCacheReason;
        }

        return $reasons;
    }

    /**
     * @param  list<HtmlCacheEligibilityReason>  $reasons
     * @return list<HtmlCacheEligibilityReason>
     */
    private function deduplicateReasons(array $reasons): array
    {
        $seen = [];
        $deduplicated = [];

        foreach ($reasons as $reason) {
            $key = $reason->value;

            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $deduplicated[] = $reason;
        }

        return $deduplicated;
    }

    private function containsAuthoringSurface(Request $request, Response $response): bool
    {
        if (! str_contains((string) $response->headers->get('Content-Type'), 'text/html')) {
            return false;
        }

        try {
            AssertPublicRenderContractAction::run($this->sharedContentResponse($request, $response));

            return false;
        } catch (Throwable) {
            return true;
        }
    }

    private function frontendContextShouldCache(): bool
    {
        return true;
    }

    /**
     * A baked CSRF token (`<input type="hidden" name="_token" ...>`) is bound
     * to whoever's session rendered the response. It is legitimate in any
     * single-visitor response — including a fragment sub-request — but must
     * never reach the *shared* HTML cache: every later visitor would be
     * served that one visitor's token and their own submission would fail.
     * This is a cache-eligibility signal only, deliberately
     * separate from {@see containsAuthoringSurface()}'s admin/authoring leak
     * check.
     *
     * A released html-cache package can briefly coexist with an older
     * capell-app/frontend package while Composer constraints are coordinated.
     * That mismatch must fail closed: an unavailable or failing inspector
     * makes the response ineligible for the shared cache rather than risking
     * a cross-visitor token leak or a public-response fatal. The explicit
     * reason code keeps the version/configuration fault diagnosable.
     */
    private function bakedSessionTokenReason(Request $request, Response $response): ?HtmlCacheEligibilityReason
    {
        if (! str_contains((string) $response->headers->get('Content-Type'), 'text/html')) {
            return null;
        }

        try {
            $inspector = resolve(PublicHtmlSafetyInspector::class);

            if (! method_exists($inspector, 'containsBakedCsrfToken')) {
                return HtmlCacheEligibilityReason::BakedSessionTokenInspectorUnavailable;
            }

            return $inspector->containsBakedCsrfToken($this->sharedContent($request, $response))
                ? HtmlCacheEligibilityReason::BakedSessionToken
                : null;
        } catch (Throwable) {
            return HtmlCacheEligibilityReason::BakedSessionTokenInspectorUnavailable;
        }
    }

    private function cacheState(Request $request, ?CachedModelUrl $cachedUrl, ?StaleCachedUrl $staleCachedUrl): string
    {
        $previousRequest = null;
        $isolatedOrigin = resolve(HtmlCachePathResolver::class)->nonStandardPortForRequest($request) !== null;

        try {
            // Standard-port diagnostics retain their historical ambient read root.
            if ($isolatedOrigin) {
                $previousRequest = resolve('request');
                app()->instance('request', $request);
            }

            $pageCache = resolve(PageCache::class);

            if ($pageCache->getCachePage($request) !== false || $pageCache->getCacheErrorPage($request) !== false) {
                return 'hit';
            }
        } catch (Throwable) {
            return 'unknown';
        } finally {
            if ($previousRequest !== null) {
                app()->instance('request', $previousRequest);
            }
        }

        if ($staleCachedUrl instanceof StaleCachedUrl && ! $staleCachedUrl->isTerminal()) {
            return 'stale';
        }

        if ($cachedUrl instanceof CachedModelUrl) {
            return 'indexed';
        }

        return 'missing';
    }

    private function latestCachedUrl(Request $request): ?CachedModelUrl
    {
        if (! $this->cachedModelUrlsTableExists()) {
            return null;
        }

        return CachedModelUrl::query()
            ->where('url_hash', CachedModelUrl::hashUrl($request->getUri()))
            ->latest('cached_at')
            ->first();
    }

    private function latestStaleCachedUrl(Request $request): ?StaleCachedUrl
    {
        if (! $this->staleCachedUrlsTableExists()) {
            return null;
        }

        return StaleCachedUrl::query()
            ->where('url_hash', CachedModelUrl::hashUrl($request->getUri()))
            ->latest('updated_at')
            ->first();
    }

    private function cachedModelUrlsTableExists(): bool
    {
        try {
            return Schema::hasTable((new CachedModelUrl)->getTable());
        } catch (Throwable) {
            return false;
        }
    }

    private function staleCachedUrlsTableExists(): bool
    {
        try {
            return Schema::hasTable((new StaleCachedUrl)->getTable());
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * A write needs an anonymous request without a session. A signed-in visitor may still read the
     * shared copy unless the operator keeps them private. The signed-in marker survives the
     * frontend clearing the request's user resolver for its anonymous render.
     */
    private function isVisitorSpecificRequest(Request $request, bool $forCacheWrite): bool
    {
        $signedIn = $request->attributes->get(HtmlCacheMiddleware::SIGNED_IN_ATTRIBUTE) === true
            || SignedInVisitor::detect($request);

        if ($forCacheWrite) {
            // A user signed in by the render itself leaves nothing on the request beforehand.
            return $signedIn || $this->hasSessionCookie($request) || UserSetDuringRequest::detect($request);
        }

        if ($signedIn) {
            return config('capell-html-cache.cache_skip_authenticated', false) === true;
        }

        return $this->hasSessionCookie($request);
    }

    private function hasSessionCookie(Request $request): bool
    {
        $sessionCookieName = config('session.cookie');

        return is_string($sessionCookieName)
            && $sessionCookieName !== ''
            && $request->cookies->has($sessionCookieName);
    }

    private function isInertiaRequest(Request $request): bool
    {
        return array_any(['X-Inertia', 'X-Inertia-Version', 'X-Inertia-Partial-Component', 'X-Inertia-Partial-Data', 'X-Inertia-Reset'], fn (string $header): bool => $request->headers->has($header));
    }

    /** @return list<string> */
    private function fragmentKeys(): array
    {
        if (! app()->bound(RenderHookFragmentRegistry::class)) {
            return [];
        }

        return array_values(array_map(
            static fn (object $reference): string => $reference->stableKey,
            resolve(RenderHookFragmentRegistry::class)->references(),
        ));
    }

    private function sharedContent(Request $request, Response $response): string
    {
        $fragmentCache = $request->attributes->get(HtmlCacheMiddleware::FRAGMENT_CACHE_DATA_ATTRIBUTE);

        return $fragmentCache instanceof RenderHookFragmentCacheData
            ? $fragmentCache->shell
            : (string) $response->getContent();
    }

    private function sharedContentResponse(Request $request, Response $response): Response
    {
        $sharedResponse = clone $response;
        $sharedResponse->setContent($this->sharedContent($request, $response));

        return $sharedResponse;
    }
}
