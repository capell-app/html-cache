<?php

declare(strict_types=1);

namespace Capell\HtmlCache\Support\StaticSite;

use Capell\Core\Actions\ResolvePublicPageableMorphTypesAction;
use Capell\Core\Actions\SiteDomains\ResolveSiteDomainUrlAction;
use Capell\Core\Actions\Translations\ResolveLanguageFallbackChainAction;
use Capell\Core\Actions\VisitUrlAction;
use Capell\Core\Enums\UrlTypeEnum;
use Capell\Core\Events\UrlVisitFailed;
use Capell\Core\Exceptions\UrlVisitFailedException;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Models\Translation;
use Capell\HtmlCache\Actions\DeleteCachedUrlArtefactsAction;
use Capell\HtmlCache\Actions\RetireCachedUrlAction;
use Capell\HtmlCache\Data\HtmlCacheOriginDecisionData;
use Capell\HtmlCache\Http\Middleware\HtmlCacheMiddleware;
use Capell\HtmlCache\Support\Cache\HtmlCachePathResolver;
use Capell\HtmlCache\Support\ModelServing\RetrievedModelStore;
use Closure;
use Illuminate\Contracts\Database\Eloquent\Builder as BuilderContract;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

final class StaticSiteGenerator
{
    /** Pages between progress lines. A full Demo generation is silent for about 11 minutes without them. */
    public const int ProgressEvery = 50;

    public function __construct(
        public Site $site,
        private readonly bool $refresh = false,
    ) {}

    public function process(
        ?Closure $start = null,
        ?Closure $prepare = null,
        ?Closure $checkpoint = null,
        ?Closure $end = null,
        ?Closure $progress = null,
    ): void {
        $this->site->loadMissing('siteDomains');
        throw_if($this->site->siteDomains->isEmpty(), RuntimeException::class, 'No site domains found for static HTML generation.');

        foreach ($this->site->siteDomains as $siteDomain) {
            $this->processSiteDomain($siteDomain, $start, $prepare, $checkpoint, $end, $progress);
        }
    }

    /**
     * Renders the next batch of this domain's page URLs after $afterPageUrlId, in id order.
     * A page that fails to render is logged and skipped, so one broken page never stops the warm.
     *
     * @param  (Closure(): bool)|null  $endEarly  asked after each page; the rest of the batch is left when it says yes
     * @param  (Closure(PageUrl): void)|null  $beforePage
     * @return int|null the last page URL id visited, or null when the domain has no more URLs
     */
    public function warmPageUrlBatch(SiteDomain $siteDomain, int $afterPageUrlId, int $limit, ?Closure $endEarly = null, ?Closure $beforePage = null): ?int
    {
        $pageUrls = $this->generatablePageUrlsQuery($siteDomain)
            ->where('id', '>', $afterPageUrlId)
            ->orderBy('id')
            ->limit(max(1, $limit))
            ->get();

        foreach ($pageUrls as $pageUrl) {
            $pageUrl->setRelation('siteDomain', $siteDomain);
            $beforePage?->__invoke($pageUrl);

            try {
                $this->visitUrl($pageUrl->full_url, $pageUrl->pageable_type === (new Page)->getMorphClass() ? $pageUrl->pageable_id : null);
            } catch (Throwable $throwable) {
                Log::warning('HTML cache warm skipped a page that did not render.', [
                    'page_url_id' => $pageUrl->id,
                    'exception' => $throwable::class,
                ]);
            }

            if ($endEarly instanceof Closure && $endEarly()) {
                return $pageUrl->id;
            }
        }

        $last = $pageUrls->last();

        return $last instanceof PageUrl && $pageUrls->count() >= max(1, $limit) ? $last->id : null;
    }

    private function processSiteDomain(
        SiteDomain $siteDomain,
        ?Closure $start,
        ?Closure $prepare,
        ?Closure $checkpoint,
        ?Closure $end,
        ?Closure $progress,
    ): void {
        $start?->__invoke($this->site, $siteDomain);

        $totalUrls = $this->loadUrlCount($siteDomain);
        $totalUrls += $this->processExtensionHandlers($siteDomain, $checkpoint);

        $prepare?->__invoke($totalUrls, $siteDomain);
        $this->visitAllUrls($siteDomain, $this->withProgress($checkpoint, $progress, $totalUrls, $siteDomain));
        $end?->__invoke($this->site, $siteDomain);
    }

    /**
     * Wraps the checkpoint so one line (count, total, elapsed) goes to $progress every ProgressEvery pages.
     * Extension URLs are counted in the total but visited before this wrapper, so the count starts at zero here.
     */
    private function withProgress(?Closure $checkpoint, ?Closure $progress, int $total, SiteDomain $siteDomain): ?Closure
    {
        if (! $progress instanceof Closure) {
            return $checkpoint;
        }

        $visited = 0;
        $startedAt = hrtime(true);

        return function (string $url) use ($checkpoint, $progress, $total, $siteDomain, &$visited, $startedAt): void {
            $checkpoint?->__invoke($url);
            $visited++;

            if ($visited % self::ProgressEvery === 0) {
                $progress(sprintf(
                    '%s: %d of %d pages, %ds elapsed',
                    $siteDomain->domain,
                    $visited,
                    $total,
                    (int) ((hrtime(true) - $startedAt) / 1_000_000_000),
                ));
            }
        };
    }

    private function loadUrlCount(SiteDomain $siteDomain): int
    {
        $siteDomain->loadCount([
            'pageUrls' => fn (Builder $query): Builder => $query->whereHasMorph(
                'pageable',
                ResolvePublicPageableMorphTypesAction::run(),
                fn (BuilderContract $query): BuilderContract => $query->whereHas(
                    'blueprint',
                    fn (BuilderContract $query): BuilderContract => $query->enabled()->accessible(),
                )->publishedDate(),
            )->where('status', true)->where(fn (Builder $query): Builder => $query->whereNull('type')->orWhere('type', '!=', UrlTypeEnum::Redirect)),
        ]);

        return (int) $siteDomain->page_urls_count + count($this->fallbackPageUrls($siteDomain));
    }

    private function processExtensionHandlers(SiteDomain $siteDomain, ?Closure $checkpoint): int
    {
        $extraTotals = 0;

        foreach (resolve(StaticSiteExtensionRegistry::class)->all() as $handler) {
            $handler($this->site, $siteDomain, function (string $url) use ($siteDomain, $checkpoint, &$extraTotals): void {
                $url = $this->resolveExtensionUrl($url, $siteDomain);
                $this->visitUrl($url);
                $extraTotals++;
                $checkpoint?->__invoke($url);
            });
        }

        return $extraTotals;
    }

    private function resolveExtensionUrl(string $url, SiteDomain $siteDomain): string
    {
        $components = parse_url($url);

        if ($components === false || $url === '' || preg_match('/[\\x00-\\x20\\x7f\\\\\\\\]/', $url) === 1) {
            throw UrlVisitFailedException::forUrl($url, __('capell::message.visit_requires_http'));
        }

        if (! isset($components['scheme']) && ! isset($components['host']) && isset($components['path'])) {
            return ResolveSiteDomainUrlAction::run($siteDomain, $url);
        }

        if (in_array($components['scheme'] ?? null, ['http', 'https'], true)
            && is_string($components['host'] ?? null)
            && $components['host'] !== '') {
            return $url;
        }

        throw UrlVisitFailedException::forUrl($url, __('capell::message.visit_requires_http'));
    }

    /** @return Builder<PageUrl> */
    private function generatablePageUrlsQuery(SiteDomain $siteDomain): Builder
    {
        return PageUrl::query()
            // The types are named, because an uninstalled extension leaves its addresses behind and its type has no class.
            ->whereHasMorph(
                'pageable',
                ResolvePublicPageableMorphTypesAction::run(),
                fn (BuilderContract $query): BuilderContract => $query
                    ->whereHas(
                        'blueprint',
                        fn (BuilderContract $query): BuilderContract => $query->enabled()->accessible(),
                    )
                    // A draft, a page whose date has not come and one whose time is up answer 404. Visiting one
                    // stopped the whole export and listed the owner's own drafts as broken links.
                    ->publishedDate(),
            )
            ->where('site_id', $siteDomain->site_id)
            ->where('language_id', $siteDomain->language_id)
            ->enabled()
            // A redirect URL answers 3xx and owns no HTML, so it cannot be generated. Visiting it
            // stopped internal generation for any site with an automatic rename redirect.
            ->where(fn (BuilderContract $query): BuilderContract => $query->whereNull('type')->orWhere('type', '!=', UrlTypeEnum::Redirect));
    }

    private function visitAllUrls(SiteDomain $siteDomain, ?Closure $checkpoint): void
    {
        $this->generatablePageUrlsQuery($siteDomain)
            ->orderBy('id')
            ->lazy()
            ->each(function (PageUrl $pageUrl) use ($checkpoint, $siteDomain): void {
                $pageUrl->setRelation('siteDomain', $siteDomain);
                $url = $pageUrl->full_url;

                $this->refreshPageCache($pageUrl, $siteDomain);
                $this->visitUrl($url, $pageUrl->pageable_type === (new Page)->getMorphClass() ? $pageUrl->pageable_id : null);
                $checkpoint?->__invoke($url);
            });

        foreach ($this->fallbackPageUrls($siteDomain) as $pageUrl) {
            // Served at this domain under the fallback language path, so key the artefact by this domain.
            $url = ResolveSiteDomainUrlAction::run($siteDomain, $pageUrl->url);
            $pageUrl->setRelation('siteDomain', $siteDomain);

            $this->refreshPageCache($pageUrl, $siteDomain);
            $this->visitUrl($url, $pageUrl->pageable_type === (new Page)->getMorphClass() ? $pageUrl->pageable_id : null);
            $checkpoint?->__invoke($url);
        }
    }

    /**
     * A domain whose language has a fallback also answers the fallback language's URL
     * for a page with no translation of its own (Core ResolvePublicPageByUrlAction), so
     * static output must hold those addresses too. The first language in the chain wins
     * a path, and a path the domain's own language already uses is never shadowed.
     *
     * @return list<PageUrl>
     */
    private function fallbackPageUrls(SiteDomain $siteDomain): array
    {
        if ($siteDomain->language_id === null) {
            return [];
        }

        $fallbackLanguageIds = array_slice(ResolveLanguageFallbackChainAction::run((int) $siteDomain->language_id), 1);

        if ($fallbackLanguageIds === []) {
            return [];
        }

        $claimed = PageUrl::query()
            ->where('site_id', $siteDomain->site_id)
            ->where('language_id', $siteDomain->language_id)
            ->pluck('url')
            ->flip()
            ->all();
        $selected = [];

        foreach ($fallbackLanguageIds as $languageId) {
            $candidates = PageUrl::query()
                ->whereHasMorph(
                    'pageable',
                    ResolvePublicPageableMorphTypesAction::run(),
                    fn (BuilderContract $query): BuilderContract => $query->whereHas(
                        'blueprint',
                        fn (BuilderContract $query): BuilderContract => $query->enabled()->accessible(),
                    )->publishedDate(),
                )
                ->where('site_id', $siteDomain->site_id)
                ->where('language_id', $languageId)
                ->enabled()
                ->where(fn (BuilderContract $query): BuilderContract => $query->whereNull('type')->orWhere('type', '!=', UrlTypeEnum::Redirect))
                ->whereNotExists(fn (QueryBuilder $query): QueryBuilder => $query
                    ->selectRaw('1')
                    ->from((new Translation)->getTable())
                    ->whereColumn('translatable_type', (new PageUrl)->qualifyColumn('pageable_type'))
                    ->whereColumn('translatable_id', (new PageUrl)->qualifyColumn('pageable_id'))
                    ->where('language_id', $siteDomain->language_id))
                ->orderBy('id')
                ->get();

            foreach ($candidates as $pageUrl) {
                if (isset($claimed[$pageUrl->url])) {
                    continue;
                }

                $claimed[$pageUrl->url] = true;
                $selected[] = $pageUrl;
            }
        }

        return $selected;
    }

    /** @param int|null $pageId the page the URL belongs to, so a failed visit is recorded against it */
    private function visitUrl(string $url, ?int $pageId = null): void
    {
        if (config('capell-html-cache.static_generation.internal_requests', false) === true) {
            PageDrawScope::during(fn () => $this->visitUrlInternally($url, $pageId));

            return;
        }

        // The visitor can reject a destination without sending a request.
        $status = resolve(StaticSiteRequestObserver::class)->statusFor($url, function () use ($url, $pageId): void {
            VisitUrlAction::run($url, $pageId);
        });

        if ($status !== 200) {
            throw new RuntimeException($status === null
                ? 'Static generation did not receive a response for a required URL.'
                : sprintf('Static generation request returned HTTP %d.', $status));
        }
    }

    private function refreshPageCache(PageUrl $pageUrl, SiteDomain $siteDomain): void
    {
        if (! $this->refresh) {
            return;
        }

        $pathResolver = resolve(HtmlCachePathResolver::class);
        if (! $pathResolver->hasSafeKey($pageUrl->url)) {
            return;
        }

        DeleteCachedUrlArtefactsAction::run(
            Request::create($pageUrl->full_url),
            $siteDomain,
            storedPaths: [$pageUrl->url],
            includeVariants: true,
        );
    }

    private function visitUrlInternally(string $url, ?int $pageId = null): void
    {
        $components = parse_url($url);

        $host = is_array($components) ? ($components['host'] ?? null) : null;
        $path = is_array($components) ? ($components['path'] ?? '/') : null;
        $query = is_array($components) ? ($components['query'] ?? null) : null;
        $scheme = is_array($components) ? ($components['scheme'] ?? null) : null;

        if (! in_array($scheme, ['http', 'https'], true) || ! is_string($host) || $host === '' || ! is_string($path)) {
            Log::warning('StaticSiteGenerator: rejected invalid internal url', ['url' => $url]);

            throw UrlVisitFailedException::forUrl($url, __('capell::message.visit_requires_http'));
        }

        $uri = $query === null ? $path : $path . '?' . $query;
        $port = $components['port'] ?? ($scheme === 'http' ? 80 : 443);
        $hostHeader = in_array($port, [80, 443], true) ? $host : sprintf('%s:%d', $host, $port);

        $request = Request::create($uri, \Symfony\Component\HttpFoundation\Request::METHOD_GET, server: [
            'HTTP_HOST' => $hostHeader,
            'SERVER_NAME' => $host,
            'SERVER_PORT' => $port,
            'HTTPS' => $scheme === 'https' ? 'on' : 'off',
        ]);
        // Symfony fills in English, and a site that sends visitors to their language would redirect every other page.
        $request->headers->remove('Accept-Language');
        $request->attributes->set(HtmlCacheMiddleware::SYNTHETIC_RENDER_ATTRIBUTE, true);
        // Generation must observe origin policy even when a previous public artefact exists.
        $request->attributes->set(HtmlCacheMiddleware::BYPASS_CACHE_READ_ATTRIBUTE, true);

        $previousRequest = resolve('request');
        app()->instance('request', $request);
        resolve(RetrievedModelStore::class)->startRender();

        try {
            $kernel = resolve(HttpKernel::class);
            $response = $kernel->handle($request);
            $kernel->terminate($request, $response);
            // Standalone generator consumers do not boot the optional cache runtime.
            if (CapellCore::isPackageInstalled('capell-app/html-cache')) {
                $retirementReason = RetireCachedUrlAction::run($request, $response);
                $originDecision = HtmlCacheOriginDecisionData::forRequest($request);
                if ($retirementReason === null
                    && $originDecision instanceof HtmlCacheOriginDecisionData
                    && ! $originDecision->cacheWriteSucceeded) {
                    throw new RuntimeException(sprintf('Static generation request [%s] could not publish cacheable origin HTML.', $url));
                }
            }
        } finally {
            app()->instance('request', $previousRequest);
        }

        if (! $response->isSuccessful()) {
            // Same event the HTTP visitor sends, so the Broken links report fills in both modes; only 4xx/5xx are broken links.
            if ($response->isClientError() || $response->isServerError()) {
                event(new UrlVisitFailed($url, $response->getStatusCode(), $pageId));
            }

            throw new RuntimeException(sprintf(
                'Static generation request [%s] returned HTTP %d.',
                $url,
                $response->getStatusCode(),
            ));
        }
    }
}
