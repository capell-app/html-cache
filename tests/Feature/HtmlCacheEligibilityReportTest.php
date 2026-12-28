<?php

declare(strict_types=1);

use Capell\Core\Models\Language;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\SiteDomain;
use Capell\FormBuilder\Livewire\FormElementComponent;
use Capell\Frontend\Actions\Performance\RecordExtensionRenderContributionAction;
use Capell\Frontend\Contracts\CacheBypassResolver;
use Capell\Frontend\Support\Security\PublicHtmlSafetyInspector;
use Capell\HtmlCache\Actions\BuildHtmlCacheEligibilityReportAction;
use Capell\HtmlCache\Enums\HtmlCacheEligibilityReason;
use Capell\HtmlCache\Http\Middleware\HtmlCacheMiddleware;
use Capell\HtmlCache\Tests\HtmlCacheTestCase;
use Capell\Tests\Fixtures\Models\User;
use Illuminate\Contracts\Routing\ResponseFactory;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\AssertableJsonString;
use Illuminate\Testing\Fluent\AssertableJson;
use Livewire\Livewire;
use Symfony\Component\HttpFoundation\Cookie;

uses(HtmlCacheTestCase::class);

beforeEach(function (): void {
    config()->set('capell-html-cache.enabled', true);
    config()->set('capell-html-cache.write_enabled', true);
    config()->set('session.cookie', 'capell_session');
});

it('reports stable request and package cache eligibility reason codes', function (): void {
    $request = Request::create('https://example.test/contact?signature=signed', Symfony\Component\HttpFoundation\Request::METHOD_POST);
    $request->cookies->set('capell_session', 'session-value');
    $request->headers->set('X-Livewire', 'true');
    $request->headers->set('Authorization', 'Bearer token');
    $request->setUserResolver(fn (): User => User::factory()->create());

    app()->instance('request', $request);

    RecordExtensionRenderContributionAction::run(
        packageName: 'capell-app/form-builder',
        surface: 'frontend',
        contributionType: 'frontend-component',
        contributionClass: FormElementComponent::class,
        elapsedMilliseconds: 10,
        frontendRenderBudgetMs: 20,
        cacheTags: ['form-builder'],
        cacheable: false,
        sensitiveOutput: true,
        variesBy: [],
    );

    $report = BuildHtmlCacheEligibilityReportAction::run($request);

    expect($report->eligible)->toBeFalse()
        ->and($report->hasReason(HtmlCacheEligibilityReason::NonGetRequest))->toBeTrue()
        ->and($report->hasReason(HtmlCacheEligibilityReason::SignedPreviewRequest))->toBeTrue()
        ->and($report->hasReason(HtmlCacheEligibilityReason::AuthenticatedOrSessionRequest))->toBeTrue()
        ->and($report->hasReason(HtmlCacheEligibilityReason::LivewireRequest))->toBeTrue()
        ->and($report->hasReason(HtmlCacheEligibilityReason::AuthorizationHeaderPresent))->toBeTrue()
        ->and($report->hasReason(HtmlCacheEligibilityReason::PackageCacheBlocking))->toBeTrue()
        ->and($report->hasReason(HtmlCacheEligibilityReason::PackageSensitiveOutput))->toBeTrue()
        ->and($report->blockingPackages)->toBe(['capell-app/form-builder'])
        ->and($report->cacheTags)->toBe(['form-builder']);
});

it('stores eligibility reports on middleware requests without exposing detailed public headers', function (): void {
    $request = Request::create('https://example.test/about?preview=1', Symfony\Component\HttpFoundation\Request::METHOD_GET);
    app()->instance('request', $request);

    $response = resolve(HtmlCacheMiddleware::class)->handle(
        $request,
        fn (): ResponseFactory|Response => response('<main>Preview bypass</main>', 200, ['Content-Type' => 'text/html']),
    );

    $report = $request->attributes->get(HtmlCacheMiddleware::ELIGIBILITY_REPORT_ATTRIBUTE);

    expect($report)->not->toBeNull()
        ->and($report->reasonCodes())->toContain('query_string_present')
        ->and($response->headers->get('X-Frontend-Cache'))->toBeNull()
        ->and($response->headers->has('X-Capell-Cache-Reasons'))->toBeFalse();
});

it('reports invalid stale refresh claims', function (): void {
    $request = Request::create('https://example.test/about', Symfony\Component\HttpFoundation\Request::METHOD_GET);
    $request->attributes->set(HtmlCacheMiddleware::STALE_CACHE_ID_ATTRIBUTE, 123);
    $request->attributes->set(HtmlCacheMiddleware::STALE_CACHE_CLAIM_TOKEN_ATTRIBUTE, 'missing-token');

    $report = BuildHtmlCacheEligibilityReportAction::run($request);

    expect($report->hasReason(HtmlCacheEligibilityReason::StaleClaimInvalid))->toBeTrue();
});

it('rejects response directives and state that are unsafe for a shared cache', function (Response $response, HtmlCacheEligibilityReason $reason): void {
    $request = Request::create('https://example.test/about', Symfony\Component\HttpFoundation\Request::METHOD_GET);
    app()->instance('request', $request);

    $report = BuildHtmlCacheEligibilityReportAction::run($request, $response);

    expect($report->eligible)->toBeFalse()
        ->and($report->hasReason($reason))->toBeTrue();
})->with([
    'private' => [fn (): Response => response('private', 200, ['Content-Type' => 'text/html', 'Cache-Control' => 'private, max-age=0']), HtmlCacheEligibilityReason::ResponsePrivate],
    'no cache' => [fn (): Response => response('fresh', 200, ['Content-Type' => 'text/html', 'Cache-Control' => 'no-cache, max-age=30']), HtmlCacheEligibilityReason::ResponseNoCache],
    'unsupported vary' => [fn (): Response => response('varied', 200, ['Content-Type' => 'text/html', 'Vary' => 'Accept-Language']), HtmlCacheEligibilityReason::UnsupportedVaryHeader],
    'remaining cookie' => [function (): Response {
        $response = response('cookie', 200, ['Content-Type' => 'text/html']);
        $response->headers->setCookie(new Cookie('personalisation', 'one'));

        return $response;
    }, HtmlCacheEligibilityReason::ResponseSetsCookie],
]);

it('reports a baked CSRF token as ineligible for the shared cache', function (): void {
    $request = Request::create('https://example.test/contact', Symfony\Component\HttpFoundation\Request::METHOD_GET);
    app()->instance('request', $request);

    $response = response(
        '<form method="post" action="/contact"><input type="hidden" name="_token" value="abc123"></form>',
        200,
        ['Content-Type' => 'text/html'],
    );

    $report = BuildHtmlCacheEligibilityReportAction::run($request, $response);

    expect($report->eligible)->toBeFalse()
        ->and($report->hasReason(HtmlCacheEligibilityReason::BakedSessionToken))->toBeTrue();
});

it('reports populated csrf meta and Livewire markers as ineligible for the shared cache', function (string $html): void {
    $request = Request::create('https://example.test/contact', Symfony\Component\HttpFoundation\Request::METHOD_GET);
    app()->instance('request', $request);

    $report = BuildHtmlCacheEligibilityReportAction::run($request, response($html, 200, ['Content-Type' => 'text/html']));

    expect($report->eligible)->toBeFalse()
        ->and($report->hasReason(HtmlCacheEligibilityReason::BakedSessionToken))->toBeTrue();
})->with([
    'csrf meta tag' => '<meta name="csrf-token" content="abc123">',
    'Livewire data attribute' => '<script data-csrf="abc123"></script>',
]);

it('stays eligible for a deferred-fragment placeholder that carries no baked token', function (): void {
    $request = Request::create('https://example.test/contact', Symfony\Component\HttpFoundation\Request::METHOD_GET);
    app()->instance('request', $request);

    $response = response(
        '<div id="layout-widget-abc" data-deferred-fragment data-deferred-fragment-url="/_fragments/opaque-reference" class="deferred-fragment"></div>',
        200,
        ['Content-Type' => 'text/html'],
    );

    $report = BuildHtmlCacheEligibilityReportAction::run($request, $response);

    expect($report->hasReason(HtmlCacheEligibilityReason::BakedSessionToken))->toBeFalse();
});

it('stays eligible for the empty-value CSRF placeholder pattern used across capell-app marketing pages', function (): void {
    // capell-app's own established fix for this exact bug class renders an
    // EMPTY placeholder token, hydrated client-side from a dedicated,
    // never-cached endpoint (newsletter-form.blade.php, shell.blade.php's
    // <meta name="csrf-token" content="">). It ships on nearly every public
    // marketing page, including the global footer. An earlier version of
    // this check flagged it too — this pins the fix, since a regression
    // here would take the entire marketing site's HTML cache to zero hit
    // rate, not just fail to cache one page.
    $request = Request::create('https://example.test/', Symfony\Component\HttpFoundation\Request::METHOD_GET);
    app()->instance('request', $request);

    $response = response(
        '<input type="hidden" name="_token" value="" data-csrf-token-field /><input type="hidden" name="return_path" value="/checkout"><meta name="csrf-token" content=""><script data-csrf=""></script>',
        200,
        ['Content-Type' => 'text/html'],
    );

    $report = BuildHtmlCacheEligibilityReportAction::run($request, $response);

    expect($report->hasReason(HtmlCacheEligibilityReason::BakedSessionToken))->toBeFalse();
});

it('fails closed when the installed frontend inspector cannot detect baked session tokens', function (): void {
    app()->instance(PublicHtmlSafetyInspector::class, new class
    {
        public function containsAuthoringSurface(string $html): bool
        {
            return false;
        }
    });

    try {
        $request = Request::create('https://example.test/contact', Symfony\Component\HttpFoundation\Request::METHOD_GET);
        app()->instance('request', $request);

        $report = BuildHtmlCacheEligibilityReportAction::run($request, response('<main>Safe-looking content</main>', 200, ['Content-Type' => 'text/html']));

        expect($report->eligible)->toBeFalse()
            ->and($report->hasReason(HtmlCacheEligibilityReason::BakedSessionTokenInspectorUnavailable))->toBeTrue();
    } finally {
        app()->forgetInstance(PublicHtmlSafetyInspector::class);
    }
});

it('never writes authenticated responses even when authenticated cache reads are enabled', function (): void {
    config()->set('capell-html-cache.cache_skip_authenticated', false);

    $request = Request::create('https://example.test/account', Symfony\Component\HttpFoundation\Request::METHOD_GET);
    $request->cookies->set('capell_session', 'session-value');
    $request->setUserResolver(fn (): User => User::factory()->create());

    app()->instance('request', $request);

    $report = BuildHtmlCacheEligibilityReportAction::run(
        $request,
        response('personalised', 200, ['Content-Type' => 'text/html']),
    );

    expect($report->hasReason(HtmlCacheEligibilityReason::AuthenticatedOrSessionRequest))->toBeTrue();
});

it('renders the diagnose command as json', function (): void {
    $this->artisan('capell:html-cache:diagnose', [
        'url' => 'https://example.test/about',
        '--no-render' => true,
        '--json' => true,
    ])
        ->expectsOutputToContain('"url": "https:\\/\\/example.test\\/about"')
        ->assertExitCode(0);
});

it('can diagnose the rendered response contract', function (): void {
    Route::get('/diagnostic-response', fn (): Response => response(
        'private response',
        200,
        ['Content-Type' => 'text/html', 'Cache-Control' => 'private, max-age=30', 'Vary' => 'Accept-Language'],
    ));

    $this->artisan('capell:html-cache:diagnose', [
        'url' => '/diagnostic-response',
        '--render' => true,
        '--json' => true,
    ])
        ->expectsOutputToContain('"response": {')
        ->assertSuccessful();
});

it('reports synthetic render blockers and restores the original request', function (): void {
    $originalRequest = Request::create('https://example.test/original-request');
    app()->instance('request', $originalRequest);

    Route::get('/diagnostic-contribution', function (): Response {
        RecordExtensionRenderContributionAction::run(
            packageName: 'vendor/synthetic-only',
            surface: 'frontend',
            contributionType: 'frontend-component',
            contributionClass: 'Vendor\\SyntheticOnly\\Widget',
            elapsedMilliseconds: 1,
            frontendRenderBudgetMs: 10,
            cacheTags: ['synthetic-only'],
            cacheable: false,
            sensitiveOutput: false,
            variesBy: [],
        );

        return response('<main>Synthetic contribution</main>', 200, ['Content-Type' => 'text/html']);
    });

    $exitCode = Artisan::call('capell:html-cache:diagnose', [
        'url' => '/diagnostic-contribution',
        '--render' => true,
        '--json' => true,
    ]);

    $report = AssertableJson::fromAssertableJsonString(new AssertableJsonString(Artisan::output()));

    $report->where('reasons', ['package_cache_blocking'])
        ->where('blockingPackages', ['vendor/synthetic-only'])
        ->where('cacheTags', ['synthetic-only'])
        ->where('eligible', false)
        ->etc();

    expect($exitCode)->toBe(0)
        ->and(resolve('request'))->toBe($originalRequest);
});

it('ignores empty Vary list elements without accepting unsupported variance', function (array $vary, bool $eligible): void {
    config()->set('capell-html-cache.cache_vary_headers', ['Accept-Encoding']);
    $request = Request::create('https://example.test/pricing');
    $response = response('<main>Pricing</main>', 200, [
        'Content-Type' => 'text/html; charset=utf-8',
        'Cache-Control' => 'max-age=300, public, s-maxage=1800, stale-while-revalidate=86400',
    ]);
    $response->headers->set('Vary', $vary);

    $report = BuildHtmlCacheEligibilityReportAction::run($request, $response);

    expect($report->eligible)->toBe($eligible)
        ->and($report->hasReason(HtmlCacheEligibilityReason::UnsupportedVaryHeader))->toBe(! $eligible);
})->with([
    'absent' => [[], true],
    'empty' => [[''], true],
    'whitespace' => [['  '], true],
    'empty list elements' => [[', Accept-Encoding, ', ''], true],
    'unsupported after empty' => [['', 'Accept-Language'], false],
    'wildcard after empty' => [[', *'], false],
]);

it('reports the actual hidden rejection instead of inventing a no-store directive', function (string $condition, string $reason): void {
    config()->set('capell-html-cache.cache_vary_headers', ['Accept-Encoding']);
    $request = Request::create('https://example.test/pricing');
    $response = response('<main>Pricing</main>', 200, [
        'Content-Type' => 'text/html; charset=utf-8',
        'Cache-Control' => 'max-age=300, public, s-maxage=1800, stale-while-revalidate=86400',
    ]);

    if ($condition === 'resolver') {
        app()->instance(CacheBypassResolver::class, new class implements CacheBypassResolver
        {
            public function shouldBypass(): bool
            {
                return true;
            }
        });
    } elseif ($condition === 'session') {
        $request->setLaravelSession(resolve(Session::class));
        $request->session()->put('status', 'visitor-specific status');
    } else {
        $request->merge(['without_html_cache' => true]);
    }

    $report = BuildHtmlCacheEligibilityReportAction::run($request, $response);

    expect($report->reasonCodes())->toContain($reason)
        ->not->toContain('response_no_store')
        ->and($response->headers->has('Vary'))->toBeFalse()
        ->and($response->headers->hasCacheControlDirective('public'))->toBeTrue();
})->with([
    'resolver' => ['resolver', 'cache_bypass_resolver'],
    'session state' => ['session', 'session_user_state'],
    'explicit bypass' => ['request', 'explicit_cache_bypass'],
]);

it('diagnoses the enabled URL for the requested site and language rather than an older redirect', function (string $path, string $unrelated): void {
    $domain = SiteDomain::factory()->create([
        'scheme' => 'https',
        'domain' => 'example.test',
        'path' => null,
    ]);
    $otherDomain = SiteDomain::factory()->create([
        'scheme' => 'https',
        'domain' => 'other.test',
        'path' => null,
    ]);
    $otherLanguage = Language::factory()->create();

    $activePageUrl = Model::withoutEvents(function () use ($domain, $otherDomain, $otherLanguage, $path, $unrelated): PageUrl {
        PageUrl::factory()->manualRedirect()->create([
            'site_id' => $unrelated === 'site' ? $otherDomain->site_id : $domain->site_id,
            'language_id' => $unrelated === 'language' ? $otherLanguage->getKey() : $domain->language_id,
            'url' => $path,
            'status' => $unrelated !== 'disabled',
        ]);

        return PageUrl::factory()->create([
            'site_id' => $domain->site_id,
            'language_id' => $domain->language_id,
            'url' => $path,
            'status' => true,
        ]);
    });
    Route::get($path, fn (): Response => response('<main>Canonical public page</main>', 200, ['Content-Type' => 'text/html']));

    // Factory-created editor schemas mount components outside the public request.
    // Close that setup cycle before Livewire's middleware handles the synthetic origin.
    Livewire::flushState();

    Artisan::call('capell:html-cache:diagnose', [
        'url' => 'https://example.test' . $path,
        '--render' => true,
        '--json' => true,
    ]);
    $report = AssertableJson::fromAssertableJsonString(new AssertableJsonString(Artisan::output()));

    $report->where('page_url.id', $activePageUrl->getKey())
        ->where('reasons', [])
        ->where('eligible', true)
        ->where('response.status', 200)
        ->etc();
})->with(['/pricing', '/roadmap', '/demo', '/start'])->with(['site', 'language', 'disabled']);

it('keeps real redirect metadata and resolves domain mount paths in diagnostics', function (): void {
    $domain = SiteDomain::factory()->create([
        'scheme' => 'https',
        'domain' => 'mounted.test',
        'path' => '/marketing',
    ]);
    $redirect = Model::withoutEvents(fn (): PageUrl => PageUrl::factory()->manualRedirect()->create([
        'site_id' => $domain->site_id,
        'language_id' => $domain->language_id,
        'url' => '/pricing',
        'status' => true,
    ]));

    Artisan::call('capell:html-cache:diagnose', [
        'url' => 'https://mounted.test/marketing/pricing',
        '--site' => $domain->site_id,
        '--no-render' => true,
        '--json' => true,
    ]);
    $report = AssertableJson::fromAssertableJsonString(new AssertableJsonString(Artisan::output()));

    $report->where('page_url.id', $redirect->getKey())
        ->where('reasons', ['redirect_url', 'unpublished_page'])
        ->where('eligible', false)
        ->etc();
});

it('does not attach unrelated CMS records when the requested host cannot resolve', function (): void {
    PageUrl::factory()->manualRedirect()->create(['url' => '/pricing']);

    Artisan::call('capell:html-cache:diagnose', [
        'url' => 'https://unmapped.test/pricing',
        '--no-render' => true,
        '--json' => true,
    ]);
    $report = AssertableJson::fromAssertableJsonString(new AssertableJsonString(Artisan::output()));

    $report->where('page_url', null)
        ->where('reasons', [])
        ->etc();
});

it('does not call a page eligible when it has not drawn it', function (): void {
    Artisan::call('capell:html-cache:diagnose', ['url' => 'https://example.test/about', '--no-render' => true]);

    expect(Artisan::output())->toMatch('/Eligible\s+\|\s+not known until the page is drawn/')
        ->not->toMatch('/Eligible\s+\|\s+yes/');
});

// Bug caught: without --render the command never drew the page, so it answered "eligible, blocked by nobody" for pages
// a package keeps out of the cache on every visit.
it('names the package that keeps a page from being stored without being asked to draw it', function (): void {
    Route::middleware('web')->get('/diagnostic-blocked', function (): Response {
        RecordExtensionRenderContributionAction::run(
            packageName: 'vendor/private-banner',
            surface: 'frontend',
            contributionType: 'render-hook',
            contributionClass: null,
            elapsedMilliseconds: 1,
            frontendRenderBudgetMs: 10,
            cacheTags: [],
            cacheable: false,
            sensitiveOutput: true,
            variesBy: [],
        );

        return response('<main>Banner</main>', 200, ['Content-Type' => 'text/html']);
    });

    expect(Artisan::call('capell:html-cache:diagnose', ['url' => '/diagnostic-blocked']))->toBe(0);

    expect(Artisan::output())->toContain('package_cache_blocking', 'package_sensitive_output', 'vendor/private-banner');
});

// Bug caught: the drawn page still carried Laravel's session cookies, which a visit loses before the page is judged, so
// a page that is stored on every visit was reported as private and setting a cookie.
it('reports an ordinary public page as eligible although the web middleware starts a session', function (): void {
    Route::middleware('web')->get('/diagnostic-plain', fn (): Response => response('<main>Plain</main>', 200, ['Content-Type' => 'text/html']));

    Artisan::call('capell:html-cache:diagnose', ['url' => '/diagnostic-plain', '--json' => true]);

    AssertableJson::fromAssertableJsonString(new AssertableJsonString(Artisan::output()))
        ->where('reasons', [])
        ->where('eligible', true)
        ->where('response.set_cookie_count', 0)
        ->etc();
});

it('still reports a cookie the page sets itself', function (): void {
    Route::middleware('web')->get('/diagnostic-cookie', fn (): Response => response('<main>Basket</main>', 200, ['Content-Type' => 'text/html'])
        ->withCookie(Cookie::create('basket', 'one')));

    Artisan::call('capell:html-cache:diagnose', ['url' => '/diagnostic-cookie', '--json' => true]);

    AssertableJson::fromAssertableJsonString(new AssertableJsonString(Artisan::output()))
        ->where('reasons', fn (Collection $reasons): bool => $reasons->contains('response_sets_cookie'))
        ->where('eligible', false)
        ->etc();
});

it('does not draw the page inside a request of the person who asks from the admin', function (): void {
    $drawn = 0;
    Route::middleware('web')->get('/diagnostic-admin', function () use (&$drawn): Response {
        $drawn++;

        return response('<main>Plain</main>', 200, ['Content-Type' => 'text/html']);
    });
    $console = new ReflectionProperty(app(), 'isRunningInConsole');

    try {
        $console->setValue(app(), false);
        Artisan::call('capell:html-cache:diagnose', ['url' => '/diagnostic-admin']);
    } finally {
        $console->setValue(app(), true);
    }

    expect($drawn)->toBe(0)
        ->and(Artisan::output())->toContain('the page was not drawn');
});
