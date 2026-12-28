<?php

declare(strict_types=1);

namespace Capell\HtmlCache\Console\Commands;

use Capell\Core\Actions\LoadSiteDomainFromUrlAction;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\SiteDomain;
use Capell\HtmlCache\Actions\BuildAnonymousHtmlCacheEligibilityReportAction;
use Capell\HtmlCache\Actions\BuildHtmlCacheEligibilityReportAction;
use Capell\HtmlCache\Data\HtmlCacheEligibilityReportData;
use Capell\HtmlCache\Http\Middleware\HtmlCacheMiddleware;
use Capell\HtmlCache\Support\Cache\CacheableResponseCookieStripper;
use Capell\HtmlCache\Support\Extensions\ExtensionCacheSafetyResolver;
use Capell\HtmlCache\Support\MorphToInstalledType;
use Illuminate\Console\Command;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Number;
use Symfony\Component\HttpFoundation\Response;

final class DiagnoseHtmlCacheCommand extends Command
{
    protected $description = 'Diagnose why a public URL is or is not eligible for the Capell HTML cache.';

    protected $signature = 'capell:html-cache:diagnose
        {url? : Absolute URL or path to inspect}
        {--site= : Optional site id used to resolve a PageUrl row for diagnostics}
        {--render : Draw the page as a visit would and inspect the real response; this is the default}
        {--no-render : Check only the address and the settings, without drawing the page}
        {--json : Output the report as JSON}';

    public function handle(): int
    {
        $url = $this->url();
        $request = Request::create($url, \Symfony\Component\HttpFoundation\Request::METHOD_GET);
        $request->setUserResolver(static fn (): null => null);

        $pageUrl = $this->pageUrl($request);

        $drawsPage = $this->drawsPage();

        if ($drawsPage) {
            $rendered = $this->renderResponseAndBuildReport($request, $pageUrl);
            $response = $rendered['response'];
            $report = $rendered['report'];
        } else {
            $response = null;
            $report = BuildAnonymousHtmlCacheEligibilityReportAction::run($request, pageUrl: $pageUrl);
        }

        if ($this->option('json') === true) {
            $this->line(json_encode([
                ...$report->toArray(),
                'page_drawn' => $drawsPage,
                'page_url' => $pageUrl?->only(['id', 'site_id', 'language_id', 'url', 'type', 'status', 'pageable_type', 'pageable_id']),
                'response' => $response instanceof Response ? $this->responseMetadata($response) : null,
            ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

            return Command::SUCCESS;
        }

        $rows = [
            ['URL', $report->url],
            ['Checked', $drawsPage ? 'the page, drawn as an anonymous visit' : 'the address and the settings only; the page was not drawn'],
            // Only the drawn page shows what a package printed on it, so without it a "yes" would be a guess.
            ['Eligible', $report->eligible ? ($drawsPage ? 'yes' : 'not known until the page is drawn') : 'no'],
            ['Reasons', $report->reasonCodes() === [] ? 'none' : implode(', ', $report->reasonCodes())],
            ['Blocking packages', $report->blockingPackages === [] ? 'none' : implode(', ', $report->blockingPackages)],
            ['Cache tags', $report->cacheTags === [] ? 'none' : implode(', ', $report->cacheTags)],
            ['Cache state', $report->cacheState],
            ['Stale', $report->stale ? 'yes' : 'no'],
            ['Last cached at', $report->lastCachedAt ?? 'never'],
            ['Last sampled render (ms)', $report->requestMetrics?->lastRenderMilliseconds !== null ? (string) Number::format($report->requestMetrics->lastRenderMilliseconds, precision: 2, locale: app()->getLocale()) : 'not observed'],
            ['Estimated origin hit rate', $report->requestMetrics?->hitRate !== null ? Number::format($report->requestMetrics->hitRate, precision: 2, locale: app()->getLocale()) . '%' : 'not observed'],
            ['Observations since', $report->requestMetrics === null ? 'not observed' : $report->requestMetrics->observedSince],
        ];

        if ($response instanceof Response) {
            $metadata = $this->responseMetadata($response);
            $rows[] = ['Response status', (string) $metadata['status']];
            $rows[] = ['Cache-Control', $metadata['cache_control']];
            $rows[] = ['Vary', $metadata['vary']];
            $rows[] = ['Set-Cookie count', (string) $metadata['set_cookie_count']];
            $rows[] = ['Surrogate-Key', $metadata['surrogate_key']];
            $rows[] = ['Cache-Tag', $metadata['cache_tag']];
        }

        $this->table(['Field', 'Value'], $rows);

        return Command::SUCCESS;
    }

    /**
     * @return array{response: Response, report: HtmlCacheEligibilityReportData}
     */
    private function renderResponseAndBuildReport(Request $request, ?PageUrl $pageUrl): array
    {
        $request->attributes->set(HtmlCacheMiddleware::SYNTHETIC_RENDER_ATTRIBUTE, true);
        $previousRequest = resolve('request');
        $cacheEnabled = config('capell-html-cache.enabled', true);
        app()->instance('request', $request);
        config()->set('capell-html-cache.enabled', false);

        try {
            $kernel = resolve(HttpKernel::class);
            $response = $kernel->handle($request);
            $kernel->terminate($request, $response);
            $response = $this->withoutCookiesAVisitWouldLose($response);

            // The report must inspect contributions recorded on the synthetic
            // request before the original request is restored below.
            config()->set('capell-html-cache.enabled', $cacheEnabled);

            return [
                'response' => $response,
                'report' => BuildHtmlCacheEligibilityReportAction::run($request, response: $response, pageUrl: $pageUrl),
            ];
        } finally {
            config()->set('capell-html-cache.enabled', $cacheEnabled);
            app()->instance('request', $previousRequest);
        }
    }

    /**
     * Started from an admin page, the command shares that person's request: drawing the page there would sign them in
     * to the visit and disturb their session. So it draws by itself only on a real console.
     */
    private function drawsPage(): bool
    {
        return $this->option('render') === true
            || ($this->option('no-render') !== true && app()->runningInConsole());
    }

    /**
     * The page cache takes Laravel's session and token cookies off a page before it judges it, unless a package keeps
     * the page private. They are taken off here too, or every storable page would be reported as setting a cookie.
     */
    private function withoutCookiesAVisitWouldLose(Response $response): Response
    {
        return in_array($response->getStatusCode(), [Response::HTTP_OK, Response::HTTP_NOT_FOUND], true)
            && resolve(ExtensionCacheSafetyResolver::class)->isPublicCacheSafe()
            ? CacheableResponseCookieStripper::strip($response)
            : $response;
    }

    /** @return array{status: int, cache_control: string, vary: string, set_cookie_count: int, surrogate_key: string, cache_tag: string} */
    private function responseMetadata(Response $response): array
    {
        return [
            'status' => $response->getStatusCode(),
            'cache_control' => (string) $response->headers->get('Cache-Control'),
            'vary' => (string) $response->headers->get('Vary'),
            'set_cookie_count' => count($response->headers->getCookies()),
            'surrogate_key' => (string) ($response->headers->get('Surrogate-Key')
                ?? str_replace(',', ' ', (string) $response->headers->get('Cache-Tag'))),
            'cache_tag' => (string) $response->headers->get('Cache-Tag'),
        ];
    }

    private function url(): string
    {
        $url = $this->argument('url');
        $url = is_string($url) && $url !== '' ? $url : '/';

        if (str_starts_with($url, 'http://') || str_starts_with($url, 'https://')) {
            return $url;
        }

        $baseUrl = rtrim(config()->string('app.url', 'http://localhost'), '/');

        return $baseUrl . '/' . ltrim($url, '/');
    }

    private function pageUrl(Request $request): ?PageUrl
    {
        $site = $this->option('site');
        $resolved = LoadSiteDomainFromUrlAction::run($request->getUri());
        $siteDomain = is_array($resolved) ? $resolved[0] : null;

        if (! $siteDomain instanceof SiteDomain || (is_numeric($site) && (int) $site !== $siteDomain->site_id)) {
            return null;
        }

        // Match public routing: retired redirects and another site's URLs are not this page.
        $pageUrl = PageUrl::query()
            ->where('site_id', $siteDomain->site_id)
            ->where('language_id', $siteDomain->language_id)
            ->where('url', '/' . trim($resolved[1], '/'))
            ->enabled()
            ->first();

        if (! $pageUrl instanceof PageUrl) {
            return null;
        }

        $pageUrl->setRelation('siteDomain', $siteDomain);

        // An uninstalled extension leaves its addresses behind. Its type has no class to load, so the address has no page.
        if (is_string($pageUrl->pageable_type) && ! MorphToInstalledType::isInstalled($pageUrl->pageable_type)) {
            $pageUrl->setRelation('pageable', null);
        }

        return $pageUrl->loadMissing('pageable');
    }
}
