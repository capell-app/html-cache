<?php

declare(strict_types=1);

use Capell\Core\Contracts\Rendering\RenderHookExtensionInterface;
use Capell\Core\Data\Rendering\RenderHookContext;
use Capell\Core\Models\Page;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Support\Database\RuntimeSchemaState;
use Capell\Frontend\Actions\AssertPublicHtmlContainsNoAuthoringSurfaceAction;
use Capell\Frontend\Contracts\CacheBypassResolver;
use Capell\Frontend\Data\RenderHookContributionData;
use Capell\Frontend\Data\RenderHookFragmentCacheData;
use Capell\Frontend\Enums\RenderHookLocation;
use Capell\Frontend\Support\Cache\PrivateFrontendResponse;
use Capell\Frontend\Support\Render\RenderHookFragmentRegistry;
use Capell\Frontend\Support\Render\RenderHookRegistry;
use Capell\Frontend\Support\Routing\FrontendRouteMiddlewareRegistry;
use Capell\Frontend\Support\Security\PublicHtmlSafetyInspector;
use Capell\Frontend\Support\Security\PublicLivewireScripts;
use Capell\HtmlCache\Actions\ClearCachedUrlAction;
use Capell\HtmlCache\Actions\RecordHtmlCacheHitAction;
use Capell\HtmlCache\Http\Middleware\HtmlCacheMiddleware;
use Capell\HtmlCache\Jobs\FlushHtmlCacheHitBatchJob;
use Capell\HtmlCache\Jobs\RefreshOriginStaleCachedUrlJob;
use Capell\HtmlCache\Models\CachedModelUrl;
use Capell\HtmlCache\Models\StaleCachedUrl;
use Capell\HtmlCache\Support\AccessGate\ActiveAccessGateAreaResolver;
use Capell\HtmlCache\Support\Cache\HtmlCachePathResolver;
use Capell\HtmlCache\Support\Cache\PageCache;
use Capell\HtmlCache\Support\Telemetry\HtmlCacheHitBuffer;
use Capell\HtmlCache\Tests\HtmlCacheTestCase;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\UsesIsolatedMigrationDatabase;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Cookie;

require_once __DIR__ . '/../Support/CachedModelUrlsTestSupport.php';

uses(HtmlCacheTestCase::class, UsesIsolatedMigrationDatabase::class);

/**
 * @return object{calls: int}
 */
function htmlCacheMiddlewareFakeSafetyInspector(bool $containsAuthoringSurface): object
{
    return new class($containsAuthoringSurface)
    {
        public int $calls = 0;

        public function __construct(private readonly bool $containsAuthoringSurface) {}

        public function containsAuthoringSurface(string $content): bool
        {
            $this->calls++;

            return $this->containsAuthoringSurface;
        }

        public function containsBakedCsrfToken(string $content): bool
        {
            return false;
        }
    };
}

function htmlCacheAccessGateQueryCount(): int
{
    return collect(DB::getQueryLog())
        ->filter(static fn (array $query): bool => str_contains((string) ($query['query'] ?? ''), 'access_gate_areas'))
        ->count();
}

function htmlCacheCreateAccessGateAreasTable(): void
{
    Schema::create('access_gate_areas', function (Blueprint $table): void {
        $table->id();
        $table->string('key')->index();
        $table->string('status')->index();
        $table->timestamps();
    });
}

beforeEach(function (): void {
    config()->set('capell-html-cache.enabled', true);
    config()->set('capell-html-cache.write_enabled', true);
    config()->set('capell-html-cache.cache_ttl', '3600');
    config()->set('capell-html-cache.filesystem_ttl_seconds', 3600);
    Cache::clear();
});

it('does not populate the page cache from a cold HEAD and keeps the subsequent GET body complete', function (): void {
    Storage::fake('page_cache');
    SiteDomain::factory()->create([
        'scheme' => 'https',
        'domain' => 'example.test',
        'path' => null,
    ]);

    $url = 'https://example.test/head-cold';
    $headRequest = Request::create($url, Symfony\Component\HttpFoundation\Request::METHOD_HEAD);
    app()->instance('request', $headRequest);

    $headResponse = resolve(HtmlCacheMiddleware::class)->handle(
        $headRequest,
        fn (): Response => response('<main>head origin</main>', 200, ['Content-Type' => 'text/html']),
    );

    expect($headResponse->getContent())->toBe('')
        ->and(htmlCachePageEntries())->toBe([]);

    $getRequest = Request::create($url, Symfony\Component\HttpFoundation\Request::METHOD_GET);
    app()->instance('request', $getRequest);

    $getResponse = resolve(HtmlCacheMiddleware::class)->handle(
        $getRequest,
        fn (): Response => response('<main>complete GET body</main>', 200, ['Content-Type' => 'text/html']),
    );

    expect($getResponse->getContent())->toBe('<main>complete GET body</main>')
        ->and(Storage::disk('page_cache')->get('https.example.test/head-cold.html'))->toBe('<main>complete GET body</main>')
        ->and($headResponse->headers->get('Cache-Control'))->toBe($getResponse->headers->get('Cache-Control'))
        ->and($headResponse->headers->get('Vary'))->toBe($getResponse->headers->get('Vary'));
});

it('serves warm public cache headers for HEAD without mutating the entry or recording a hit', function (): void {
    Storage::fake('page_cache');
    Queue::fake();
    Bus::fake();
    SiteDomain::factory()->create([
        'scheme' => 'https',
        'domain' => 'example.test',
        'path' => null,
    ]);

    $url = 'https://example.test/head-warm';
    $getRequest = Request::create($url, Symfony\Component\HttpFoundation\Request::METHOD_GET);
    app()->instance('request', $getRequest);
    $getResponse = resolve(HtmlCacheMiddleware::class)->handle(
        $getRequest,
        fn (): Response => response('<main>warm body</main>', 200, ['Content-Type' => 'text/html']),
    );
    $cachedFilesBeforeHead = collect(Storage::disk('page_cache')->allFiles())
        ->mapWithKeys(static fn (string $file): array => [$file => Storage::disk('page_cache')->get($file)])
        ->all();

    $headRequest = Request::create($url, Symfony\Component\HttpFoundation\Request::METHOD_HEAD);
    app()->instance('request', $headRequest);
    $headResponse = resolve(HtmlCacheMiddleware::class)->handle(
        $headRequest,
        fn (): Response => throw new RuntimeException('warm HEAD reached the origin'),
    );

    $cachedFilesAfterHead = collect(Storage::disk('page_cache')->allFiles())
        ->mapWithKeys(static fn (string $file): array => [$file => Storage::disk('page_cache')->get($file)])
        ->all();
    $hitBatch = resolve(HtmlCacheHitBuffer::class)->snapshot(CachedModelUrl::hashUrl($url));

    expect($headResponse->getContent())->toBe('')
        ->and($headResponse->headers->get('X-Frontend-Cache'))->toBe('HIT')
        ->and($headResponse->headers->get('Cache-Control'))->toBe($getResponse->headers->get('Cache-Control'))
        ->and($headResponse->headers->get('Vary'))->toBe($getResponse->headers->get('Vary'))
        ->and($headResponse->headers->get('Surrogate-Key'))->toBe($getResponse->headers->get('Surrogate-Key'))
        ->and($headResponse->headers->get('Cache-Tag'))->toBe($getResponse->headers->get('Cache-Tag'))
        ->and($headResponse->headers->getCookies())->toBe([])
        ->and($cachedFilesAfterHead)->toBe($cachedFilesBeforeHead)
        ->and($hitBatch->hasHits())->toBeFalse()
        ->and($hitBatch->bytesServed)->toBe(0);

    Queue::assertNotPushed(FlushHtmlCacheHitBatchJob::class);
    Bus::assertNotDispatched(RefreshOriginStaleCachedUrlJob::class);
});

it('does not mutate a warm fragment cache entry when serving HEAD', function (): void {
    Storage::fake('page_cache');
    SiteDomain::factory()->create([
        'scheme' => 'https',
        'domain' => 'example.test',
        'path' => null,
    ]);

    $url = 'https://example.test/head-fragment';
    $fragmentShell = '<main>fragment shell</main>';
    $fragmentPath = 'https.example.test/head-fragment.html';
    $fragmentMetadataPath = $fragmentPath . PageCache::FRAGMENT_METADATA_EXTENSION;
    Storage::disk('page_cache')->put($fragmentPath, $fragmentShell);
    Storage::disk('page_cache')->put(
        $fragmentMetadataPath,
        json_encode(new RenderHookFragmentCacheData($fragmentShell, [])->metadata(), JSON_THROW_ON_ERROR),
    );
    $cachedFilesBeforeHead = collect(Storage::disk('page_cache')->allFiles())
        ->mapWithKeys(static fn (string $file): array => [$file => Storage::disk('page_cache')->get($file)])
        ->all();

    $headRequest = Request::create($url, Symfony\Component\HttpFoundation\Request::METHOD_HEAD);
    app()->instance('request', $headRequest);
    $headResponse = resolve(HtmlCacheMiddleware::class)->handle(
        $headRequest,
        fn (): Response => throw new RuntimeException('fragment HEAD reached the origin'),
    );

    $cachedFilesAfterHead = collect(Storage::disk('page_cache')->allFiles())
        ->mapWithKeys(static fn (string $file): array => [$file => Storage::disk('page_cache')->get($file)])
        ->all();

    expect($headResponse->getContent())->toBe('')
        ->and((string) $headResponse->headers->get('Cache-Control'))->toContain('private')
        ->and((string) $headResponse->headers->get('Cache-Control'))->toContain('no-store')
        ->and($cachedFilesAfterHead)->toBe($cachedFilesBeforeHead);
});

it('preserves expired page and error cache artefacts for HEAD on bypass and miss paths', function (string $branch, int $status, string $cacheSuffix): void {
    Storage::fake('page_cache');
    config()->set('capell-html-cache.filesystem_ttl_seconds', 60);
    SiteDomain::factory()->create([
        'scheme' => 'https',
        'domain' => 'example.test',
        'path' => null,
    ]);

    $path = '/expired-head-' . $branch . '-' . $cacheSuffix;
    $url = 'https://example.test' . $path;
    $cachePath = 'https.example.test' . $path . ($status === 404 ? '.404.html' : '.html');
    $metadataPath = $cachePath . PageCache::FRAGMENT_METADATA_EXTENSION;
    $cachedContent = 'expired ' . $cacheSuffix . ' content';
    $cachedMetadata = '{"fragment":"original"}';

    Storage::disk('page_cache')->put($cachePath, $cachedContent);
    Storage::disk('page_cache')->put($metadataPath, $cachedMetadata);
    touch(Storage::disk('page_cache')->path($cachePath), now()->subSeconds(61)->getTimestamp());

    $request = Request::create($url, Symfony\Component\HttpFoundation\Request::METHOD_HEAD);
    if ($branch === 'bypass') {
        $request->headers->set('X-Livewire', 'true');
    }

    app()->instance('request', $request);

    resolve(HtmlCacheMiddleware::class)->handle(
        $request,
        static fn (): Response => response(
            'fresh ' . $cacheSuffix . ' content',
            $status,
            ['Content-Type' => 'text/html'],
        ),
    );

    expect(Storage::disk('page_cache')->exists($cachePath))->toBeTrue()
        ->and(Storage::disk('page_cache')->get($cachePath))->toBe($cachedContent)
        ->and(Storage::disk('page_cache')->exists($metadataPath))->toBeTrue()
        ->and(Storage::disk('page_cache')->get($metadataPath))->toBe($cachedMetadata);
})->with([
    'page on bypass' => ['bypass', 200, 'page'],
    'page on miss' => ['miss', 200, 'page'],
    'error page on bypass' => ['bypass', 404, 'error'],
    'error page on miss' => ['miss', 404, 'error'],
]);

it('keeps GET expiry cleanup for page and error cache artefacts', function (int $status, string $cacheSuffix): void {
    Storage::fake('page_cache');
    config()->set('capell-html-cache.filesystem_ttl_seconds', 60);
    SiteDomain::factory()->create([
        'scheme' => 'https',
        'domain' => 'example.test',
        'path' => null,
    ]);

    $path = '/expired-get-' . $cacheSuffix;
    $request = Request::create('https://example.test' . $path, Symfony\Component\HttpFoundation\Request::METHOD_GET);
    app()->instance('request', $request);
    $cachePath = 'https.example.test' . $path . ($status === 404 ? '.404.html' : '.html');
    $metadataPath = $cachePath . PageCache::FRAGMENT_METADATA_EXTENSION;

    Storage::disk('page_cache')->put($cachePath, 'expired ' . $cacheSuffix . ' content');
    Storage::disk('page_cache')->put($metadataPath, '{"fragment":"original"}');
    touch(Storage::disk('page_cache')->path($cachePath), now()->subSeconds(61)->getTimestamp());

    $cached = $status === 404
        ? resolve(PageCache::class)->getCacheErrorPage($request)
        : resolve(PageCache::class)->getCachePage($request);

    expect($cached)->toBeFalse()
        ->and(Storage::disk('page_cache')->exists($cachePath))->toBeFalse()
        ->and(Storage::disk('page_cache')->exists($metadataPath))->toBeFalse();
})->with([
    'page' => [200, 'page'],
    'error page' => [404, 'error'],
]);

it('keeps HEAD private and uncached for every existing private GET state', function (): void {
    $privateCases = [
        'signed-in user' => static function (Request $request): void {
            $user = User::factory()->create();
            $request->setUserResolver(static fn (): User => $user);
        },
        'response cookie' => static function (Request $request): void {},
        'flashed session' => static function (Request $request): void {
            $request->setLaravelSession(resolve(Session::class));
            session()->flash('status', 'private');
        },
        'excluded route' => static function (Request $request): void {
            config()->set('capell-html-cache.bypass.paths', ['/private/*']);
        },
        'without_html_cache' => static function (Request $request): void {},
    ];

    foreach ($privateCases as $case => $configureRequest) {
        config()->set('capell-html-cache.bypass.paths', []);
        $path = match ($case) {
            'excluded route' => '/private/' . str_replace(' ', '-', $case),
            'without_html_cache' => '/private/' . str_replace(' ', '-', $case) . '?without_html_cache=1',
            default => '/private/' . str_replace(' ', '-', $case),
        };

        foreach ([
            'GET' => Symfony\Component\HttpFoundation\Request::METHOD_GET,
            'HEAD' => Symfony\Component\HttpFoundation\Request::METHOD_HEAD,
        ] as $method) {
            $request = Request::create('https://example.test' . $path, $method);
            app()->instance('request', $request);
            $configureRequest($request);

            $response = resolve(HtmlCacheMiddleware::class)->handle(
                $request,
                function () use ($case): Response {
                    $response = response('<main>' . $case . '</main>', 200, ['Content-Type' => 'text/html']);

                    if ($case === 'response cookie') {
                        $response->headers->setCookie(new Cookie('personalisation', 'one'));
                    }

                    return $response;
                },
            );

            expect($response->headers->get('Cache-Control'))
                ->toContain('private')
                ->toContain('no-store')
                ->and($response->getContent())
                ->toBe($method === 'HEAD' ? '' : '<main>' . $case . '</main>');
        }
    }
});

it('creates host cache directories group-writable for CLI cache maintenance', function (): void {
    Storage::fake('page_cache');

    $request = Request::create('https://permissions.example.test/');
    app()->instance('request', $request);

    resolve(PageCache::class);

    $cachePath = Storage::disk('page_cache')->path('https.permissions.example.test');

    expect(File::isDirectory($cachePath))->toBeTrue()
        ->and(fileperms($cachePath) & 0770)->toBe(0770);
});

it('expires stale filesystem cache entries before serving them', function (): void {
    Storage::fake('page_cache');
    config()->set('capell-html-cache.filesystem_ttl_seconds', 60);

    SiteDomain::factory()->create([
        'scheme' => 'https',
        'domain' => 'example.test',
        'path' => null,
    ]);
    $request = Request::create('https://example.test/expired', Symfony\Component\HttpFoundation\Request::METHOD_GET);
    app()->instance('request', $request);

    $pageCache = resolve(PageCache::class);
    $pageCache->cache($this->beginCacheRender($request), response('expired html', 200, ['Content-Type' => 'text/html']));

    $cachePath = Storage::disk('page_cache')->path('https.example.test/expired.html');
    touch($cachePath, now()->subSeconds(61)->getTimestamp());

    expect($pageCache->getCachePage($request))->toBeFalse()
        ->and(File::exists($cachePath))->toBeFalse();
});

it('sends a page holding a per-visitor fragment no-store even with HTML caching off, so no shared copy keeps it', function (): void {
    // Bug caught: with caching off, fragments were rendered straight into the page uncaptured, so a page holding one
    // visitor's region notice kept its route headers and the static export published it to every visitor.
    config()->set('capell-html-cache.enabled', false);
    app()->instance(RenderHookFragmentRegistry::class, new RenderHookFragmentRegistry);
    $registry = new RenderHookRegistry;
    app()->instance(RenderHookRegistry::class, $registry);
    $registry->contribute(RenderHookContributionData::extension(
        location: RenderHookLocation::BodyEnd,
        extension: new class implements RenderHookExtensionInterface
        {
            public function render(RenderHookContext $context): string
            {
                return '<aside data-consent-required="true">consent required</aside>';
            }
        },
        owner: 'vendor/request-fragment-disabled',
        key: 'request-state',
        cacheSafe: false,
        fragment: true,
    ));
    $request = Request::create('https://example.test/fragment', Symfony\Component\HttpFoundation\Request::METHOD_GET);
    app()->instance('request', $request);

    $response = resolve(HtmlCacheMiddleware::class)->handle($request, fn (): Response => response(
        '<main>shell' . $registry->renderAll(RenderHookLocation::BodyEnd) . '</main>',
        200,
        ['Content-Type' => 'text/html'],
    ));

    capell_expect($response->getContent())->toContain('consent required')
        ->and($response->headers->hasCacheControlDirective('no-store'))->toBeTrue()
        ->and(PrivateFrontendResponse::isMarked($request, $response))->toBeTrue();
});

it('sends a page carrying a session token no-store even with HTML caching off', function (): void {
    // Bug caught: with caching off a page baking in a CSRF token kept its route headers and could be exported.
    config()->set('capell-html-cache.enabled', false);
    $request = Request::create('https://example.test/form', Symfony\Component\HttpFoundation\Request::METHOD_GET);
    app()->instance('request', $request);

    $response = resolve(HtmlCacheMiddleware::class)->handle($request, fn (): Response => response(
        '<form><input type="hidden" name="_token" value="abcdefghijklmnopqrstuvwxyz0123456789ABCD"></form>',
        200,
        ['Content-Type' => 'text/html'],
    ));

    capell_expect($response->headers->hasCacheControlDirective('no-store'))->toBeTrue();
});

it('reconstructs the same cached shell for two request-specific fragment states', function (): void {
    Storage::fake('page_cache');

    $fragments = new RenderHookFragmentRegistry;
    app()->instance(RenderHookFragmentRegistry::class, $fragments);
    $registry = new RenderHookRegistry;
    app()->instance(RenderHookRegistry::class, $registry);
    $registry->contribute(RenderHookContributionData::extension(
        location: RenderHookLocation::BodyEnd,
        extension: new class implements RenderHookExtensionInterface
        {
            public function render(RenderHookContext $context): string
            {
                return request()->headers->get('X-Test-Region') === 'uk'
                    ? '<aside data-consent-required="true">consent required</aside>'
                    : '<aside data-consent-required="false">consent not required</aside>';
            }
        },
        owner: 'vendor/request-fragment',
        key: 'request-state',
        cacheSafe: false,
        fragment: true,
    ));

    $url = 'https://example.test/fragment';
    $firstRequest = Request::create($url, Symfony\Component\HttpFoundation\Request::METHOD_GET);
    $firstRequest->headers->set('X-Test-Region', 'uk');

    app()->instance('request', $firstRequest);

    $firstResponse = resolve(HtmlCacheMiddleware::class)->handle(
        $firstRequest,
        fn (): Response => response(
            '<main>shared shell' . $registry->renderAll(RenderHookLocation::BodyEnd) . '</main>',
            200,
            ['Content-Type' => 'text/html', 'Cache-Control' => 'public'],
        ),
    );

    $pageCache = resolve(PageCache::class);
    $shell = $pageCache->getCachePage($firstRequest);
    $fragmentMetadata = $pageCache->getCacheFragmentData($firstRequest);
    $shellHash = is_string($shell) ? hash('sha256', $shell) : null;

    capell_expect($firstResponse->getContent())
        ->toContain('data-consent-required="true"')
        ->and((string) $firstResponse->headers->get('Cache-Control'))->toContain('private')
        ->and((string) $firstResponse->headers->get('Cache-Control'))->toContain('no-store')
        ->and($shell)->toBe('<main>shared shell</main>')
        ->and($fragmentMetadata)->not->toBeNull()
        ->and($shell)->not->toContain('CAPELL_FRAGMENT_');

    $secondRequest = Request::create($url, Symfony\Component\HttpFoundation\Request::METHOD_GET);
    $secondRequest->headers->set('X-Test-Region', 'outside');

    app()->instance('request', $secondRequest);

    $secondResponse = resolve(HtmlCacheMiddleware::class)->handle(
        $secondRequest,
        fn (): Response => throw new RuntimeException('fragment cache hit unexpectedly reached the origin'),
    );

    capell_expect($secondResponse->getContent())
        ->toContain('data-consent-required="false"')
        ->not->toContain('data-consent-required="true"')
        ->and($secondResponse->headers->get('X-Frontend-Cache'))->toBe('HIT')
        ->and((string) $secondResponse->headers->get('Cache-Control'))->toContain('private')
        ->toContain('no-store')
        ->and(hash('sha256', (string) $pageCache->getCachePage($secondRequest)))->toBe($shellHash);
});

it('bounds cached not found pages and prunes the oldest entries', function (): void {
    Storage::fake('page_cache');
    config()->set('capell-html-cache.error_pages.max_files_per_host', 2);
    config()->set('capell-html-cache.error_pages.retain_after_prune', 1);

    SiteDomain::factory()->create([
        'scheme' => 'https',
        'domain' => 'example.test',
        'path' => null,
    ]);

    $firstRequest = Request::create('https://example.test/missing-one', Symfony\Component\HttpFoundation\Request::METHOD_GET);
    app()->instance('request', $firstRequest);
    $pageCache = resolve(PageCache::class);
    $pageCache->cache($this->beginCacheRender($firstRequest), response('first missing', 404, ['Content-Type' => 'text/html']));

    $firstPath = Storage::disk('page_cache')->path('https.example.test/missing-one.404.html');
    touch($firstPath, now()->subMinute()->getTimestamp());

    foreach (['missing-two', 'missing-three'] as $path) {
        $request = Request::create('https://example.test/' . $path, Symfony\Component\HttpFoundation\Request::METHOD_GET);
        $pageCache->cache($this->beginCacheRender($request), response($path, 404, ['Content-Type' => 'text/html']));
    }

    $errorPages = collect(File::allFiles(Storage::disk('page_cache')->path('https.example.test')))
        ->filter(static fn (SplFileInfo $file): bool => str_ends_with($file->getFilename(), PageCache::ERROR_EXTENSION));

    expect($errorPages)->toHaveCount(2)
        ->and(File::exists($firstPath))->toBeFalse()
        ->and(Storage::disk('page_cache')->exists('https.example.test/missing-three.404.html'))->toBeTrue();
});

it('batches html cache hit telemetry off the request path', function (): void {
    Queue::fake();

    $siteDomain = SiteDomain::factory()->create([
        'scheme' => 'https',
        'domain' => 'example.test',
        'path' => null,
    ]);
    $url = 'https://example.test/batched';
    $cachedModelUrl = CachedModelUrl::query()->create([
        'url' => $url,
        'url_hash' => CachedModelUrl::hashUrl($url),
        'path' => '/batched',
        'site_id' => $siteDomain->site_id,
        'site_domain_id' => $siteDomain->getKey(),
        'language_id' => $siteDomain->language_id,
        'cacheable_type' => SiteDomain::class,
        'cacheable_id' => $siteDomain->getKey(),
        'cached_at' => now(),
        'last_seen_at' => now(),
    ]);
    $request = Request::create($url, Symfony\Component\HttpFoundation\Request::METHOD_GET);

    RecordHtmlCacheHitAction::run($request, 12);
    RecordHtmlCacheHitAction::run($request, 18);

    Queue::assertPushed(FlushHtmlCacheHitBatchJob::class, 1);
    expect($cachedModelUrl->refresh()->hit_count)->toBe(0)
        ->and($cachedModelUrl->bytes_served)->toBe(0);

    new FlushHtmlCacheHitBatchJob(CachedModelUrl::hashUrl($url))->handle();

    expect($cachedModelUrl->refresh()->hit_count)->toBe(2)
        ->and($cachedModelUrl->bytes_served)->toBe(30)
        ->and($cachedModelUrl->last_hit_at)->not->toBeNull();
});

it('bypasses cached html for an anonymous session cookie outside the proved state-free paths by default', function (): void {
    Storage::fake('page_cache');
    config()->set('session.cookie', 'capell_session');

    $siteDomain = SiteDomain::factory()->create([
        'scheme' => 'https',
        'domain' => 'example.test',
        'path' => null,
    ]);
    $request = Request::create('https://example.test/about', Symfony\Component\HttpFoundation\Request::METHOD_GET);
    app()->instance('request', $request);
    resolve(PageCache::class)->cache($this->beginCacheRender($request), response('cached html', 200, ['Content-Type' => 'text/html']));

    $request->cookies->set('capell_session', 'session-value');

    $response = resolve(HtmlCacheMiddleware::class)->handle(
        $request,
        fn (): Response => response('fresh html', 200, ['Content-Type' => 'text/html']),
    );

    capell_expect($response->getContent())->toBe('fresh html')
        ->and($response->headers->get('X-Frontend-Cache'))->toBeNull()
        ->and((string) $response->headers->get('Cache-Control'))->toContain('no-store');
});

it('sends a client that explicitly accepts markdown to the application instead of the cached html', function (): void {
    Storage::fake('page_cache');

    SiteDomain::factory()->create([
        'scheme' => 'https',
        'domain' => 'example.test',
        'path' => null,
    ]);
    $request = Request::create('https://example.test/about', Symfony\Component\HttpFoundation\Request::METHOD_GET);
    app()->instance('request', $request);
    resolve(PageCache::class)->cache($this->beginCacheRender($request), response('cached html', 200, ['Content-Type' => 'text/html']));

    $markdownRequest = Request::create('https://example.test/about', Symfony\Component\HttpFoundation\Request::METHOD_GET, server: ['HTTP_ACCEPT' => 'text/markdown']);
    app()->instance('request', $markdownRequest);

    $markdown = resolve(HtmlCacheMiddleware::class)->handle(
        $markdownRequest,
        fn (): Response => response('# Heading', 200, ['Content-Type' => 'text/markdown; charset=utf-8', 'Vary' => 'Accept']),
    );

    $browserRequest = Request::create('https://example.test/about', Symfony\Component\HttpFoundation\Request::METHOD_GET, server: ['HTTP_ACCEPT' => 'text/html,application/xhtml+xml,*/*;q=0.8']);
    app()->instance('request', $browserRequest);

    $browser = resolve(HtmlCacheMiddleware::class)->handle(
        $browserRequest,
        fn (): Response => response('fresh html', 200, ['Content-Type' => 'text/html']),
    );

    capell_expect($markdown->getContent())->toBe('# Heading')
        ->and($markdown->headers->get('X-Frontend-Cache'))->toBeNull()
        ->and($browser->getContent())->toBe('cached html')
        ->and($browser->headers->get('X-Frontend-Cache'))->toBe('HIT');
});

it('answers a visitor who still holds the stored page without sending it again', function (string $method): void {
    Storage::fake('page_cache');
    config()->set('capell-html-cache.cache_skip_authenticated', false);
    SiteDomain::factory()->create(['scheme' => 'https', 'domain' => 'example.test', 'path' => null]);
    $ask = function (string $html, ?string $held = null, bool $signedIn = false) use ($method): Symfony\Component\HttpFoundation\Response {
        $request = Request::create('https://example.test/about', $method);
        $request->headers->set('If-None-Match', $held);
        // Binding a request gives it the framework's own user resolver, so the visitor comes after.
        app()->instance('request', $request);
        $request->setUserResolver(static fn (): ?User => $signedIn ? User::factory()->create() : null);

        return resolve(HtmlCacheMiddleware::class)->handle($request, static fn (): Response => response($html, $html === '' ? 404 : 200, ['Content-Type' => 'text/html']));
    };
    $store = function (string $html): void {
        $request = Request::create('https://example.test/about');
        app()->instance('request', $request);
        resolve(PageCache::class)->cache($this->beginCacheRender($request), response($html, 200, ['Content-Type' => 'text/html']));
    };

    $store('<main>first</main>');
    $etag = $ask('origin')->headers->get('ETag');
    $again = $ask('origin', $etag);

    capell_expect($etag)->toBeString()
        ->and($again->getStatusCode())->toBe(304)
        ->and((string) $again->getContent())->toBe('')
        ->and($again->headers->get('ETag'))->toBe($etag)
        ->and((string) $again->headers->get('Cache-Control'))->toContain('public')
        // A proxy that compresses the page sends the same validator in its strong form.
        ->and($ask('origin', substr((string) $etag, 2))->getStatusCode())->toBe(304);

    // The copy for a signed-in visitor is theirs alone, so it carries nothing to compare.
    $signedIn = $ask('origin', $etag, signedIn: true);
    capell_expect($signedIn->getStatusCode())->toBe(200)
        ->and($signedIn->headers->has('ETag'))->toBeFalse();

    $store('<main>changed</main>');
    $changed = $ask('origin', $etag);
    capell_expect($changed->getStatusCode())->toBe(200)
        ->and($changed->headers->get('ETag'))->not->toBe($etag);

    ClearCachedUrlAction::run('https://example.test/about');
    capell_expect($ask('', $changed->headers->get('ETag'))->getStatusCode())->toBe(404);
})->with(['GET', 'HEAD']);

it('sends a page whole to a visitor who holds an older copy once its gate is closed', function (): void {
    Storage::fake('page_cache');
    htmlCacheCreateAccessGateAreasTable();
    SiteDomain::factory()->create(['scheme' => 'https', 'domain' => 'example.test', 'path' => null]);
    $request = Request::create('https://example.test/about');
    app()->instance('request', $request);
    resolve(PageCache::class)->cache($this->beginCacheRender($request), response('<main>public</main>', 200, ['Content-Type' => 'text/html']));
    $etag = resolve(HtmlCacheMiddleware::class)->handle(Request::create('https://example.test/about'), static fn (): Response => throw new RuntimeException('The stored page was not used.'))->headers->get('ETag');

    $gated = Request::create('https://example.test/about');
    $gated->headers->set('If-None-Match', $etag);
    $gated->attributes->set('access_gate.protected', true);

    app()->instance('request', $gated);
    $response = resolve(HtmlCacheMiddleware::class)->handle($gated, static fn (): Response => response('<main>sign in</main>', 200, ['Content-Type' => 'text/html']));

    capell_expect($etag)->toBeString()
        ->and($response->getStatusCode())->toBe(200)
        ->and($response->getContent())->toBe('<main>sign in</main>')
        ->and($response->headers->has('ETag'))->toBeFalse();
});

it('serves cached html privately to a signed-in visitor with a session cookie', function (): void {
    Storage::fake('page_cache');
    config()->set('session.cookie', 'capell_session');
    config()->set('capell-html-cache.cache_skip_authenticated', false);

    $siteDomain = SiteDomain::factory()->create([
        'scheme' => 'https',
        'domain' => 'example.test',
        'path' => null,
    ]);
    $request = Request::create('https://example.test/about', Symfony\Component\HttpFoundation\Request::METHOD_GET);
    app()->instance('request', $request);
    resolve(PageCache::class)->cache($this->beginCacheRender($request), response('cached html', 200, ['Content-Type' => 'text/html']));

    $request->cookies->set('capell_session', 'session-value');
    $request->setUserResolver(fn (): User => User::factory()->create());

    $response = resolve(HtmlCacheMiddleware::class)->handle(
        $request,
        fn (): Response => response('fresh html', 200, ['Content-Type' => 'text/html']),
    );

    capell_expect($response->getContent())->toBe('cached html')
        ->and($response->headers->get('X-Frontend-Cache'))->toBe('HIT')
        ->and((string) $response->headers->get('Cache-Control'))->toContain('private')
        ->and((string) $response->headers->get('Cache-Control'))->toContain('no-store')
        ->and((string) $response->headers->get('Cache-Control'))->not->toContain('public');
});

it('serves a proved state-free shell publicly to an anonymous session cookie and privately to a signed-in visitor', function (): void {
    Storage::fake('page_cache');
    config()->set('session.cookie', 'capell_session');
    config()->set('capell-html-cache.anonymous_session_cookie.shared_paths', ['start/build']);

    SiteDomain::factory()->create([
        'scheme' => 'https',
        'domain' => 'example.test',
        'path' => null,
    ]);
    $cacheRequest = Request::create('https://example.test/start/build', Symfony\Component\HttpFoundation\Request::METHOD_GET);
    app()->instance('request', $cacheRequest);
    resolve(PageCache::class)->cache($this->beginCacheRender($cacheRequest), response('static shell', 200, ['Content-Type' => 'text/html']));

    $anonymousRequest = Request::create('https://example.test/start/build', Symfony\Component\HttpFoundation\Request::METHOD_GET);
    $anonymousRequest->cookies->set('capell_session', 'anonymous-session');

    $anonymousResponse = resolve(HtmlCacheMiddleware::class)->handle(
        $anonymousRequest,
        fn (): Response => response('unexpected origin', 200, ['Content-Type' => 'text/html']),
    );

    capell_expect($anonymousResponse->getContent())->toBe('static shell')
        ->and($anonymousResponse->headers->get('X-Frontend-Cache'))->toBe('HIT')
        ->and((string) $anonymousResponse->headers->get('Cache-Control'))->toContain('public');

    $authenticatedRequest = Request::create('https://example.test/start/build', Symfony\Component\HttpFoundation\Request::METHOD_GET);
    $authenticatedRequest->cookies->set('capell_session', 'authenticated-session');
    $authenticatedRequest->setUserResolver(fn (): User => User::factory()->create());

    $authenticatedResponse = resolve(HtmlCacheMiddleware::class)->handle(
        $authenticatedRequest,
        fn (): Response => response('private origin', 200, ['Content-Type' => 'text/html']),
    );

    capell_expect($authenticatedResponse->getContent())->toBe('static shell')
        ->and($authenticatedResponse->headers->get('X-Frontend-Cache'))->toBe('HIT')
        ->and((string) $authenticatedResponse->headers->get('Cache-Control'))->toContain('no-store')
        ->and((string) $authenticatedResponse->headers->get('Cache-Control'))->not->toContain('public');
});

it('keeps explicit private state endpoints private when a shared shell wildcard also matches', function (): void {
    config()->set('session.cookie', 'capell_session');
    config()->set('capell-html-cache.anonymous_session_cookie.shared_paths', ['site-briefs/*']);
    config()->set('capell-html-cache.anonymous_session_cookie.private_paths', ['site-briefs/*.state']);

    $request = Request::create('https://example.test/site-briefs/reference.state', Symfony\Component\HttpFoundation\Request::METHOD_GET);
    $request->cookies->set('capell_session', 'anonymous-session');

    $response = resolve(HtmlCacheMiddleware::class)->handle(
        $request,
        fn (): Response => response('private state', 200, ['Content-Type' => 'text/html']),
    );

    capell_expect($response->getContent())->toBe('private state')
        ->and((string) $response->headers->get('Cache-Control'))->toContain('no-store');
});

it('uses configured public cache-control ages for cached responses', function (array $purge, int $expectedStaleWhileRevalidate): void {
    Storage::fake('page_cache');
    config()->set('capell-html-cache.http_cache.shared_max_age', 900);
    config()->set('capell-html-cache.http_cache.browser_max_age', 120);
    config()->set('capell-html-cache.http_cache.stale_while_revalidate', 3600);
    config()->set('capell-html-cache.http_cache.unpurged_stale_while_revalidate', 45);

    $siteDomain = SiteDomain::factory()->create([
        'scheme' => 'https',
        'domain' => 'example.test',
        'path' => null,
    ]);
    $request = Request::create('https://example.test/about', Symfony\Component\HttpFoundation\Request::METHOD_GET);
    app()->instance('request', $request);
    resolve(PageCache::class)->cache($this->beginCacheRender($request), response('cached html', 200, ['Content-Type' => 'text/html']));
    $cachedModelUrl = CachedModelUrl::query()->create([
        'url' => 'https://example.test/about',
        'url_hash' => CachedModelUrl::hashUrl('https://example.test/about'),
        'path' => '/about',
        'site_id' => $siteDomain->site_id,
        'site_domain_id' => $siteDomain->getKey(),
        'language_id' => $siteDomain->language_id,
        'cacheable_type' => SiteDomain::class,
        'cacheable_id' => $siteDomain->getKey(),
        'cached_at' => now(),
        'last_seen_at' => now(),
    ]);

    // Configured after the setup writes above, so their purges do not reach the endpoint.
    config()->set('capell-html-cache.purge', [...(array) config('capell-html-cache.purge'), ...$purge]);

    $response = resolve(HtmlCacheMiddleware::class)->handle(
        $request,
        fn (): Response => response('fresh html', 200, ['Content-Type' => 'text/html']),
    );

    $cacheControl = (string) $response->headers->get('Cache-Control');

    capell_expect($cacheControl)
        ->toContain('public')
        ->toContain('s-maxage=900')
        ->toContain('max-age=120')
        ->toContain('stale-while-revalidate=' . $expectedStaleWhileRevalidate)
        ->and((string) $response->headers->get('Cache-Tag'))->toContain('host-example-test')
        ->and($response->headers->has('Surrogate-Key'))->toBeFalse();
})->with([
    // A withdrawal purges the edge, so a long revalidation window cannot keep withdrawn pages live.
    'ready edge purger' => [['driver' => 'http', 'endpoint' => 'https://purge.example.test/purge', 'token' => 'purge-token'], 3600],
    // Nothing would purge a withdrawn page, so shared caches may only serve it briefly.
    'no edge purger' => [['driver' => 'null'], 45],
    'misconfigured edge purger' => [['driver' => 'http', 'endpoint' => 'http://insecure.example.test/purge', 'token' => 'purge-token'], 45],
]);

it('exposes Surrogate-Key only when the deployment opts in', function (): void {
    config(['capell-html-cache.expose_surrogate_key_header' => true]);
    $request = Request::create('https://example.test/opt-in', Symfony\Component\HttpFoundation\Request::METHOD_GET);
    app()->instance('request', $request);

    $response = resolve(HtmlCacheMiddleware::class)->handle(
        $request,
        fn (): Response => response('fresh html', 200, ['Content-Type' => 'text/html']),
    );

    expect((string) $response->headers->get('Surrogate-Key'))->toContain('host-example-test')
        ->and((string) $response->headers->get('Cache-Tag'))->toContain('host-example-test');
});

it('refuses to read or write cache files for hostile request path segments', function (string $url): void {
    Storage::fake('page_cache');

    $request = Request::create($url, Symfony\Component\HttpFoundation\Request::METHOD_GET);
    $response = response('unsafe html', 200, ['Content-Type' => 'text/html']);
    $pageCache = resolve(PageCache::class);

    expect($pageCache->shouldCachePage($request, $response))->toBeFalse()
        ->and($pageCache->getCachePage($request))->toBeFalse();

    $pageCache->cache($this->beginCacheRender($request), $response);

    $cacheRoot = Storage::disk('page_cache')->path('');
    $cachedFiles = File::isDirectory($cacheRoot) ? Storage::disk('page_cache')->allFiles() : [];

    expect($cachedFiles)->toBe([]);
})->with([
    'plain traversal' => ['https://example.test/unsafe/../secret'],
    'encoded traversal' => ['https://example.test/unsafe/%2e%2e/secret'],
    'double encoded traversal' => ['https://example.test/unsafe/%252e%252e/secret'],
    'encoded backslash' => ['https://example.test/unsafe/%5c/secret'],
    'encoded null byte' => ['https://example.test/unsafe/%00/secret'],
    'overlong segment' => ['https://example.test/unsafe/' . str_repeat('a', 256)],
]);

it('caches active access gate area lookups so repeated anonymous requests do not query the access gate table', function (): void {
    Cache::flush();
    htmlCacheCreateAccessGateAreasTable();
    DB::table('access_gate_areas')->insert([
        'key' => 'capell-preview',
        'status' => 'active',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $middleware = resolve(HtmlCacheMiddleware::class);
    DB::enableQueryLog();

    $firstRequest = Request::create('https://example.test/about', Symfony\Component\HttpFoundation\Request::METHOD_GET);
    app()->instance('request', $firstRequest);
    $firstResponse = $middleware->handle(
        $firstRequest,
        fn (): Response => response('protected html', 200, ['Content-Type' => 'text/html']),
    );
    $queriesAfterFirstRequest = htmlCacheAccessGateQueryCount();

    $secondRequest = Request::create('https://example.test/contact', Symfony\Component\HttpFoundation\Request::METHOD_GET);
    app()->instance('request', $secondRequest);
    $secondResponse = $middleware->handle(
        $secondRequest,
        fn (): Response => response('protected contact', 200, ['Content-Type' => 'text/html']),
    );

    capell_expect((string) $firstResponse->headers->get('Cache-Control'))->toContain('private')
        ->toContain('no-store')
        ->and((string) $secondResponse->headers->get('Cache-Control'))->toContain('private')
        ->toContain('no-store')
        ->and($queriesAfterFirstRequest)->toBeGreaterThan(0)
        ->and(htmlCacheAccessGateQueryCount())->toBe($queriesAfterFirstRequest);
});

it('decides whether a cache miss may be written without reading the cache tracking tables', function (): void {
    Storage::fake('page_cache');
    SiteDomain::factory()->create([
        'scheme' => 'https',
        'domain' => 'example.test',
        'path' => null,
    ]);
    DB::enableQueryLog();
    DB::flushQueryLog();

    $request = Request::create('https://example.test/tracking-free', Symfony\Component\HttpFoundation\Request::METHOD_GET);
    app()->instance('request', $request);
    $response = resolve(HtmlCacheMiddleware::class)->handle(
        $request,
        fn (): Response => response('<main>tracking free</main>', 200, ['Content-Type' => 'text/html']),
    );

    $trackingReads = collect(DB::getQueryLog())
        ->map(static fn (array $entry): string => (string) $entry['query'])
        ->filter(static fn (string $sql): bool => (str_starts_with(mb_strtolower($sql), 'select') && str_contains($sql, 'cached_model_urls'))
            || (str_starts_with(mb_strtolower($sql), 'select') && str_contains($sql, 'stale_cached_urls')))
        ->values()
        ->all();

    expect($response->headers->get('X-Frontend-Cache'))->toBe('MISS')
        ->and(Storage::disk('page_cache')->get('https.example.test/tracking-free.html'))->toBe('<main>tracking free</main>')
        ->and($trackingReads)->toBe([]);
});

it('shares the access gate area table probe with the runtime schema state of the request', function (): void {
    Cache::flush();
    htmlCacheCreateAccessGateAreasTable();
    $schemaState = resolve(RuntimeSchemaState::class);
    expect($schemaState->hasTable('access_gate_areas'))->toBeTrue();

    DB::enableQueryLog();
    DB::flushQueryLog();

    expect(resolve(ActiveAccessGateAreaResolver::class)->refreshActiveArea())->toBeFalse();

    $tableProbes = collect(DB::getQueryLog())
        ->map(static fn (array $entry): string => (string) $entry['query'])
        ->filter(static fn (string $sql): bool => str_contains($sql, 'information_schema.tables') || str_contains($sql, 'sqlite_master'))
        ->values()
        ->all();

    expect($tableProbes)->toBe([])
        ->and(htmlCacheAccessGateQueryCount())->toBe(1);
});

it('refreshes cached active access gate area lookups after gate status changes', function (): void {
    Cache::flush();
    config()->set('capell-html-cache.access_gate.active_area_cache_seconds', 60);
    htmlCacheCreateAccessGateAreasTable();
    DB::table('access_gate_areas')->insert([
        'key' => 'capell-preview',
        'status' => 'active',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $resolver = resolve(ActiveAccessGateAreaResolver::class);

    expect($resolver->hasActiveArea())->toBeTrue();

    DB::table('access_gate_areas')
        ->where('key', 'capell-preview')
        ->update(['status' => 'paused', 'updated_at' => now()]);

    expect($resolver->refreshActiveArea())->toBeFalse();

    DB::table('access_gate_areas')
        ->where('key', 'capell-preview')
        ->update(['status' => 'active', 'updated_at' => now()]);

    expect($resolver->refreshActiveArea())->toBeTrue();
});

it('can disable active access gate area caching for immediate gate status reads', function (): void {
    Cache::flush();
    config()->set('capell-html-cache.access_gate.active_area_cache_seconds', 0);
    htmlCacheCreateAccessGateAreasTable();
    DB::table('access_gate_areas')->insert([
        'key' => 'capell-preview',
        'status' => 'active',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $resolver = resolve(ActiveAccessGateAreaResolver::class);

    expect($resolver->hasActiveArea())->toBeTrue();

    DB::table('access_gate_areas')
        ->where('key', 'capell-preview')
        ->update(['status' => 'paused', 'updated_at' => now()]);

    expect($resolver->hasActiveArea())->toBeFalse();
});

it('serves cached html privately to a signed-in visitor without a session cookie', function (): void {
    Storage::fake('page_cache');

    $siteDomain = SiteDomain::factory()->create([
        'scheme' => 'https',
        'domain' => 'example.test',
        'path' => null,
    ]);
    $request = Request::create('https://example.test/about', Symfony\Component\HttpFoundation\Request::METHOD_GET);
    app()->instance('request', $request);
    resolve(PageCache::class)->cache($this->beginCacheRender($request), response('cached html', 200, ['Content-Type' => 'text/html']));

    $request->setUserResolver(fn (): User => User::factory()->create());

    $response = resolve(HtmlCacheMiddleware::class)->handle(
        $request,
        fn (): Response => response('fresh html', 200, ['Content-Type' => 'text/html']),
    );

    capell_expect($response->getContent())->toBe('cached html')
        ->and($response->headers->get('X-Frontend-Cache'))->toBe('HIT')
        ->and((string) $response->headers->get('Cache-Control'))->toContain('no-store')
        ->and((string) $response->headers->get('Cache-Control'))->not->toContain('public');
});

it('keeps an authenticated render private when the route itself marks the response public', function (): void {
    Storage::fake('page_cache');

    SiteDomain::factory()->create([
        'scheme' => 'https',
        'domain' => 'example.test',
        'path' => null,
    ]);
    // A remember-me cookie signs the visitor in without a session cookie on the request.
    $request = Request::create('https://example.test/about', Symfony\Component\HttpFoundation\Request::METHOD_GET);
    $request->cookies->set('remember_web_59ba36addc2b2f9401580f014c7f58ea4e30989d', 'remembered');

    app()->instance('request', $request);
    $request->setUserResolver(fn (): User => User::factory()->create());

    $response = resolve(HtmlCacheMiddleware::class)->handle(
        $request,
        fn (): Response => response('signed-in html', 200, [
            'Content-Type' => 'text/html',
            'Cache-Control' => 'public, max-age=300, s-maxage=300',
        ]),
    );

    $cacheControl = (string) $response->headers->get('Cache-Control');

    capell_expect($response->getContent())->toBe('signed-in html')
        ->and($cacheControl)->toContain('private')
        ->and($cacheControl)->toContain('no-store')
        ->and($cacheControl)->not->toContain('public');
});

it('bypasses cached html for access gated protected requests', function (): void {
    Storage::fake('page_cache');

    $siteDomain = SiteDomain::factory()->create([
        'scheme' => 'https',
        'domain' => 'example.test',
        'path' => null,
    ]);
    $request = Request::create('https://example.test/about', Symfony\Component\HttpFoundation\Request::METHOD_GET);
    $request->attributes->set('access_gate.protected', true);

    app()->instance('request', $request);
    resolve(PageCache::class)->cache($this->beginCacheRender($request), response('cached html', 200, ['Content-Type' => 'text/html']));

    $response = resolve(HtmlCacheMiddleware::class)->handle(
        $request,
        fn (): Response => response('protected html', 200, ['Content-Type' => 'text/html']),
    );

    capell_expect($response->getContent())->toBe('protected html')
        ->and($response->headers->get('X-Frontend-Cache'))->toBeNull()
        ->and((string) $response->headers->get('Cache-Control'))->toContain('no-store');
});

it('stores no page that the gate marks while it is made, and takes an older copy away', function (bool $refresh): void {
    Storage::fake('page_cache');
    SiteDomain::factory()->create(['scheme' => 'https', 'domain' => 'example.test', 'path' => null]);

    if ($refresh) {
        $stored = Request::create('https://example.test/about');
        app()->instance('request', $stored);
        resolve(PageCache::class)->cache($this->beginCacheRender($stored), response('<main>older copy</main>', 200, ['Content-Type' => 'text/html']));
        capell_expect(Storage::disk('page_cache')->allFiles())->not->toBe([]);
    }

    $request = Request::create('https://example.test/about');
    $request->attributes->set(HtmlCacheMiddleware::BYPASS_CACHE_READ_ATTRIBUTE, $refresh);

    app()->instance('request', $request);
    $response = resolve(HtmlCacheMiddleware::class)->handle($request, static function (Request $request): Response {
        // The gate before a page is asked once the page is known, after the cache was read.
        $request->attributes->set('access_gate.protected', true);

        return response('<main>let through</main>', 200, ['Content-Type' => 'text/html', 'Cache-Control' => 'public, max-age=600']);
    });

    capell_expect($response->getContent())->toBe('<main>let through</main>')
        ->and((string) $response->headers->get('Cache-Control'))->toContain('no-store')->not->toContain('public')
        ->and($request->attributes->get(HtmlCacheMiddleware::CACHE_WRITE_SUCCEEDED_ATTRIBUTE))->toBeFalse()
        ->and(array_filter(Storage::disk('page_cache')->allFiles(), static fn (string $file): bool => str_ends_with($file, '.html')))->toBe([]);
})->with(['a visit' => [false], 'a refresh of a stored page' => [true]]);

it('bypasses cached html for access gate browser token requests even when authenticated cache reads are enabled', function (string $configured, string $cookie): void {
    Storage::fake('page_cache');
    config()->set('capell-html-cache.cache_skip_authenticated', false);

    $siteDomain = SiteDomain::factory()->create([
        'scheme' => 'https',
        'domain' => 'example.test',
        'path' => null,
    ]);
    $request = Request::create('https://example.test/about', Symfony\Component\HttpFoundation\Request::METHOD_GET);
    config()->set('access-gate.cookies.browser_token.name', $configured);
    $request->cookies->set($cookie, 'token-value');

    app()->instance('request', $request);
    resolve(PageCache::class)->cache($this->beginCacheRender($request), response('cached html', 200, ['Content-Type' => 'text/html']));

    $response = resolve(HtmlCacheMiddleware::class)->handle(
        $request,
        fn (): Response => response('token html', 200, ['Content-Type' => 'text/html']),
    );

    capell_expect($response->getContent())->toBe('token html')
        ->and($response->headers->get('X-Frontend-Cache'))->toBeNull()
        ->and((string) $response->headers->get('Cache-Control'))->toContain('no-store');
})->with([
    'the cookie of one area' => ['capell_access_gate_browser_token', 'area7_capell_access_gate_browser_token'],
    'the cookie from before each area had one' => ['capell_access_gate_browser_token', 'capell_access_gate_browser_token'],
    'the cookie of one area, tied to the host' => ['__Host-gate', '__Host-area7_gate'],
]);

it('bypasses cache reads and writes for configured path rules', function (): void {
    Storage::fake('page_cache');
    config()->set('capell-html-cache.bypass.paths', ['/account/*']);

    $siteDomain = SiteDomain::factory()->create([
        'scheme' => 'https',
        'domain' => 'example.test',
        'path' => null,
    ]);
    $request = Request::create('https://example.test/account/profile', Symfony\Component\HttpFoundation\Request::METHOD_GET);
    app()->instance('request', $request);
    config()->set('capell-html-cache.bypass.paths', []);
    resolve(PageCache::class)->cache($this->beginCacheRender($request), response('cached profile', 200, ['Content-Type' => 'text/html']));
    config()->set('capell-html-cache.bypass.paths', ['/account/*']);

    $response = resolve(HtmlCacheMiddleware::class)->handle(
        $request,
        fn (): Response => response('fresh profile', 200, ['Content-Type' => 'text/html']),
    );

    capell_expect($response->getContent())->toBe('fresh profile')
        ->and($response->headers->get('X-Frontend-Cache'))->toBeNull()
        ->and((string) $response->headers->get('Cache-Control'))->toContain('no-store')
        ->and(Storage::disk('page_cache')->exists('https.example.test/account/profile.html'))->toBeFalse();
});

it('bypasses cache reads and writes for configured cookie rules', function (): void {
    Storage::fake('page_cache');
    config()->set('capell-html-cache.bypass.cookies', ['currency_*']);

    $siteDomain = SiteDomain::factory()->create([
        'scheme' => 'https',
        'domain' => 'example.test',
        'path' => null,
    ]);
    $request = Request::create('https://example.test/pricing', Symfony\Component\HttpFoundation\Request::METHOD_GET);
    app()->instance('request', $request);
    config()->set('capell-html-cache.bypass.cookies', []);
    resolve(PageCache::class)->cache($this->beginCacheRender($request), response('cached pricing', 200, ['Content-Type' => 'text/html']));
    config()->set('capell-html-cache.bypass.cookies', ['currency_*']);

    $request->headers->set('Cookie', 'currency_bucket=gbp');

    $response = resolve(HtmlCacheMiddleware::class)->handle(
        $request,
        fn (): Response => response('fresh pricing', 200, ['Content-Type' => 'text/html']),
    );

    capell_expect($response->getContent())->toBe('fresh pricing')
        ->and($response->headers->get('X-Frontend-Cache'))->toBeNull()
        ->and((string) $response->headers->get('Cache-Control'))->toContain('no-store')
        ->and(Storage::disk('page_cache')->exists('https.example.test/pricing.html'))->toBeTrue()
        ->and(Storage::disk('page_cache')->get('https.example.test/pricing.html'))->toBe('cached pricing');
});

it('does not write cached html when the response contains authoring markers', function (): void {
    Storage::fake('page_cache');
    $siteDomain = SiteDomain::factory()->create([
        'scheme' => 'https',
        'domain' => 'example.test',
        'path' => null,
    ]);
    $request = Request::create('https://example.test/about', Symfony\Component\HttpFoundation\Request::METHOD_GET);
    app()->instance('request', $request);

    $response = resolve(HtmlCacheMiddleware::class)->handle(
        $request,
        fn (): Response => response('<div data-capell-editor="1"></div>', 200, ['Content-Type' => 'text/html']),
    );

    capell_expect($response->headers->get('X-Frontend-Cache'))->toBe('BYPASS')
        ->and((string) $response->headers->get('Cache-Control'))->toContain('no-store')
        ->and(htmlCachePageEntries())->toBe([]);
});

it('does not write or publicly cache HTML containing a baked CSRF token', function (): void {
    Storage::fake('page_cache');
    SiteDomain::factory()->create([
        'scheme' => 'https',
        'domain' => 'example.test',
        'path' => null,
    ]);
    $request = Request::create('https://example.test/contact', Symfony\Component\HttpFoundation\Request::METHOD_GET);
    app()->instance('request', $request);

    $response = resolve(HtmlCacheMiddleware::class)->handle(
        $request,
        fn (): Response => response('<form><input type="hidden" name="_token" value="abc123"></form>', 200, ['Content-Type' => 'text/html']),
    );

    capell_expect($response->headers->get('X-Frontend-Cache'))->toBe('BYPASS')
        ->and((string) $response->headers->get('Cache-Control'))->toContain('private')
        ->and((string) $response->headers->get('Cache-Control'))->toContain('no-store')
        ->and(htmlCachePageEntries())->toBe([]);
});

// Guard: a public page holding a Livewire form carries Livewire's per-visitor CSRF token and must stay out of the cache.
it("does not write or publicly cache a page carrying Livewire's CSRF token", function (string $html): void {
    Storage::fake('page_cache');
    SiteDomain::factory()->create([
        'scheme' => 'https',
        'domain' => 'example.test',
        'path' => null,
    ]);
    $request = Request::create('https://example.test/contact', Symfony\Component\HttpFoundation\Request::METHOD_GET);
    app()->instance('request', $request);

    $response = resolve(HtmlCacheMiddleware::class)->handle(
        $request,
        fn (): Response => response($html, 200, ['Content-Type' => 'text/html']),
    );

    capell_expect($response->headers->get('X-Frontend-Cache'))->toBe('BYPASS')
        ->and((string) $response->headers->get('Cache-Control'))->toContain('no-store')
        ->and(htmlCachePageEntries())->toBe([]);
})->with([
    'livewire scripts' => ['<body><div wire:snapshot="{}"></div><script src="/livewire/livewire.js" data-csrf="abc123"></script></body>'],
    'livewire script config' => ['<body><script>window.livewireScriptConfig = {"csrf":"abc123","uri":"/livewire/update"};</script></body>'],
]);

// Bug caught: a public Livewire page (Sitemap, Blog, Events and Archive listings) baked the visitor's
// token into Livewire's script tag, so it was never stored. Capell's frontend now renders that tag
// with an empty placeholder and fills it in client-side; the cache must accept exactly that markup.
it('stores a public Livewire page whose Livewire script tag carries only the empty token placeholder', function (): void {
    Storage::fake('page_cache');
    SiteDomain::factory()->create([
        'scheme' => 'https',
        'domain' => 'example.test',
        'path' => null,
    ]);
    session()->start();
    session()->regenerateToken();

    $visitorToken = csrf_token();
    $html = '<html><head></head><body><main>Sitemap</main>'
        . PublicLivewireScripts::render()
        . '</body></html>';
    $request = Request::create('https://example.test/sitemap', Symfony\Component\HttpFoundation\Request::METHOD_GET);
    app()->instance('request', $request);

    $response = resolve(HtmlCacheMiddleware::class)->handle(
        $request,
        fn (): Response => response($html, 200, ['Content-Type' => 'text/html']),
    );

    capell_expect($html)->toContain('data-update-uri')->not->toContain($visitorToken)
        ->and($response->headers->get('X-Frontend-Cache'))->toBe('MISS')
        ->and(htmlCachePageEntries())->toHaveCount(1);
});

it('does not fail public responses when a cache write fails', function (): void {
    $siteDomain = SiteDomain::factory()->create([
        'scheme' => 'https',
        'domain' => 'example.test',
        'path' => null,
    ]);
    $request = Request::create('https://example.test/about', Symfony\Component\HttpFoundation\Request::METHOD_GET);

    app()->instance('request', $request);
    app()->instance(PageCache::class, resolve(PageCache::class)->setCachePath('/dev/null'));

    $response = resolve(HtmlCacheMiddleware::class)->handle(
        $request,
        fn (): Response => response('fresh html', 200, ['Content-Type' => 'text/html']),
    );

    capell_expect($response->getContent())->toBe('fresh html')
        ->and($response->headers->get('X-Frontend-Cache'))->toBe('MISS')
        ->and($request->attributes->get(HtmlCacheMiddleware::CACHE_WRITE_SUCCEEDED_ATTRIBUTE))->toBeFalse()
        ->and((string) $response->headers->get('Cache-Control'))->toContain('no-store');
});

it('reuses matching public html safety inspection results before caching', function (): void {
    $content = '<main>safe public html</main>';
    $request = Request::create('https://example.test/about', Symfony\Component\HttpFoundation\Request::METHOD_GET);
    $request->attributes->set(AssertPublicHtmlContainsNoAuthoringSurfaceAction::SAFE_INSPECTION_PASSED_ATTRIBUTE, true);
    $request->attributes->set(AssertPublicHtmlContainsNoAuthoringSurfaceAction::SAFE_INSPECTION_HASH_ATTRIBUTE, hash('xxh128', $content));

    $inspector = htmlCacheMiddlewareFakeSafetyInspector(containsAuthoringSurface: true);

    app()->instance(PublicHtmlSafetyInspector::class, $inspector);

    $shouldCache = resolve(PageCache::class)->shouldCachePage(
        $request,
        response($content, 200, ['Content-Type' => 'text/html']),
    );

    capell_expect($shouldCache)->toBeTrue();
    capell_expect($inspector->calls)->toBe(0);
});

it('reuses matching public html safety inspection results in middleware response handling', function (): void {
    Storage::fake('page_cache');

    $content = '<main>safe public html</main>';
    $siteDomain = SiteDomain::factory()->create([
        'scheme' => 'https',
        'domain' => 'example.test',
        'path' => null,
    ]);
    $request = Request::create('https://example.test/about', Symfony\Component\HttpFoundation\Request::METHOD_GET);
    $request->attributes->set(AssertPublicHtmlContainsNoAuthoringSurfaceAction::SAFE_INSPECTION_PASSED_ATTRIBUTE, true);
    $request->attributes->set(AssertPublicHtmlContainsNoAuthoringSurfaceAction::SAFE_INSPECTION_HASH_ATTRIBUTE, hash('xxh128', $content));

    app()->instance('request', $request);

    $inspector = htmlCacheMiddlewareFakeSafetyInspector(containsAuthoringSurface: true);

    app()->instance(PublicHtmlSafetyInspector::class, $inspector);

    $response = resolve(HtmlCacheMiddleware::class)->handle(
        $request,
        fn (): Response => response($content, 200, ['Content-Type' => 'text/html']),
    );

    capell_expect($response->getContent())->toBe($content);
    capell_expect($response->headers->get('X-Frontend-Cache'))->toBe('MISS');
    capell_expect($inspector->calls)->toBe(0);
});

it('rejects cache eligibility for unsafe request and response states', function (): void {
    $pageCache = resolve(PageCache::class);
    $htmlResponse = response('<main>Public</main>', 200, ['Content-Type' => 'text/html']);

    app()->instance(CacheBypassResolver::class, new readonly class implements CacheBypassResolver
    {
        public function shouldBypass(): bool
        {
            return true;
        }
    });

    expect($pageCache->shouldCachePage(Request::create('https://example.test/about'), $htmlResponse))->toBeFalse();

    app()->forgetInstance(CacheBypassResolver::class);

    $withQuery = Request::create('https://example.test/about?preview=1');
    $postRequest = Request::create('https://example.test/about', Symfony\Component\HttpFoundation\Request::METHOD_POST);
    $inertiaRequest = Request::create('https://example.test/about');
    $inertiaRequest->headers->set('X-Inertia-Version', 'asset-version');

    $livewireRequest = Request::create('https://example.test/about');
    $livewireRequest->headers->set('x-livewire', 'true');

    $sessionRequest = Request::create('https://example.test/about');
    $sessionRequest->setLaravelSession(resolve(Session::class));

    session()->put('_old_input', ['email' => 'ben@example.test']);

    expect($pageCache->shouldCachePage(Request::create('https://example.test/about?without_html_cache=1'), $htmlResponse))->toBeFalse()
        ->and($pageCache->shouldCachePage($withQuery, $htmlResponse))->toBeFalse()
        ->and($pageCache->shouldCachePage($postRequest, $htmlResponse))->toBeFalse()
        ->and($pageCache->shouldCachePage($inertiaRequest, $htmlResponse))->toBeFalse()
        ->and($pageCache->shouldCachePage($sessionRequest, $htmlResponse))->toBeFalse()
        ->and($pageCache->shouldCachePage(Request::create('https://example.test/about'), response('error', 500, ['Content-Type' => 'text/html'])))->toBeFalse()
        ->and($pageCache->shouldCachePage(Request::create('https://example.test/about'), response()->json(['ok' => true])))->toBeFalse()
        ->and($pageCache->shouldCachePage($livewireRequest, $htmlResponse))->toBeFalse();
});

it('rejects cache eligibility for configured bypass rules', function (): void {
    Storage::fake('page_cache');
    config()->set('capell-html-cache.bypass.paths', ['checkout/*']);
    config()->set('capell-html-cache.bypass.cookies', ['preview_segment']);

    $pageCache = resolve(PageCache::class);
    $htmlResponse = response('<main>Public</main>', 200, ['Content-Type' => 'text/html']);
    $pathRequest = Request::create('https://example.test/checkout/payment');
    $cookieRequest = Request::create('https://example.test/pricing');
    $cookieRequest->cookies->set('preview_segment', 'beta');

    app()->instance('request', $pathRequest);
    $pageCache->cache($this->beginCacheRender($pathRequest), $htmlResponse);

    expect($pageCache->shouldCachePage($pathRequest, $htmlResponse))->toBeFalse()
        ->and($pageCache->shouldCachePage($cookieRequest, $htmlResponse))->toBeFalse()
        ->and(Storage::disk('page_cache')->allFiles())->toBe([]);
});

it('writes and forgets error cache files using the public page cache API', function (): void {
    Storage::fake('page_cache');

    $request = Request::create('https://example.test/');
    $pageCache = resolve(PageCache::class);

    $pageCache->cache($this->beginCacheRender($request), response('not found', 404, ['Content-Type' => 'text/html']));

    expect($pageCache->getCacheErrorPage($request))->toBe('not found')
        ->and($pageCache->forget('pc__index__pc'))->toBeTrue()
        ->and($pageCache->getCacheErrorPage($request))->toBeFalse();
});

it('atomically replaces cache files only for the current stale cache claim', function (): void {
    Storage::fake('page_cache');

    $pageCache = resolve(PageCache::class);
    $validRequest = Request::create('https://example.test/about');
    $validStaleUrl = StaleCachedUrl::query()->create([
        'url' => 'https://example.test/about',
        'url_hash' => 'about-hash',
        'path' => '/about',
        'stale_key' => 'about-hash:about',
        'cache_path' => 'about.html',
        'error_cache_path' => 'about.404.html',
        'reason' => 'test',
        'status' => StaleCachedUrl::STATUS_PROCESSING,
        'claim_token' => 'valid-claim',
    ]);
    $validRequest->attributes->set(HtmlCacheMiddleware::STALE_CACHE_ID_ATTRIBUTE, $validStaleUrl->getKey());
    $validRequest->attributes->set(HtmlCacheMiddleware::STALE_CACHE_CLAIM_TOKEN_ATTRIBUTE, 'valid-claim');

    $pageCache->cache($this->beginCacheRender($validRequest), response('fresh about', 200, ['Content-Type' => 'text/html']));

    $invalidRequest = Request::create('https://example.test/contact');
    $invalidStaleUrl = StaleCachedUrl::query()->create([
        'url' => 'https://example.test/contact',
        'url_hash' => 'contact-hash',
        'path' => '/contact',
        'stale_key' => 'contact-hash:contact',
        'cache_path' => 'contact.html',
        'error_cache_path' => 'contact.404.html',
        'reason' => 'test',
        'status' => StaleCachedUrl::STATUS_PENDING,
        'claim_token' => 'old-claim',
    ]);
    $invalidRequest->attributes->set(HtmlCacheMiddleware::STALE_CACHE_ID_ATTRIBUTE, $invalidStaleUrl->getKey());
    $invalidRequest->attributes->set(HtmlCacheMiddleware::STALE_CACHE_CLAIM_TOKEN_ATTRIBUTE, 'new-claim');

    $pageCache->cache($this->beginCacheRender($invalidRequest), response('fresh contact', 200, ['Content-Type' => 'text/html']));

    expect(file_get_contents($pageCache->getCachePath('about.html')))->toBe('fresh about')
        ->and(file_exists($pageCache->getCachePath('contact.html')))->toBeFalse()
        ->and(glob($pageCache->getCachePath('contact.html.tmp.*')) ?: [])->toBe([]);
});

it('rescans public html when the remembered safety inspection hash does not match', function (): void {
    $content = '<main data-capell-editor="1">unsafe public html</main>';
    $request = Request::create('https://example.test/about', Symfony\Component\HttpFoundation\Request::METHOD_GET);
    $request->attributes->set(AssertPublicHtmlContainsNoAuthoringSurfaceAction::SAFE_INSPECTION_PASSED_ATTRIBUTE, true);
    $request->attributes->set(AssertPublicHtmlContainsNoAuthoringSurfaceAction::SAFE_INSPECTION_HASH_ATTRIBUTE, hash('xxh128', '<main>previous safe html</main>'));

    $inspector = htmlCacheMiddlewareFakeSafetyInspector(containsAuthoringSurface: true);

    app()->instance(PublicHtmlSafetyInspector::class, $inspector);

    $shouldCache = resolve(PageCache::class)->shouldCachePage(
        $request,
        response($content, 200, ['Content-Type' => 'text/html']),
    );

    capell_expect($shouldCache)->toBeFalse();
    capell_expect($inspector->calls)->toBe(1);
});

it('rescans middleware public html when the remembered safety inspection hash does not match', function (): void {
    Storage::fake('page_cache');

    $content = '<main data-capell-editor="1">unsafe public html</main>';
    $siteDomain = SiteDomain::factory()->create([
        'scheme' => 'https',
        'domain' => 'example.test',
        'path' => null,
    ]);
    $request = Request::create('https://example.test/about', Symfony\Component\HttpFoundation\Request::METHOD_GET);
    $request->attributes->set(AssertPublicHtmlContainsNoAuthoringSurfaceAction::SAFE_INSPECTION_PASSED_ATTRIBUTE, true);
    $request->attributes->set(AssertPublicHtmlContainsNoAuthoringSurfaceAction::SAFE_INSPECTION_HASH_ATTRIBUTE, hash('xxh128', '<main>previous safe html</main>'));

    app()->instance('request', $request);

    $inspector = htmlCacheMiddlewareFakeSafetyInspector(containsAuthoringSurface: true);

    app()->instance(PublicHtmlSafetyInspector::class, $inspector);

    $response = resolve(HtmlCacheMiddleware::class)->handle(
        $request,
        fn (): Response => response($content, 200, ['Content-Type' => 'text/html']),
    );

    capell_expect($response->headers->get('X-Frontend-Cache'))->toBe('BYPASS');
    capell_expect((string) $response->headers->get('Cache-Control'))->toContain('no-store');
    capell_expect(htmlCachePageEntries())->toBe([]);
    capell_expect($inspector->calls)->toBe(1);
});

it('serves a not found page for a format-character probe without caching it', function (string $url): void {
    Storage::fake('page_cache');
    SiteDomain::factory()->create(['scheme' => 'https', 'domain' => 'example.test', 'path' => null]);
    $request = Request::create($url, Symfony\Component\HttpFoundation\Request::METHOD_GET);
    app()->instance('request', $request);

    $response = resolve(HtmlCacheMiddleware::class)->handle(
        $this->beginCacheRender($request),
        fn (): Response => response('fresh missing', 404, ['Content-Type' => 'text/html']),
    );

    // The static error pages under error/ are published at boot; only the site tree holds page entries.
    $siteRoot = Storage::disk('page_cache')->path('https.example.test');

    capell_expect($response->getStatusCode())->toBe(404)
        ->and($response->getContent())->toBe('fresh missing')
        ->and(File::isDirectory($siteRoot) ? File::allFiles($siteRoot, hidden: true) : [])->toBe([]);
})->with([
    'byte order mark' => ['https://example.test/%EF%BB%BF/credentials'],
    'zero-width space' => ['https://example.test/%E2%80%8B/credentials'],
]);

it('returns cached 404 html with a 404 status code', function (): void {
    Storage::fake('page_cache');
    $siteDomain = SiteDomain::factory()->create([
        'scheme' => 'https',
        'domain' => 'example.test',
        'path' => null,
    ]);
    $request = Request::create('https://example.test/missing', Symfony\Component\HttpFoundation\Request::METHOD_GET);
    app()->instance('request', $request);
    resolve(PageCache::class)->cache($this->beginCacheRender($request), response('missing cached html', 404, ['Content-Type' => 'text/html']));

    $response = resolve(HtmlCacheMiddleware::class)->handle(
        $request,
        fn (): Response => response('fresh missing', 404, ['Content-Type' => 'text/html']),
    );

    capell_expect($response->getStatusCode())->toBe(404)
        ->and($response->getContent())->toBe('missing cached html')
        ->and($response->headers->get('X-Frontend-Cache'))->toBe('HIT');
});

it('reconstructs marked fragments in cached 404 html', function (): void {
    Storage::fake('page_cache');
    SiteDomain::factory()->create([
        'scheme' => 'https',
        'domain' => 'example.test',
        'path' => null,
    ]);

    $fragmentRegistry = new RenderHookFragmentRegistry;
    app()->instance(RenderHookFragmentRegistry::class, $fragmentRegistry);
    $renderHookRegistry = new RenderHookRegistry;
    app()->instance(RenderHookRegistry::class, $renderHookRegistry);
    $renderHookRegistry->contribute(RenderHookContributionData::extension(
        location: RenderHookLocation::BodyEnd,
        extension: new class implements RenderHookExtensionInterface
        {
            public function render(RenderHookContext $context): string
            {
                return '<aside>' . e((string) request()->headers->get('X-Test-Region')) . '</aside>';
            }
        },
        owner: 'vendor/request-fragment-404',
        key: 'request-state',
        cacheSafe: false,
        fragment: true,
    ));

    $url = 'https://example.test/missing-fragment';
    $firstRequest = Request::create($url, Symfony\Component\HttpFoundation\Request::METHOD_GET);
    $firstRequest->headers->set('X-Test-Region', 'uk');

    app()->instance('request', $firstRequest);

    $firstResponse = resolve(HtmlCacheMiddleware::class)->handle(
        $firstRequest,
        fn (): Response => response(
            '<main>shared shell' . $renderHookRegistry->renderAll(RenderHookLocation::BodyEnd) . '</main>',
            404,
            ['Content-Type' => 'text/html'],
        ),
    );

    capell_expect($firstResponse->getStatusCode())->toBe(404)
        ->and($firstResponse->getContent())->toContain('<aside>uk</aside>')
        ->and(Storage::disk('page_cache')->get('https.example.test/missing-fragment.404.html'))->toBe('<main>shared shell</main>')
        ->and(Storage::disk('page_cache')->exists('https.example.test/missing-fragment.404.html.fragments.json'))->toBeTrue();

    $secondRequest = Request::create($url, Symfony\Component\HttpFoundation\Request::METHOD_GET);
    $secondRequest->headers->set('X-Test-Region', 'outside');

    app()->instance('request', $secondRequest);

    $secondResponse = resolve(HtmlCacheMiddleware::class)->handle(
        $secondRequest,
        fn (): Response => throw new RuntimeException('fragment cache hit unexpectedly reached the origin'),
    );

    capell_expect($secondResponse->getStatusCode())->toBe(404)
        ->and($secondResponse->getContent())->toContain('<aside>outside</aside>')
        ->and($secondResponse->getContent())->not->toContain('CAPELL_FRAGMENT_')
        ->and((string) $secondResponse->headers->get('Cache-Control'))->toContain('private')
        ->toContain('no-store');
});

it('can bypass cache reads for internal stale refresh requests while still allowing writes', function (): void {
    Storage::fake('page_cache');
    $siteDomain = SiteDomain::factory()->create([
        'scheme' => 'https',
        'domain' => 'example.test',
        'path' => null,
    ]);
    $request = Request::create('https://example.test/missing', Symfony\Component\HttpFoundation\Request::METHOD_GET);
    $request->attributes->set(HtmlCacheMiddleware::BYPASS_CACHE_READ_ATTRIBUTE, true);

    app()->instance('request', $request);
    resolve(PageCache::class)->cache($this->beginCacheRender($request), response('old cached html', 200, ['Content-Type' => 'text/html']));

    $response = resolve(HtmlCacheMiddleware::class)->handle(
        $request,
        fn (): Response => response('fresh missing html', 404, ['Content-Type' => 'text/html']),
    );

    capell_expect($response->getStatusCode())->toBe(404)
        ->and($response->getContent())->toBe('fresh missing html')
        ->and($response->headers->get('X-Frontend-Cache'))->toBe('MISS')
        ->and(Storage::disk('page_cache')->exists('https.example.test/missing.404.html'))->toBeTrue();
});

it('strips configured cookies from anonymous cache hits', function (): void {
    Storage::fake('page_cache');
    config()->set('session.cookie', 'capell_session');
    $siteDomain = SiteDomain::factory()->create([
        'scheme' => 'https',
        'domain' => 'example.test',
        'path' => null,
    ]);
    $request = Request::create('https://example.test/about', Symfony\Component\HttpFoundation\Request::METHOD_GET);
    app()->instance('request', $request);
    resolve(PageCache::class)->cache($this->beginCacheRender($request), response('cached html', 200, ['Content-Type' => 'text/html']));
    $cachedModelUrl = CachedModelUrl::query()->create([
        'url' => 'https://example.test/about',
        'url_hash' => CachedModelUrl::hashUrl('https://example.test/about'),
        'path' => '/about',
        'site_id' => $siteDomain->site_id,
        'site_domain_id' => $siteDomain->getKey(),
        'language_id' => $siteDomain->language_id,
        'cacheable_type' => SiteDomain::class,
        'cacheable_id' => $siteDomain->getKey(),
        'cached_at' => now(),
        'last_seen_at' => now(),
    ]);

    $response = resolve(HtmlCacheMiddleware::class)->handle(
        $request,
        function (): Response {
            $response = response('fresh html', 200, ['Content-Type' => 'text/html']);
            $response->headers->setCookie(new Cookie('capell_session', 'new-session'));

            return $response;
        },
    );

    capell_expect($response->getContent())->toBe('cached html')
        ->and($response->headers->getCookies())->toBe([])
        ->and($cachedModelUrl->refresh()->hit_count)->toBe(1)
        ->and($cachedModelUrl->bytes_served)->toBe(strlen('cached html'))
        ->and($cachedModelUrl->last_hit_at)->not->toBeNull();
});

it('keeps anonymous cache-hit middleware decisions inside a small query budget', function (): void {
    Storage::fake('page_cache');
    $siteDomain = SiteDomain::factory()->create([
        'scheme' => 'https',
        'domain' => 'example.test',
        'path' => null,
    ]);
    $request = Request::create('https://example.test/budget', Symfony\Component\HttpFoundation\Request::METHOD_GET);
    app()->instance('request', $request);
    resolve(PageCache::class)->cache($this->beginCacheRender($request), response('cached budget html', 200, ['Content-Type' => 'text/html']));
    $cachedModelUrl = CachedModelUrl::query()->create([
        'url' => 'https://example.test/budget',
        'url_hash' => CachedModelUrl::hashUrl('https://example.test/budget'),
        'path' => '/budget',
        'site_id' => $siteDomain->site_id,
        'site_domain_id' => $siteDomain->getKey(),
        'language_id' => $siteDomain->language_id,
        'cacheable_type' => SiteDomain::class,
        'cacheable_id' => $siteDomain->getKey(),
        'cached_at' => now(),
        'last_seen_at' => now(),
    ]);

    DB::enableQueryLog();
    DB::flushQueryLog();

    $response = resolve(HtmlCacheMiddleware::class)->handle(
        $request,
        fn (): Response => response('fresh budget html', 200, ['Content-Type' => 'text/html']),
    );

    $queryCount = count(DB::getQueryLog());

    capell_expect($response->getContent())->toBe('cached budget html')
        ->and($response->headers->get('X-Frontend-Cache'))->toBe('HIT')
        ->and($cachedModelUrl->refresh()->hit_count)->toBe(1)
        ->and($queryCount)->toBeLessThanOrEqual(5);
});

it('serves stale cached html until the queued origin refresh runs', function (): void {
    Storage::fake('page_cache');
    Queue::fake([RefreshOriginStaleCachedUrlJob::class]);
    config()->set('capell-html-cache.origin_stale_while_revalidate.enabled', true);
    config()->set('capell-html-cache.origin_stale_while_revalidate.connection', 'database');

    $siteDomain = SiteDomain::factory()->create([
        'scheme' => 'https',
        'domain' => 'example.test',
        'path' => null,
    ]);
    $page = Page::factory()
        ->recycle($siteDomain->site)
        ->withTranslations()
        ->create();
    $url = 'https://example.test/stale';
    $cachePath = resolve(HtmlCachePathResolver::class)->pathForUrl('/stale', $siteDomain);

    bindHtmlCacheFrontendContext($page);
    Storage::disk('page_cache')->put($cachePath, 'old cached html');
    Route::get('/stale', fn (): Response => response('fresh cached html', 200, ['Content-Type' => 'text/html']))->middleware(HtmlCacheMiddleware::class);

    $staleCachedUrl = StaleCachedUrl::query()->create([
        'url' => $url,
        'url_hash' => CachedModelUrl::hashUrl($url),
        'path' => '/stale',
        'stale_key' => StaleCachedUrl::staleKey(CachedModelUrl::hashUrl($url), $siteDomain->site_id, $siteDomain->getKey(), '/stale'),
        'site_id' => $siteDomain->site_id,
        'site_domain_id' => $siteDomain->getKey(),
        'language_id' => $siteDomain->language_id,
        'cache_path' => $cachePath,
        'error_cache_path' => resolve(HtmlCachePathResolver::class)->pathForUrl('/stale', $siteDomain, error: true),
        'reason' => 'test',
        'status' => StaleCachedUrl::STATUS_PENDING,
    ]);

    $request = Request::create($url, Symfony\Component\HttpFoundation\Request::METHOD_GET);
    app()->instance('request', $request);

    $response = resolve(HtmlCacheMiddleware::class)->handle(
        $request,
        fn (): Response => response('uncached fallback', 200, ['Content-Type' => 'text/html']),
    );

    capell_expect($response->getContent())->toBe('old cached html')
        ->and($staleCachedUrl->refresh()->status)->toBe(StaleCachedUrl::STATUS_PENDING)
        ->and(Storage::disk('page_cache')->get($cachePath))->toBe('old cached html');
    Queue::assertPushed(RefreshOriginStaleCachedUrlJob::class, 1);
    new RefreshOriginStaleCachedUrlJob($url)->handle();

    capell_expect($response->getContent())->toBe('old cached html')
        ->and($staleCachedUrl->refresh()->last_error)->toBeNull()
        ->and($staleCachedUrl->status)->toBe(StaleCachedUrl::STATUS_PROCESSED)
        ->and($staleCachedUrl->processed_at)->not->toBeNull()
        ->and(Storage::disk('page_cache')->get($cachePath))->toBe('fresh cached html');
});

it('wraps web middleware before stripping cacheable response cookies', function (): void {
    $middleware = resolve(FrontendRouteMiddlewareRegistry::class)->all();

    $noSessionCookiesPosition = array_search('frontend.no_session_cookies_on_cache', $middleware, true);
    $frontendCachePosition = array_search('frontend.cache', $middleware, true);
    $webPosition = array_search('web', $middleware, true);

    expect($noSessionCookiesPosition)->toBeInt();
    expect($frontendCachePosition)->toBeInt();
    expect($webPosition)->toBeInt();

    assert(is_int($noSessionCookiesPosition));
    assert(is_int($frontendCachePosition));
    assert(is_int($webPosition));

    capell_expect($noSessionCookiesPosition)
        ->toBeLessThan($webPosition)
        ->and($frontendCachePosition)
        ->toBeGreaterThan($webPosition);
});

it('omits Vary when no cache variance is configured', function (): void {
    Storage::fake('page_cache');
    config()->set('capell-html-cache.cache_vary_headers', []);
    $request = Request::create('https://example.test/pricing');
    app()->instance('request', $request);

    $response = resolve(HtmlCacheMiddleware::class)->handle(
        $request,
        fn (): Response => response('<main>Pricing</main>', 200, ['Content-Type' => 'text/html']),
    );

    expect($response->headers->has('Vary'))->toBeFalse()
        ->and($response->headers->hasCacheControlDirective('public'))->toBeTrue()
        ->and(resolve(PageCache::class)->shouldCachePage($request, $response))->toBeTrue();
});

it("caps a route's own public stale-while-revalidate when no edge purge is ready", function (): void {
    Storage::fake('page_cache');
    config()->set('capell-html-cache.http_cache.unpurged_stale_while_revalidate', 60);
    // With the page cache off the route's own header is what the CDN receives.
    config()->set('capell-html-cache.enabled', false);
    SiteDomain::factory()->create(['scheme' => 'https', 'domain' => 'example.test', 'path' => null]);
    $request = Request::create('https://example.test/about', Symfony\Component\HttpFoundation\Request::METHOD_GET);
    app()->instance('request', $request);

    // Without a purger nothing removes a withdrawn page from shared caches, so the route's day of staleness must shrink.
    $response = resolve(HtmlCacheMiddleware::class)->handle(
        $request,
        fn (): Response => response('route html', 200, [
            'Content-Type' => 'text/html',
            'Cache-Control' => 'public, s-maxage=300, stale-while-revalidate=86400',
        ]),
    );

    capell_expect($response->headers->getCacheControlDirective('stale-while-revalidate'))->toBe('60')
        ->and($response->headers->getCacheControlDirective('public'))->toBeTrue()
        ->and($response->headers->getCacheControlDirective('s-maxage'))->toBe('300');
});

it('keeps a signed-in render private when a custom cache-bypass binding skips the cache', function (): void {
    Storage::fake('page_cache');
    SiteDomain::factory()->create(['scheme' => 'https', 'domain' => 'example.test', 'path' => null]);
    app()->instance(CacheBypassResolver::class, new class implements CacheBypassResolver
    {
        public function shouldBypass(): bool
        {
            return true;
        }
    });
    $request = Request::create('https://example.test/about', Symfony\Component\HttpFoundation\Request::METHOD_GET);
    $request->cookies->set('remember_web_59ba36addc2b2f9401580f014c7f58ea4e30989d', 'remembered');

    app()->instance('request', $request);
    $request->setUserResolver(fn (): User => User::factory()->create());

    $response = resolve(HtmlCacheMiddleware::class)->handle(
        $request,
        fn (): Response => response('signed-in html', 200, [
            'Content-Type' => 'text/html',
            'Cache-Control' => 'public, max-age=300, s-maxage=300',
        ]),
    );

    capell_expect((string) $response->headers->get('Cache-Control'))->toContain('private', 'no-store')
        ->not->toContain('public');
});
