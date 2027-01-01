<?php

declare(strict_types=1);

use Capell\Admin\Contracts\Cache\StaticSiteGenerationDispatcher;
use Capell\Admin\Filament\Pages\SiteHealthPage;
use Capell\Core\Actions\VisitUrlAction;
use Capell\Core\Events\UrlVisitFailed;
use Capell\Core\Exceptions\UrlVisitFailedException;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Models\Theme;
use Capell\Core\Octane\Resettable;
use Capell\Core\Support\PublicRead\PublicArtefactPermit;
use Capell\Frontend\Actions\AssertPublicHtmlContainsNoAuthoringSurfaceAction;
use Capell\Frontend\Contracts\CacheBypassResolver;
use Capell\Frontend\Contracts\HtmlMinifier;
use Capell\HtmlCache\Actions\DeletePageCacheAction;
use Capell\HtmlCache\Actions\GenerateStaticSiteAction;
use Capell\HtmlCache\Actions\GenerateStaticSitesAction;
use Capell\HtmlCache\Actions\NotifyClearCachedPagesAction;
use Capell\HtmlCache\Actions\QueueMaintenancePageGenerationAction;
use Capell\HtmlCache\Actions\RecordCachedModelUrlsAction;
use Capell\HtmlCache\Console\Commands\ClearHtmlCacheCommand;
use Capell\HtmlCache\Console\Commands\StaticSiteCommand;
use Capell\HtmlCache\Filament\Components\Tables\Columns\PageCachedIconColumn;
use Capell\HtmlCache\Filament\Concerns\HasPageCacheNotification;
use Capell\HtmlCache\Filament\Extenders\PageCachePageTableExtender;
use Capell\HtmlCache\Filament\Extenders\Site\MaintenanceSiteHeaderActionExtender;
use Capell\HtmlCache\Filament\Pages\MaintenanceCachePage;
use Capell\HtmlCache\Health\HtmlCacheHealthCheck;
use Capell\HtmlCache\Http\Middleware\EnsureModelEventsRegistered;
use Capell\HtmlCache\Http\Middleware\HtmlCacheMiddleware;
use Capell\HtmlCache\Http\Middleware\PreventSessionCookieOnCacheableRequests;
use Capell\HtmlCache\Jobs\GenerateMaintenancePagesJob;
use Capell\HtmlCache\Livewire\SiteHealthCacheMap;
use Capell\HtmlCache\Models\CachedModelUrl;
use Capell\HtmlCache\Models\HtmlCacheGenerationRun;
use Capell\HtmlCache\Observers\HtmlCacheModelInvalidationObserver;
use Capell\HtmlCache\Support\Admin\HtmlCacheAdminCacheCleaner;
use Capell\HtmlCache\Support\Admin\HtmlCacheSiteHealthReportExtender;
use Capell\HtmlCache\Support\Admin\HtmlCacheStaticSiteGenerationDispatcher;
use Capell\HtmlCache\Support\Admin\MaintenanceAdminTool;
use Capell\HtmlCache\Support\Cache\HtmlCachePublicationGuard;
use Capell\HtmlCache\Support\Cache\HtmlCacheStore;
use Capell\HtmlCache\Support\Cache\HtmlFrontendOutputCacheInvalidator;
use Capell\HtmlCache\Support\Cache\PageCache;
use Capell\HtmlCache\Support\Maintenance\HtmlCacheStaticMaintenancePageStore;
use Capell\HtmlCache\Support\ModelServing\ModelEventRegistrar;
use Capell\HtmlCache\Support\ModelServing\RetrievedModelStore;
use Capell\HtmlCache\Support\StaticSite\StaticSiteExtensionRegistry;
use Capell\HtmlCache\Support\StaticSite\StaticSiteGenerator;
use Capell\HtmlCache\Tests\HtmlCacheTestCase;
use Capell\HtmlCache\Tests\Support\PublishesHtmlCacheArtefacts;
use Capell\HtmlCache\Tests\Support\PublishesStaticPages;
use Capell\Tests\Fixtures\Models\User as CapellUser;
use Capell\Tests\Support\Filament\AdminSurfaceAssertions;
use Filament\Notifications\Notification;
use Filament\Tables\Filters\TernaryFilter;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Filesystem\Filesystem as FilesystemContract;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Filesystem\FilesystemManager;
use Illuminate\Foundation\Auth\User;
use Illuminate\Http\Request;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;

uses(HtmlCacheTestCase::class);

/**
 * @param  SupportCollection<int, int>  $assignedSiteIds
 */
function htmlCacheMaintenanceUser(SupportCollection $assignedSiteIds, bool $canManageMaintenance = true, bool $isGlobalAdmin = false): User
{
    $user = new class extends User
    {
        /** @use HasFactory<Factory<static>> */
        use HasFactory;

        /** @var SupportCollection<int, int> */
        public SupportCollection $assignedSiteIds;

        public bool $canManageMaintenance = true;

        public bool $globalAdmin = false;

        protected $table = 'users';

        public function hasPermissionTo(mixed $permission): bool
        {
            return $this->canManageMaintenance;
        }

        // Preparing a site for the first time makes its maintenance page, which is a live page.
        public function checkPermissionTo(string $permission): bool
        {
            return $this->canManageMaintenance;
        }

        public function hasRole(mixed $roles): bool
        {
            return false;
        }

        /** @return SupportCollection<int, int> */
        public function getAssignedSiteIds(): SupportCollection
        {
            return $this->assignedSiteIds;
        }

        public function isGlobalAdmin(): bool
        {
            return $this->globalAdmin;
        }
    };

    $user->forceFill([
        'name' => 'Maintenance User',
        'email' => fake()->unique()->safeEmail(),
        'password' => bcrypt('password'),
    ]);
    $user->assignedSiteIds = $assignedSiteIds;
    $user->canManageMaintenance = $canManageMaintenance;
    $user->globalAdmin = $isGlobalAdmin;
    $user->save();

    return $user;
}

function htmlCacheResidualCoverageSiteDomain(string $domain = 'example.test'): SiteDomain
{
    Model::setConnectionResolver(resolve(ConnectionResolverInterface::class));

    // An install has one default language, and the database refuses a second one, so every call shares it.
    $language = Language::query()->firstOrCreate(['code' => 'en'], [
        'name' => 'English',
        'default' => true,
        'status' => true,
    ]);
    $siteBlueprint = Blueprint::query()->forceCreate([
        'name' => 'Site',
        'type' => 'site',
        'key' => 'html-cache-site-' . $domain,
        'default' => true,
        'status' => true,
    ]);
    $themeBlueprint = Blueprint::query()->forceCreate([
        'name' => 'Theme',
        'type' => 'theme',
        'key' => 'html-cache-theme-' . $domain,
        'default' => true,
        'status' => true,
    ]);
    $theme = Theme::query()->forceCreate([
        'name' => 'Test Theme',
        'blueprint_id' => $themeBlueprint->id,
        'key' => 'html-cache-theme-' . $domain,
        'default' => true,
        'status' => true,
    ]);
    $site = Site::query()->forceCreate([
        'name' => 'Test Site',
        'blueprint_id' => $siteBlueprint->id,
        'theme_id' => $theme->id,
        'language_id' => $language->id,
        'default' => true,
        'status' => true,
    ]);

    return SiteDomain::query()->forceCreate([
        'site_id' => $site->id,
        'language_id' => $language->id,
        'domain' => $domain,
        'scheme' => 'https',
        'path' => null,
        'default' => true,
        'status' => true,
    ]);
}

function htmlCacheResidualCoveragePage(SiteDomain $siteDomain): Page
{
    Model::setConnectionResolver(resolve(ConnectionResolverInterface::class));

    $pageBlueprint = Blueprint::query()->forceCreate([
        'name' => 'Page',
        'type' => 'page',
        'key' => 'html-cache-page-' . $siteDomain->id,
        'default' => true,
        'status' => true,
    ]);
    $layout = Layout::query()->forceCreate([
        'name' => 'Default',
        'key' => 'html-cache-layout-' . $siteDomain->id,
        'site_id' => $siteDomain->site_id,
        'default' => true,
        'status' => true,
    ]);

    return Page::query()->forceCreate([
        'uuid' => (string) Str::uuid(),
        'name' => 'Cached Page',
        'blueprint_id' => $pageBlueprint->id,
        'layout_id' => $layout->id,
        'site_id' => $siteDomain->site_id,
    ]);
}

it('tracks static site extension handlers and rejects sites without domains', function (): void {
    $registry = resolve(StaticSiteExtensionRegistry::class);
    $registry->clear();

    $registry->register('feed', function (Site $site, SiteDomain $siteDomain, Closure $visit): void {
        expect($site->exists)->toBeTrue()
            ->and($siteDomain->exists)->toBeTrue();

        $visit('/feed.xml');
    });

    $siteDomain = htmlCacheResidualCoverageSiteDomain();
    $site = $siteDomain->site;
    $visited = [];

    foreach ($registry->all() as $handler) {
        $handler($site, $siteDomain, function (string $url) use (&$visited): void {
            $visited[] = $url;
        });
    }

    expect($registry->has('feed'))->toBeTrue()
        ->and($visited)->toBe(['/feed.xml']);

    $registry->clear();

    $orphanSite = Site::query()->forceCreate([
        'name' => 'No Domain Site',
        'blueprint_id' => $site->getAttribute('blueprint_id'),
        'theme_id' => $site->getAttribute('theme_id'),
        'language_id' => $site->getAttribute('language_id'),
        'status' => true,
    ]);

    expect(function () use ($orphanSite): void {
        new StaticSiteGenerator($orphanSite)->process();
    })
        ->toThrow(RuntimeException::class, 'No site domains found for static HTML generation.');

    expect($registry->has('feed'))->toBeFalse();
});

it('records a failed static generation run when generation fails', function (): void {
    $siteWithDomain = htmlCacheResidualCoverageSiteDomain('cache-counter.test')->site;
    $site = Site::query()->forceCreate([
        'name' => 'Cache Counter Site',
        'blueprint_id' => $siteWithDomain->getAttribute('blueprint_id'),
        'theme_id' => $siteWithDomain->getAttribute('theme_id'),
        'language_id' => $siteWithDomain->getAttribute('language_id'),
        'status' => true,
    ]);

    $run = HtmlCacheGenerationRun::query()->create([
        'status' => HtmlCacheGenerationRun::STATUS_RUNNING,
        'total_sites' => 1,
        'started_at' => now(),
    ]);

    expect(function () use ($site, $run): void {
        GenerateStaticSiteAction::run($site, $run->id);
    })
        ->toThrow(RuntimeException::class, 'No site domains found for static HTML generation.');

    $run->refresh();

    expect($run->status)->toBe(HtmlCacheGenerationRun::STATUS_FAILED)
        ->and($run->failed_sites)->toBe(1)
        ->and($run->finished_at)->not->toBeNull();
});

it('visits static urls internally with host and port server headers', function (): void {
    $requests = [];
    $kernel = Mockery::mock(HttpKernel::class);
    $kernel->shouldReceive('handle')
        ->twice()
        ->with(Mockery::on(function (Request $request) use (&$requests): bool {
            $requests[] = [
                'uri' => $request->getRequestUri(),
                'host' => $request->headers->get('host'),
                'https' => $request->server->get('HTTPS'),
            ];

            return true;
        }))
        ->andReturn(new Response('', Response::HTTP_OK), new Response('', Response::HTTP_OK));
    $kernel->shouldReceive('terminate')->twice();

    app()->instance(HttpKernel::class, $kernel);

    generateResidualStaticUrls(['https://example.test/docs?preview=1', 'http://example.test:8080/path']);

    expect($requests)->toBe([
        ['uri' => '/docs?preview=1', 'host' => 'example.test', 'https' => 'on'],
        ['uri' => '/path', 'host' => 'example.test:8080', 'https' => 'off'],
    ]);
});

it('fails internal static generation when a public URL does not render successfully', function (int $status): void {
    $kernel = Mockery::mock(HttpKernel::class);
    $kernel->shouldReceive('handle')
        ->once()
        ->andReturn(new Response('Unusable page', $status));
    $kernel->shouldReceive('terminate')->once();

    app()->instance(HttpKernel::class, $kernel);

    expect(function (): void {
        generateResidualStaticUrls(['https://example.test/unusable-page']);
    })->toThrow(
        RuntimeException::class,
        "Static generation request [https://example.test/unusable-page] returned HTTP {$status}.",
    );
})->with([
    'redirect' => Response::HTTP_FOUND,
    'server error' => Response::HTTP_INTERNAL_SERVER_ERROR,
]);

it('rejects invalid extension static urls instead of dispatching them', function (): void {
    $kernel = Mockery::mock(HttpKernel::class);
    $kernel->shouldNotReceive('handle');

    app()->instance(HttpKernel::class, $kernel);

    expect(function (): void {
        generateResidualStaticUrls(['javascript:alert(1)']);
    })->toThrow(UrlVisitFailedException::class);
});

it('notifies or clears cached page urls for changed models', function (): void {
    Storage::fake('page_cache');
    $siteDomain = htmlCacheResidualCoverageSiteDomain('notify.test');
    $page = htmlCacheResidualCoveragePage($siteDomain);
    $cachePath = 'https.notify.test/one.html';
    Storage::disk('page_cache')->put($cachePath, 'cached page');
    CachedModelUrl::query()->create([
        'url' => 'https://notify.test/one',
        'url_hash' => CachedModelUrl::hashUrl('https://notify.test/one'),
        'path' => '/one',
        'site_domain_id' => $siteDomain->getKey(),
        'cacheable_type' => $page->getMorphClass(),
        'cacheable_id' => $page->getKey(),
    ]);

    config(['capell-admin.auto_clear_cache' => true]);

    NotifyClearCachedPagesAction::run(collect([$page, 'ignored']));

    expect(CachedModelUrl::query()->where('cacheable_id', $page->getKey())->exists())->toBeFalse()
        ->and(Storage::disk('page_cache')->exists($cachePath))->toBeFalse();
});

it('sends a clear-cache notification when automatic cache clearing is disabled', function (): void {
    $page = htmlCacheResidualCoveragePage(htmlCacheResidualCoverageSiteDomain('notify-manual.test'));
    CachedModelUrl::query()->create([
        'url' => 'https://notify-manual.test/one',
        'url_hash' => CachedModelUrl::hashUrl('https://notify-manual.test/one'),
        'path' => '/one',
        'cacheable_type' => $page->getMorphClass(),
        'cacheable_id' => $page->getKey(),
    ]);

    config(['capell-admin.auto_clear_cache' => false]);
    $globalAdmin = CapellUser::factory()->create();
    $globalAdmin->assignRole('super_admin');

    test()->actingAs($globalAdmin);

    NotifyClearCachedPagesAction::run(collect([$page]));

    expect(CachedModelUrl::query()->where('cacheable_id', $page->getKey())->exists())->toBeTrue();
    Notification::assertNotified(trans_choice('capell-admin::notification.detected_cached_pages', 1, ['count' => 1]));
});

it('resolves cached page rows for page urls and pageable records', function (): void {
    $siteDomain = htmlCacheResidualCoverageSiteDomain('cached-page.test');
    $page = htmlCacheResidualCoveragePage($siteDomain);
    $pageUrl = PageUrl::query()->forceCreate([
        'site_id' => $siteDomain->site_id,
        'language_id' => $siteDomain->language_id,
        'pageable_type' => $page->getMorphClass(),
        'pageable_id' => $page->getKey(),
        'url' => '/cached-page',
        'status' => true,
    ]);
    $pageUrl->setRelation('siteDomain', $siteDomain);

    $page->setRelation('pageUrls', collect([$pageUrl]));

    $cachedModelUrl = CachedModelUrl::query()->create([
        'url' => $pageUrl->full_url,
        'url_hash' => CachedModelUrl::hashUrl($pageUrl->full_url),
        'path' => '/cached-page',
        'site_domain_id' => $siteDomain->id,
        'site_id' => $siteDomain->site_id,
        'language_id' => $siteDomain->language_id,
        'cacheable_type' => $page->getMorphClass(),
        'cacheable_id' => $page->getKey(),
        'last_seen_at' => now(),
    ]);

    $column = PageCachedIconColumn::make('cached')->table(AdminSurfaceAssertions::table());
    $urlState = $column->record($pageUrl)->getState();
    $pageState = $column->record($page)->getState();
    throw_unless($urlState instanceof CachedModelUrl && $pageState instanceof CachedModelUrl, RuntimeException::class);

    expect($urlState->is($cachedModelUrl))->toBeTrue()
        ->and($pageState->is($cachedModelUrl))->toBeTrue()
        ->and(HtmlCacheHealthCheck::compatibleCapellApiVersion())->toBe('^1.0');
});

it('runs html cache console commands against static site and file cache paths', function (): void {
    $siteDomain = htmlCacheResidualCoverageSiteDomain('command.test');
    $cachePath = storage_path('framework/testing-page-cache');
    $pageCache = new PageCache(new Filesystem)->setCachePath($cachePath);

    app()->instance(PageCache::class, $pageCache);
    config(['capell-html-cache.static_generation.internal_requests' => false]);

    $this->artisan(StaticSiteCommand::class, [
        '--site' => $siteDomain->site_id,
        '--internal' => true,
        '--refresh' => true,
    ])->assertSuccessful();

    File::ensureDirectoryExists($cachePath);
    File::ensureDirectoryExists($cachePath . '/folder');
    File::put($cachePath . '/one.html', 'cached');
    File::put($cachePath . '/folder/two.html', 'cached');

    $this->artisan(ClearHtmlCacheCommand::class, ['slug' => 'one'])->assertSuccessful();
    $this->artisan(ClearHtmlCacheCommand::class, ['slug' => 'folder', '--recursive' => true])->assertSuccessful();

    expect(File::exists($cachePath . '/one.html'))->toBeFalse()
        ->and(File::exists($cachePath . '/folder/two.html'))->toBeFalse();
});

it('marks internal static generation kernel requests as synthetic html cache renders', function (): void {
    $registry = resolve(StaticSiteExtensionRegistry::class);
    $registry->clear();

    $siteDomain = htmlCacheResidualCoverageSiteDomain('internal-static.test');
    $syntheticRender = null;

    Route::get('/generated', function (Request $request) use (&$syntheticRender): Response {
        $syntheticRender = $request->attributes->get(HtmlCacheMiddleware::SYNTHETIC_RENDER_ATTRIBUTE);

        return new Response('generated');
    });

    $registry->register('synthetic-test', function (Site $site, SiteDomain $siteDomain, Closure $visit): void {
        $visit('https://internal-static.test/generated');
    });

    config(['capell-html-cache.static_generation.internal_requests' => true]);

    try {
        new StaticSiteGenerator($siteDomain->site)->process();
    } finally {
        $registry->clear();
    }

    expect($syntheticRender)->toBeTrue();
});

it('names the page a static generation visit belongs to so a failed visit can be recorded against it', function (): void {
    resolve(StaticSiteExtensionRegistry::class)->clear();
    $siteDomain = htmlCacheResidualCoverageSiteDomain('page-visit.test');
    $page = htmlCacheResidualCoveragePage($siteDomain);
    $pageUrl = PageUrl::factory()->page($page)->site($siteDomain->site)->language($siteDomain->language)->create(['url' => '/about']);
    $visited = [];
    config(['capell-html-cache.static_generation.internal_requests' => false]);

    VisitUrlAction::mock()
        ->shouldReceive('handle')
        ->andReturnUsing(function (string $url, ?int $pageId = null) use (&$visited): void {
            $visited[$url] = $pageId;
        });

    try {
        new StaticSiteGenerator($siteDomain->site)->process();
    } catch (RuntimeException) {
        // No response was observed because the visit is mocked; only the page context matters here.
    }

    expect($visited)->toHaveKey($pageUrl->fresh()->full_url)
        ->and($visited[$pageUrl->fresh()->full_url])->toBe($page->getKey());
});

it('reports an internally generated page that fails, naming the page', function (): void {
    resolve(StaticSiteExtensionRegistry::class)->clear();
    $siteDomain = htmlCacheResidualCoverageSiteDomain('internal-gone.test');
    $page = htmlCacheResidualCoveragePage($siteDomain);
    $pageUrl = PageUrl::factory()->page($page)->site($siteDomain->site)->language($siteDomain->language)->create(['url' => '/gone']);
    config(['capell-html-cache.static_generation.internal_requests' => true]);
    Route::get('/gone', fn (): Response => new Response('missing', Response::HTTP_NOT_FOUND));
    Event::fake([UrlVisitFailed::class]);

    expect(fn () => new StaticSiteGenerator($siteDomain->site)->process())->toThrow(RuntimeException::class);

    Event::assertDispatched(UrlVisitFailed::class, static fn (UrlVisitFailed $event): bool => $event->url === $pageUrl->fresh()->full_url
        && $event->statusCode === Response::HTTP_NOT_FOUND
        && $event->pageId === $page->getKey());
});

it('does not report an internally generated redirect as a broken link', function (): void {
    resolve(StaticSiteExtensionRegistry::class)->clear();
    $siteDomain = htmlCacheResidualCoverageSiteDomain('internal-moved.test');
    $page = htmlCacheResidualCoveragePage($siteDomain);
    PageUrl::factory()->page($page)->site($siteDomain->site)->language($siteDomain->language)->create(['url' => '/moved']);
    config(['capell-html-cache.static_generation.internal_requests' => true]);
    Route::get('/moved', fn (): Response => new Response('', Response::HTTP_FOUND, ['Location' => '/elsewhere']));
    Event::fake([UrlVisitFailed::class]);

    expect(fn () => new StaticSiteGenerator($siteDomain->site)->process())->toThrow(RuntimeException::class);

    Event::assertNotDispatched(UrlVisitFailed::class);
});

it('strips session cookies only from public cacheable responses', function (): void {
    config(['session.cookie' => 'capell_session']);

    $middleware = new PreventSessionCookieOnCacheableRequests;
    $request = Request::create('/cached', Symfony\Component\HttpFoundation\Request::METHOD_GET);
    $response = new Response('ok', Response::HTTP_OK, ['Cache-Control' => 'public, max-age=60']);
    $response->headers->setCookie(new Cookie('capell_session', 'secret'));
    $response->headers->setCookie(new Cookie('XSRF-TOKEN', 'token'));
    $response->headers->setCookie(new Cookie('keep_me', 'value'));

    $handled = $middleware->handle($request, fn (Request $nextRequest): Response => $response);

    expect(collect($handled->headers->getCookies())->map->getName()->all())->toBe(['keep_me']);

    $privateResponse = new Response('ok', Response::HTTP_OK, ['Cache-Control' => 'private']);
    $privateResponse->headers->setCookie(new Cookie('capell_session', 'secret'));

    $handledPrivate = $middleware->handle(
        Request::create('/cached', Symfony\Component\HttpFoundation\Request::METHOD_GET),
        fn (Request $nextRequest): Response => $privateResponse,
    );

    expect(collect($handledPrivate->headers->getCookies())->map->getName()->all())->toBe(['capell_session']);
});

it('tracks retrieved models recursively and flushes them from middleware', function (): void {
    $siteDomain = htmlCacheResidualCoverageSiteDomain('retrieved.test');
    $page = htmlCacheResidualCoveragePage($siteDomain);
    $page->setRelation('site', $siteDomain->site);

    $store = new RetrievedModelStore;
    $store->track($page);
    $store->trackByClass($siteDomain->site, Site::class);

    expect($store->tracked($page->getMorphClass()))->toBe(1)
        ->and($store->tracked($siteDomain->site->getMorphClass()))->toBe(1);

    $store->flushToUrl('');

    expect($store->tracked($page->getMorphClass()))->toBe(0);

    app()->instance(RetrievedModelStore::class, new RetrievedModelStore);

    $response = resolve(EnsureModelEventsRegistered::class)->handle(
        Request::create('https://retrieved.test/page', Symfony\Component\HttpFoundation\Request::METHOD_GET),
        fn (Request $request): Response => new Response('ok'),
    );

    expect($response->getContent())->toBe('ok');
});

it('flushes retrieved models through sync and async registration modes', function (): void {
    $siteDomain = htmlCacheResidualCoverageSiteDomain('retrieved-modes.test');
    $page = htmlCacheResidualCoveragePage($siteDomain);
    $page->setRelation('site', $siteDomain->site);
    // Recorded without a request, so by time: for five seconds after a save, a page that shows the record is not kept.
    $this->travel(10)->seconds();
    $page->setRelation('related', collect([$siteDomain]));

    config(['capell-html-cache.model_event_registration_mode' => 'sync']);

    $syncStore = new RetrievedModelStore;
    $syncStore->track($page);
    $syncStore->flushToUrl('https://retrieved-modes.test/page');

    expect($syncStore->tracked($page->getMorphClass()))->toBe(0)
        ->and(CachedModelUrl::query()->where('url', 'https://retrieved-modes.test/page')->exists())->toBeTrue();

    Queue::fake();
    config(['capell-html-cache.model_event_registration_mode' => 'async']);

    $asyncStore = new RetrievedModelStore;
    $asyncStore->track($page);
    $asyncStore->flushToUrl('https://retrieved-modes.test/async');

    expect($asyncStore->tracked($page->getMorphClass()))->toBe(0);

    config(['capell-html-cache.model_event_registration_mode' => null]);

    $deferredStore = new RetrievedModelStore;
    $deferredStore->track($page);
    $deferredStore->flushToUrl('https://retrieved-modes.test/deferred');

    expect($deferredStore->tracked($page->getMorphClass()))->toBe(0);
});

it('records synthetic render model urls synchronously without queueing registration jobs', function (): void {
    $siteDomain = htmlCacheResidualCoverageSiteDomain('synthetic-render.test');
    $page = htmlCacheResidualCoveragePage($siteDomain);
    $page->setRelation('site', $siteDomain->site);
    // Recorded without a request, so by time: for five seconds after a save, a page that shows the record is not kept.
    $this->travel(10)->seconds();

    $request = Request::create('https://synthetic-render.test/page', Symfony\Component\HttpFoundation\Request::METHOD_GET);
    $request->attributes->set(HtmlCacheMiddleware::SYNTHETIC_RENDER_ATTRIBUTE, true);

    app()->instance('request', $request);
    config(['capell-html-cache.model_event_registration_mode' => 'async']);
    Queue::fake();

    $store = new RetrievedModelStore;
    $store->track($page);
    $store->flushToUrl('https://synthetic-render.test/page');

    Queue::assertNothingPushed();

    expect($store->tracked($page->getMorphClass()))->toBe(0)
        ->and(CachedModelUrl::query()->where('url', 'https://synthetic-render.test/page')->exists())->toBeTrue();
});

it('records cached model urls using the unique url model row', function (): void {
    $siteDomain = htmlCacheResidualCoverageSiteDomain('recorded-model.test');
    $page = htmlCacheResidualCoveragePage($siteDomain);
    $pageKey = $page->getKey();
    $url = 'https://recorded-model.test/page';

    throw_unless(is_int($pageKey), RuntimeException::class, 'Expected residual coverage page to use an integer key.');

    RecordCachedModelUrlsAction::run($url, [
        $page->getMorphClass() => [$pageKey],
    ]);

    RecordCachedModelUrlsAction::run($url, [
        $page->getMorphClass() => [$pageKey],
    ]);

    expect(CachedModelUrl::query()->where('url', $url)->count())->toBe(1);
});

it('registers model retrieval hooks once per request', function (): void {
    $request = Request::create('https://events.test/page', Symfony\Component\HttpFoundation\Request::METHOD_GET);
    app()->instance('request', $request);

    CapellCore::registerModels([Page::class]);
    app()->instance(RetrievedModelStore::class, new RetrievedModelStore);

    $registrar = resolve(ModelEventRegistrar::class);
    $registrar->registerModels();
    $registrar->registerModels();

    expect($request->attributes->get('capell.html_cache.model_events_registered'))->toBeTrue();
});

it('keeps long-lived html cache state in the container instead of process statics', function (): void {
    foreach ([
        StaticSiteExtensionRegistry::class,
        ModelEventRegistrar::class,
        HtmlCacheModelInvalidationObserver::class,
    ] as $statefulClass) {
        $staticProperties = array_filter(
            new ReflectionClass($statefulClass)->getProperties(),
            static fn (ReflectionProperty $property): bool => $property->isStatic(),
        );

        expect($staticProperties)->toBe([]);
    }

    expect(resolve(StaticSiteExtensionRegistry::class))
        ->toBe(resolve(StaticSiteExtensionRegistry::class))
        ->and(resolve(ModelEventRegistrar::class))
        ->toBe(resolve(ModelEventRegistrar::class))
        ->and(resolve(HtmlCacheModelInvalidationObserver::class))
        ->toBe(resolve(HtmlCacheModelInvalidationObserver::class));
});

it('flushes the invalidation model memo between Octane operations', function (): void {
    $observer = resolve(HtmlCacheModelInvalidationObserver::class);
    $model = new class extends Model
    {
        /** @use HasFactory<Factory<static>> */
        use HasFactory;

        #[Override]
        public function getMorphClass(): string
        {
            return 'late-registered-cacheable';
        }
    };
    $model->forceFill(['id' => 904]);

    $url = 'https://octane-reset.test/late-registered';
    CachedModelUrl::query()->create([
        'url' => $url, 'url_hash' => CachedModelUrl::hashUrl($url), 'path' => '/late-registered',
        'cacheable_type' => $model->getMorphClass(), 'cacheable_id' => $model->getKey(),
    ]);

    $observer->created($model);
    CapellCore::registerModels([$model::class]);
    $observer->created($model);
    expect(CachedModelUrl::query()->where('url', $url)->exists())->toBeTrue()
        ->and(collect(app()->tagged(Resettable::TAG))->contains($observer))->toBeTrue();

    $observer->flushOctaneState();
    $observer->createdFromEvent('eloquent.created: ' . $model::class, [$model]);

    expect(CachedModelUrl::query()->where('url', $url)->exists())->toBeFalse();
});

it('invalidates cached urls through a single generic model observer', function (): void {
    $siteDomain = htmlCacheResidualCoverageSiteDomain('global-observer.test');
    $site = $siteDomain->site;
    $page = htmlCacheResidualCoveragePage($siteDomain);
    CapellCore::registerModels([Site::class, Page::class]);

    CachedModelUrl::query()->create([
        'url' => 'https://global-observer.test/site',
        'url_hash' => CachedModelUrl::hashUrl('https://global-observer.test/site'),
        'path' => '/site',
        'site_domain_id' => $siteDomain->id,
        'site_id' => $siteDomain->site_id,
        'language_id' => $siteDomain->language_id,
        'cacheable_type' => $site->getMorphClass(),
        'cacheable_id' => $site->getKey(),
    ]);
    CachedModelUrl::query()->create([
        'url' => 'https://global-observer.test/page',
        'url_hash' => CachedModelUrl::hashUrl('https://global-observer.test/page'),
        'path' => '/page',
        'site_domain_id' => $siteDomain->id,
        'site_id' => $siteDomain->site_id,
        'language_id' => $siteDomain->language_id,
        'cacheable_type' => $page->getMorphClass(),
        'cacheable_id' => $page->getKey(),
    ]);

    $observer = new HtmlCacheModelInvalidationObserver;
    $site->forceFill(['name' => 'Updated test site']);
    $site->syncChanges();

    $observer->updatedFromEvent('eloquent.updated: ' . $site::class, [$site]);
    $page->forceFill(['title' => 'Updated test page']);
    $page->syncChanges();

    $observer->updatedFromEvent('eloquent.updated: ' . $page::class, [$page]);

    expect(CachedModelUrl::query()->where('url', 'https://global-observer.test/site')->exists())->toBeFalse()
        ->and(CachedModelUrl::query()->where('url', 'https://global-observer.test/page')->exists())->toBeFalse();
});

it('builds admin health sections and clears html cache through admin cleaner', function (): void {
    $page = htmlCacheResidualCoveragePage(htmlCacheResidualCoverageSiteDomain('admin-report.test'));
    CachedModelUrl::query()->create([
        'url' => 'https://admin-report.test/page',
        'url_hash' => CachedModelUrl::hashUrl('https://admin-report.test/page'),
        'path' => '/page',
        'cacheable_type' => $page->getMorphClass(),
        'cacheable_id' => $page->getKey(),
    ]);

    $sections = (new HtmlCacheSiteHealthReportExtender)->sectionsForSite((int) $page->site_id);

    expect($sections)->toHaveCount(1)
        ->and($sections[0]->checks)->not->toBeEmpty();

    (new HtmlCacheAdminCacheCleaner)->clear();

    expect(CachedModelUrl::query()->exists())->toBeFalse();
});

it('covers page cache notification trait and page table extension helpers', function (): void {
    $siteDomain = htmlCacheResidualCoverageSiteDomain('trait.test');
    $page = htmlCacheResidualCoveragePage($siteDomain);

    $component = new class
    {
        use HasPageCacheNotification;

        /** @var list<array{event: string, params: array<array-key, mixed>}> */
        public array $events = [];

        public function dispatch(string $event, mixed ...$params): void
        {
            $this->events[] = ['event' => $event, 'params' => $params];
        }
    };

    CachedModelUrl::query()->create([
        'url' => 'https://trait.test/page',
        'url_hash' => CachedModelUrl::hashUrl('https://trait.test/page'),
        'path' => '/page',
        'site_domain_id' => $siteDomain->id,
        'site_id' => $siteDomain->site_id,
        'language_id' => $siteDomain->language_id,
        'cacheable_type' => $page->getMorphClass(),
        'cacheable_id' => $page->getKey(),
    ]);

    $component->notifyPageCached($page);
    $component->notifyPageCached([$page, 'ignored']);

    $globalAdmin = CapellUser::factory()->create();
    $globalAdmin->assignRole('super_admin');

    test()->actingAs($globalAdmin);
    $component->refreshPageCache();
    auth()->forgetUser();

    $extender = new PageCachePageTableExtender;
    $filters = $extender->getFilters();

    expect($component->events[0]['event'])->toBe('close-notification')
        ->and($extender->getColumns())->toHaveCount(1)
        ->and($extender->getBulkActions())->toBe([])
        ->and($filters)->toHaveCount(1)
        ->and($filters[0])->toBeInstanceOf(TernaryFilter::class)
        ->and($filters[0]->getName())->toBe('html_cached')
        ->and($filters[0]->getLabel())->toBe('Cached')
        ->and((new MaintenanceAdminTool)->render())->toBe('');
});

it('covers static generation and page deletion actions directly', function (): void {
    $siteDomain = htmlCacheResidualCoverageSiteDomain('delete-action.test');
    $page = htmlCacheResidualCoveragePage($siteDomain);
    $pageUrl = PageUrl::query()->forceCreate([
        'site_id' => $siteDomain->site_id,
        'language_id' => $siteDomain->language_id,
        'pageable_type' => $page->getMorphClass(),
        'pageable_id' => $page->getKey(),
        'url' => '/delete-me',
        'status' => true,
    ]);
    $pageUrl->setRelation('siteDomain', $siteDomain);

    $page->setRelation('pageUrls', collect([$pageUrl]));

    CachedModelUrl::query()->create([
        'url' => $pageUrl->full_url,
        'url_hash' => CachedModelUrl::hashUrl($pageUrl->full_url),
        'path' => '/delete-me',
        'site_domain_id' => $siteDomain->id,
        'site_id' => $siteDomain->site_id,
        'language_id' => $siteDomain->language_id,
        'cacheable_type' => $page->getMorphClass(),
        'cacheable_id' => $page->getKey(),
    ]);

    Queue::fake();
    GenerateStaticSitesAction::run(collect([$siteDomain->site]));
    GenerateStaticSiteAction::assertPushed();

    expect(DeletePageCacheAction::run($pageUrl, refresh: false))->toBeTrue()
        ->and(DeletePageCacheAction::run($page, refresh: false))->toBeTrue();
});

it('binds static site generation to the durable html cache dispatcher', function (): void {
    expect(app()->get(StaticSiteGenerationDispatcher::class))
        ->toBeInstanceOf(HtmlCacheStaticSiteGenerationDispatcher::class);
});

it('covers cache map component record and selection state helpers', function (): void {
    $siteDomain = htmlCacheResidualCoverageSiteDomain('component.test');
    $page = htmlCacheResidualCoveragePage($siteDomain);
    $cached = CachedModelUrl::query()->create([
        'url' => 'https://component.test/page',
        'url_hash' => CachedModelUrl::hashUrl('https://component.test/page'),
        'path' => '/page',
        'site_domain_id' => $siteDomain->id,
        'site_id' => $siteDomain->site_id,
        'language_id' => $siteDomain->language_id,
        'cacheable_type' => $page->getMorphClass(),
        'cacheable_id' => $page->getKey(),
    ]);
    $encoded = base64_encode($page->getMorphClass() . '|' . $page->getKey());

    $this->actingAs(htmlCacheMaintenanceUser(collect([(int) $siteDomain->site_id])));
    $component = new SiteHealthCacheMap;
    $component->mount($siteDomain->site_id);
    $component->rememberClearedCacheMapRecordKey((string) $cached->id);
    $component->updatedResourceSearch();
    $component->selectedModelType = $page->getMorphClass();
    $component->selectedResourceKey = 'not-valid';

    $cachedRecord = $component->getTableRecord((string) $cached->id);

    throw_unless($cachedRecord instanceof CachedModelUrl, RuntimeException::class, 'Expected cached model URL table record to resolve.');

    expect($component->getTableRecord(null))->toBeNull()
        ->and($cachedRecord->is($cached))->toBeTrue()
        ->and($component->getTableRecord('999999'))->toBeNull()
        ->and($component->selectedResource())->toBeNull()
        ->and($component->clearedCacheMapRecordKeys)->toBe([(string) $cached->id]);

    $component->selectedResourceKey = $encoded;

    expect($component->selectedResource()?->resourceId)->toBe((int) $page->getKey())
        ->and($component->detailUrlCount())->toBe(1);
});

it('wraps html cache storage and maintenance page storage operations', function (): void {
    Storage::fake('page_cache');

    $store = resolve(HtmlCacheStore::class);
    $maintenanceStore = new HtmlCacheStaticMaintenancePageStore($store, resolve(HtmlCachePublicationGuard::class));

    PublishesHtmlCacheArtefacts::write(static function (PublicArtefactPermit $permit) use ($store): void {
        $store->put($permit, '../index.html', 'home');
        $store->replace($permit, 'nested/page.html', 'page');
    });

    PublishesStaticPages::put($maintenanceStore, 'maintenance/index.html', 'down');

    expect($store->exists('index.html'))->toBeTrue()
        ->and($store->lastModified('index.html'))->toBeInt()
        ->and($store->path('index.html'))->toBeString()
        ->and($store->directories())->toContain('nested', 'maintenance')
        ->and($store->files())->toContain('index.html')
        ->and($store->allFiles('nested'))->toContain('nested/page.html')
        ->and($store->allDirectories('maintenance'))->toBe([])
        ->and($maintenanceStore->exists('maintenance/index.html'))->toBeTrue()
        ->and($maintenanceStore->path('maintenance/index.html'))->toBeString();

    $store->delete('nested/page.html');
    $store->deleteDirectory('maintenance');
    $store->deleteAll();

    expect($store->exists('index.html'))->toBeFalse();
});

it('returns null for missing html cache storage metadata and sanitizes deletes', function (): void {
    Storage::fake('page_cache');

    $store = resolve(HtmlCacheStore::class);

    PublishesHtmlCacheArtefacts::write(static fn (PublicArtefactPermit $permit) => $store->put($permit, 'folder/keep.html', 'cached'));

    expect($store->lastModified('missing.html'))->toBeNull()
        ->and($store->path('missing.html'))->toBeNull()
        ->and($store->exists('../outside.html'))->toBeFalse()
        ->and($store->path('../outside.html'))->toBeNull()
        ->and($store->files('folder'))->toBe(['folder/keep.html'])
        ->and($store->delete('../folder/keep.html'))->toBeTrue()
        ->and($store->exists('folder/keep.html'))->toBeFalse();
});

it('treats a missing html cache root as empty', function (): void {
    $root = storage_path('framework/testing/html-cache-missing-root-' . bin2hex(random_bytes(8)));
    $disk = Storage::build([
        'driver' => 'local',
        'root' => $root,
        'throw' => true,
    ]);
    $manager = Mockery::mock(FilesystemManager::class);
    $manager->shouldReceive('disk')->once()->with('page_cache')->andReturn($disk);

    try {
        $store = new HtmlCacheStore($manager);

        expect($store->directories())->toBe([])
            ->and($store->files())->toBe([]);
    } finally {
        File::deleteDirectory($root);
    }
});

it('reports html cache files and directories that could not be deleted', function (): void {
    $disk = Mockery::mock(FilesystemContract::class);
    $disk->shouldReceive('path')->andReturn('/tmp');
    $disk->shouldReceive('directories')->once()->withNoArgs()->andReturn(['http.example.test']);
    $disk->shouldReceive('deleteDirectory')->once()->with('http.example.test')->andReturnFalse();
    $disk->shouldReceive('files')->once()->withNoArgs()->andReturn(['orphan.html']);
    $disk->shouldReceive('delete')->once()->with('orphan.html')->andReturnFalse();

    $manager = Mockery::mock(FilesystemManager::class);
    $manager->shouldReceive('disk')->once()->with('page_cache')->andReturn($disk);

    $result = new HtmlCacheStore($manager)->deleteAll();

    expect($result->successful())->toBeFalse()
        ->and($result->failedDirectories)->toBe(['http.example.test'])
        ->and($result->failedFiles)->toBe(['orphan.html']);
});

it('fails output cache invalidation when any html cache artifact survives', function (): void {
    $disk = Mockery::mock(FilesystemContract::class);
    $disk->shouldReceive('path')->andReturn('/tmp');
    $disk->shouldReceive('directories')->once()->withNoArgs()->andReturn(['http.example.test']);
    $disk->shouldReceive('deleteDirectory')->once()->with('http.example.test')->andReturnFalse();
    $disk->shouldReceive('files')->once()->withNoArgs()->andReturn(['orphan.html']);
    $disk->shouldReceive('delete')->once()->with('orphan.html')->andReturnFalse();

    $manager = Mockery::mock(FilesystemManager::class);
    $manager->shouldReceive('disk')->once()->with('page_cache')->andReturn($disk);
    app()->instance(HtmlCacheStore::class, new HtmlCacheStore($manager));

    expect(fn () => (new HtmlFrontendOutputCacheInvalidator)->invalidateAll())
        ->toThrow(RuntimeException::class, 'http.example.test, orphan.html');
});

it('returns a clear console failure when the html cache root cannot be inspected', function (): void {
    $disk = Mockery::mock(FilesystemContract::class);
    $disk->shouldReceive('exists')->zeroOrMoreTimes()->andReturnFalse();
    $disk->shouldReceive('directories')->once()->andThrow(new RuntimeException('Permission denied'));
    $disk->shouldReceive('path')->andReturn('/tmp');

    $manager = Mockery::mock(FilesystemManager::class);
    $manager->shouldReceive('disk')->once()->with('page_cache')->andReturn($disk);

    app()->instance(HtmlCacheStore::class, new HtmlCacheStore($manager));

    capell_artisan('capell:html-cache:clear')
        ->expectsOutputToContain('Unable to clear the HTML cache. Check filesystem permissions')
        ->assertFailed();
});

it('wraps html cache store listing failures with useful runtime exceptions', function (): void {
    $disk = Mockery::mock(FilesystemContract::class);
    $disk->shouldReceive('path')->andReturn('/tmp');
    $disk->shouldReceive('directories')->andThrow(new RuntimeException('disk missing'));
    $disk->shouldReceive('files')->andThrow(new RuntimeException('disk missing'));
    $disk->shouldReceive('allDirectories')->andThrow(new RuntimeException('nested missing'));
    $disk->shouldReceive('allFiles')->andThrow(new RuntimeException('nested missing'));
    $disk->shouldReceive('path')->andReturn('/tmp/page-cache');

    $manager = Mockery::mock(FilesystemManager::class);
    $manager->shouldReceive('disk')->with('page_cache')->andReturn($disk);

    $store = new HtmlCacheStore($manager);

    expect(fn (): array => $store->directories())->toThrow(RuntimeException::class, 'HTML cache root missing')
        ->and(fn (): array => $store->files())->toThrow(RuntimeException::class, 'HTML cache root missing')
        ->and(fn (): array => $store->allDirectories('nested'))->toThrow(RuntimeException::class, 'Unable to list all HTML cache directories')
        ->and(fn (): array => $store->allFiles('nested'))->toThrow(RuntimeException::class, 'Unable to list all HTML cache files');

    $unresolvedDisk = Mockery::mock(FilesystemContract::class);
    $unresolvedDisk->shouldReceive('directories')->andThrow(new RuntimeException('disk missing'));
    $unresolvedDisk->shouldReceive('path')->andThrow(new RuntimeException('root missing'));
    $unresolvedManager = Mockery::mock(FilesystemManager::class);
    $unresolvedManager->shouldReceive('disk')->with('page_cache')->andReturn($unresolvedDisk);

    expect(fn (): array => new HtmlCacheStore($unresolvedManager)->directories())
        ->toThrow(RuntimeException::class, 'page_cache disk root (unresolved)');
});

it('exposes maintenance cache page labels, manifest state, and access checks', function (): void {
    $siteDomain = htmlCacheResidualCoverageSiteDomain('maintenance-page.test');
    $page = new MaintenanceCachePage;

    expect(MaintenanceCachePage::canAccess())->toBeFalse()
        ->and(MaintenanceCachePage::getNavigationLabel())->toBeString()->not->toBe('')
        ->and(MaintenanceCachePage::getNavigationGroup())->toBe(SiteHealthPage::getNavigationGroup())->not->toBe('')
        ->and($page->getTitle())->toBeString()->not->toBe('')
        ->and($page->sites())->toHaveCount(0)
        ->and($page->manifest())->toHaveKey('global_active');

    $this->actingAs(htmlCacheMaintenanceUser(collect([(int) $siteDomain->site_id])));

    expect(MaintenanceCachePage::canAccess())->toBeTrue()
        ->and($page->sites()->pluck('id'))->toContain($siteDomain->site_id);
});

it('builds maintenance admin actions for permitted users', function (): void {
    $user = new class extends User
    {
        /** @use HasFactory<Factory<static>> */
        use HasFactory;

        protected $table = 'users';

        public function hasPermissionTo(mixed $permission): bool
        {
            return true;
        }

        public function isGlobalAdmin(): bool
        {
            return false;
        }
    };
    $user->forceFill([
        'name' => 'Action User',
        'email' => 'action-user@example.test',
        'password' => bcrypt('password'),
    ])->save();

    $this->actingAs($user);

    expect((new MaintenanceSiteHeaderActionExtender)->actions())->toHaveCount(3);
});

it('shows no maintenance cache page header action when there is no actor or accessible site', function (): void {
    $page = new MaintenanceCachePage;
    $page->cacheInteractsWithHeaderActions();

    expect($page->getCachedHeaderActions())->toHaveCount(0);
});

it('prepares and toggles site maintenance cache state through the typed actions', function (): void {
    $siteDomain = htmlCacheResidualCoverageSiteDomain('maintenance-toggle.test');
    $this->actingAs(htmlCacheMaintenanceUser(collect([(int) $siteDomain->site_id])));

    $page = new MaintenanceCachePage;

    $page->prepareSite((int) $siteDomain->site_id);

    expect(data_get($page->manifest(), 'sites.' . $siteDomain->site_id . '.domains'))->not->toBe([]);

    $run = HtmlCacheGenerationRun::query()->latest('created_at')->first();

    expect($run)->toBeInstanceOf(HtmlCacheGenerationRun::class)
        ->and($run?->status)->toBe(HtmlCacheGenerationRun::STATUS_COMPLETED)
        ->and($run?->completed_sites)->toBe(1);

    $page->enableSiteOverride((int) $siteDomain->site_id);

    expect(data_get($page->manifest(), 'sites.' . $siteDomain->site_id . '.active'))->toBeTrue();

    $page->disableSiteOverride((int) $siteDomain->site_id);

    expect(data_get($page->manifest(), 'sites.' . $siteDomain->site_id . '.active'))->toBeFalse();
});

it('queues maintenance page generation with persisted progress', function (): void {
    $siteDomain = htmlCacheResidualCoverageSiteDomain('maintenance-queued.test');
    Queue::fake();

    $run = QueueMaintenancePageGenerationAction::run(collect([$siteDomain->site]));

    expect($run->status)->toBe(HtmlCacheGenerationRun::STATUS_PENDING)
        ->and($run->total_sites)->toBe(1)
        ->and(fn (): HtmlCacheGenerationRun => QueueMaintenancePageGenerationAction::run(collect([$siteDomain->site])))
        ->toThrow(RuntimeException::class, 'A cache generation run is already active.');

    Queue::assertPushed(
        GenerateMaintenancePagesJob::class,
        fn (GenerateMaintenancePagesJob $job): bool => $job->runId === $run->id
            && $job->siteIds === [(int) $siteDomain->site_id],
    );
});

it('scopes maintenance cache page site operations to assigned sites', function (): void {
    $assignedSiteDomain = htmlCacheResidualCoverageSiteDomain('maintenance-assigned.test');
    $unassignedSiteDomain = htmlCacheResidualCoverageSiteDomain('maintenance-unassigned.test');
    $page = new MaintenanceCachePage;

    $this->actingAs(htmlCacheMaintenanceUser(collect([(int) $assignedSiteDomain->site_id])));

    expect($page->sites()->pluck('id'))
        ->toContain($assignedSiteDomain->site_id)
        ->not->toContain($unassignedSiteDomain->site_id);

    $page->prepareSite((int) $assignedSiteDomain->site_id);
    $page->enableSiteOverride((int) $assignedSiteDomain->site_id);

    expect(data_get($page->manifest(), 'sites.' . $assignedSiteDomain->site_id . '.active'))->toBeTrue();

    $unassignedSiteId = (int) $unassignedSiteDomain->site_id;

    expect(function () use ($page, $unassignedSiteId): void {
        $page->prepareSite($unassignedSiteId);
    })->toThrow(AuthorizationException::class);

    expect(function () use ($page, $unassignedSiteId): void {
        $page->enableSiteOverride($unassignedSiteId);
    })->toThrow(AuthorizationException::class);

    expect(function () use ($page, $unassignedSiteId): void {
        $page->disableSiteOverride($unassignedSiteId);
    })->toThrow(AuthorizationException::class);
});

it('caches public html, json, xml, not found, and invalid request paths', function (): void {
    $cachePath = storage_path('framework/testing-page-cache-page-cache');
    File::deleteDirectory($cachePath);

    app()->instance(CacheBypassResolver::class, new class implements CacheBypassResolver
    {
        public function shouldBypass(): bool
        {
            return false;
        }
    });
    app()->instance(HtmlMinifier::class, new class implements HtmlMinifier
    {
        public function minify(string $html): string
        {
            return trim($html);
        }
    });
    config(['capell-html-cache.enabled' => true]);

    $cache = new PageCache(new Filesystem)->setCachePath($cachePath);
    $request = Request::create('/docs/page', Symfony\Component\HttpFoundation\Request::METHOD_GET);
    $html = ' <html><body>Safe</body></html> ';
    $request->attributes->set(AssertPublicHtmlContainsNoAuthoringSurfaceAction::SAFE_INSPECTION_PASSED_ATTRIBUTE, true);
    $request->attributes->set(AssertPublicHtmlContainsNoAuthoringSurfaceAction::SAFE_INSPECTION_HASH_ATTRIBUTE, hash('xxh128', $html));

    expect($cache->shouldCachePage($request, new Response($html, Response::HTTP_OK, ['Content-Type' => 'text/html'])))->toBeTrue();

    $cache->cache($this->beginCacheRender($request), new Response($html, Response::HTTP_OK, ['Content-Type' => 'text/html']));
    $cache->cache($this->beginCacheRender(Request::create('/feed', Symfony\Component\HttpFoundation\Request::METHOD_GET)), new Response('<xml />', Response::HTTP_OK, ['Content-Type' => 'text/xml']));
    $cache->cache($this->beginCacheRender(Request::create('/data', Symfony\Component\HttpFoundation\Request::METHOD_GET)), new Response('{"ok":true}', Response::HTTP_OK, ['Content-Type' => 'application/json']));
    $cache->cache($this->beginCacheRender(Request::create('/missing', Symfony\Component\HttpFoundation\Request::METHOD_GET)), new Response('missing', Response::HTTP_NOT_FOUND, ['Content-Type' => 'text/html']));

    $invalidRequest = Request::create('/unsafe/..', Symfony\Component\HttpFoundation\Request::METHOD_GET);
    $cache->cache($this->beginCacheRender($invalidRequest), new Response('invalid', Response::HTTP_OK, ['Content-Type' => 'text/html']));

    expect($cache->getCachePage($request))->toBe('<html><body>Safe</body></html>')
        ->and($cache->getCacheErrorPage(Request::create('/missing', Symfony\Component\HttpFoundation\Request::METHOD_GET)))->toBe('missing')
        ->and(File::exists($cachePath . '/feed.xml'))->toBeTrue()
        ->and(File::exists($cachePath . '/data.json'))->toBeTrue()
        ->and(File::exists($cachePath . '/__invalid__/pc__invalid__pc.html'))->toBeFalse()
        ->and($cache->shouldCachePage(Request::create('/docs/page?x=1', Symfony\Component\HttpFoundation\Request::METHOD_GET), new Response($html, Response::HTTP_OK, ['Content-Type' => 'text/html'])))->toBeFalse()
        ->and($cache->shouldCachePage(Request::create('/docs/page', Symfony\Component\HttpFoundation\Request::METHOD_POST), new Response($html, Response::HTTP_OK, ['Content-Type' => 'text/html'])))->toBeFalse()
        ->and($cache->shouldCachePage(Request::create('/docs/page', Symfony\Component\HttpFoundation\Request::METHOD_GET, server: ['HTTP_X_INERTIA' => 'true']), new Response($html, Response::HTTP_OK, ['Content-Type' => 'text/html'])))->toBeFalse()
        ->and($cache->shouldCachePage(Request::create('/docs/page', Symfony\Component\HttpFoundation\Request::METHOD_GET), new Response('json', Response::HTTP_OK, ['Content-Type' => 'application/json'])))->toBeFalse()
        ->and($cache->shouldCachePage(Request::create('/docs/page', Symfony\Component\HttpFoundation\Request::METHOD_GET, server: ['HTTP_X_LIVEWIRE' => 'true']), new Response($html, Response::HTTP_OK, ['Content-Type' => 'text/html'])))->toBeFalse();
});

it('skips page cache reads and writes for oversized hostile request paths', function (): void {
    $cachePath = storage_path('framework/testing-page-cache-oversized-paths');
    File::deleteDirectory($cachePath);

    app()->instance(CacheBypassResolver::class, new class implements CacheBypassResolver
    {
        public function shouldBypass(): bool
        {
            return false;
        }
    });

    $cache = new PageCache(new Filesystem)->setCachePath($cachePath);
    $request = Request::create('/' . str_repeat('a', 5000), Symfony\Component\HttpFoundation\Request::METHOD_GET);
    $response = new Response('<html><body>Not found</body></html>', Response::HTTP_NOT_FOUND, ['Content-Type' => 'text/html']);

    expect($cache->getCachePage($request))->toBeFalse()
        ->and($cache->getCacheErrorPage($request))->toBeFalse()
        ->and($cache->shouldCachePage($request, $response))->toBeFalse();

    $cache->cache($this->beginCacheRender($request), $response);

    expect(File::exists($cachePath))->toBeFalse();
});

it('treats a cache file deleted during a concurrent read as a cache miss', function (): void {
    $filesystem = new class extends Filesystem
    {
        private int $existsCalls = 0;

        public function exists($path): bool
        {
            $this->existsCalls++;

            return $this->existsCalls === 1;
        }

        public function get($path, $lock = false): string
        {
            throw new ErrorException('Cache file disappeared during read.');
        }

        public function lastModified($path): int
        {
            return Date::now()->getTimestamp();
        }
    };

    $cache = new PageCache($filesystem)->setCachePath(storage_path('framework/testing-page-cache-race'));

    expect($cache->getCachePage(Request::create('/race')))->toBeFalse();
});

it('skips page cache reads and writes for encoded hostile request paths', function (string $path): void {
    $cachePath = storage_path('framework/testing-page-cache-hostile-paths');
    File::deleteDirectory($cachePath);

    app()->instance(CacheBypassResolver::class, new class implements CacheBypassResolver
    {
        public function shouldBypass(): bool
        {
            return false;
        }
    });

    $cache = new PageCache(new Filesystem)->setCachePath($cachePath);
    $request = Request::create($path, Symfony\Component\HttpFoundation\Request::METHOD_GET);
    $response = new Response('<html><body>Unsafe</body></html>', Response::HTTP_OK, ['Content-Type' => 'text/html']);

    expect($cache->getCachePage($request))->toBeFalse()
        ->and($cache->getCacheErrorPage($request))->toBeFalse()
        ->and($cache->shouldCachePage($request, $response))->toBeFalse();

    $cache->cache($this->beginCacheRender($request), $response);

    expect(File::exists($cachePath))->toBeFalse();
})->with([
    '/unsafe/%2e%2e/secret',
    '/unsafe/%252e%252e/secret',
    '/unsafe/%2e/secret',
    '/unsafe/%00/secret',
    '/unsafe/%5c/secret',
]);

/** @param list<string> $urls */
function generateResidualStaticUrls(array $urls): void
{
    $registry = resolve(StaticSiteExtensionRegistry::class);
    $registry->clear();

    $domain = htmlCacheResidualCoverageSiteDomain('example.test');
    config(['capell-html-cache.static_generation.internal_requests' => true]);
    $registry->register('request-contract', function (Site $site, SiteDomain $siteDomain, Closure $visit) use ($urls): void {
        foreach ($urls as $url) {
            $visit($url);
        }
    });
    try {
        new StaticSiteGenerator($domain->site)->process();
    } finally {
        $registry->clear();
    }
}
