<?php

declare(strict_types=1);

use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Support\Creator\BlueprintCreator;
use Capell\Frontend\Data\ApplicationAreaData;
use Capell\Frontend\Http\Middleware\ResolveApplicationPageContext;
use Capell\Frontend\Support\Application\ApplicationAreaRegistry;
use Capell\Frontend\Support\Cache\PrivateFrontendResponse;
use Capell\HtmlCache\Actions\DeliverPrivateRoutePurgesAction;
use Capell\HtmlCache\Actions\RetirePrivateApplicationRoutesAction;
use Capell\HtmlCache\Contracts\CachePurger;
use Capell\HtmlCache\Data\EdgeCachePurgeData;
use Capell\HtmlCache\Http\Middleware\HtmlCacheMiddleware;
use Capell\HtmlCache\Models\CachedModelUrl;
use Capell\HtmlCache\Models\HtmlCachePrivateRoutePurge;
use Capell\HtmlCache\Support\Cache\PrivateRoutes\PrivateApplicationRoute;
use Capell\HtmlCache\Tests\Fixtures\ControllerFailingToBuild;
use Capell\HtmlCache\Tests\Fixtures\ControllerFailingWithHttpError;
use Capell\HtmlCache\Tests\Fixtures\FakeEdgePurgeProvider;
use Capell\HtmlCache\Tests\Fixtures\MarkVisitorSpecificRequest;
use Capell\HtmlCache\Tests\HtmlCacheTestCase;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Testing\Fakes\QueueFake;
use Lorisleiva\Actions\Decorators\JobDecorator;
use Lorisleiva\Actions\Decorators\UniqueJobDecorator;
use Symfony\Component\HttpFoundation\Response;

uses(HtmlCacheTestCase::class);

beforeEach(function (): void {
    Storage::fake('page_cache');
    Queue::fake();
    config()->set('capell-html-cache.enabled', true);
    config()->set('capell-html-cache.write_enabled', true);
    config()->set('capell-html-cache.request_coalescing.enabled', false);

    $this->site = Site::factory()->withTranslations(siteDomainData: [
        'domain' => 'localhost', 'scheme' => 'http', 'path' => null, 'default' => true,
    ])->create();
    Page::factory()->site($this->site)->home()->withTranslations(slug: '/')->create(['meta' => null]);
    Page::factory()->site($this->site)
        ->type(resolve(BlueprintCreator::class)->applicationPageType('account', 'Account'))
        ->withTranslations(slug: 'account-shell')
        ->create(['meta' => null]);
    resolve(ApplicationAreaRegistry::class)->register(new ApplicationAreaData(key: 'account', pageType: 'account'));

    // Saving the site and its pages purges at once. Only what comes after that counts below.
    Queue::fake();
});

/**
 * Publishes a shared copy of the URL the way an anonymous render did before the route became an application page.
 */
function seedSharedAccountCopy(string $path): void
{
    $request = Request::create('http://localhost' . $path);
    app()->instance('request', $request);

    resolve(HtmlCacheMiddleware::class)->handle($request, static fn (): Response => response('<main>Earlier visitor orders</main>', 200, [
        'Content-Type' => 'text/html',
        'Cache-Control' => 'public, max-age=300, s-maxage=300',
    ]));

    expect(Storage::disk('page_cache')->allFiles())->not->toBeEmpty();
}

function registerAccountRoute(string $path, bool $cacheOutsideApplication): void
{
    $middleware = $cacheOutsideApplication
        ? ['frontend.cache', 'frontend.application:account']
        : ['frontend.application:account', 'frontend.cache'];

    Route::middleware($middleware)->match(['GET', 'HEAD'], $path, static fn (Request $request): Response => response(
        '<main>Orders for this visitor</main>',
        200,
        ['Content-Type' => 'text/html', 'Cache-Control' => 'public, max-age=300, s-maxage=300'],
    ));
}

it('never serves or keeps a copy cached before the route became a private application page', function (string $method, bool $cacheOutsideApplication): void {
    seedSharedAccountCopy('/account');
    registerAccountRoute('/account', $cacheOutsideApplication);

    $response = $this->call($method, 'http://localhost/account');

    $response->assertOk();
    expect($response->headers->get('X-Frontend-Cache'))->not->toBe('HIT')
        ->and($response->headers->get('Cache-Control'))->toContain('private', 'no-store');

    // No request evicts or purges: the deploy command retires earlier copies once.
    expect(pushedPurgeCount())->toBe(0)
        ->and(HtmlCachePrivateRoutePurge::query()->count())->toBe(0);

    if ($method === 'GET') {
        expect($response->getContent())->toContain('Orders for this visitor')->not->toContain('Earlier visitor orders');
    }

    $again = $this->call($method, 'http://localhost/account');
    expect($again->headers->get('X-Frontend-Cache'))->not->toBe('HIT')
        ->and(pushedPurgeCount())->toBe(0);
})->with(['GET', 'HEAD'])->with([
    'cache outside the application middleware' => [true],
    'cache inside the application middleware' => [false],
]);

it('never writes a first render of a private application page', function (): void {
    registerAccountRoute('/account', cacheOutsideApplication: true);

    $response = $this->get('http://localhost/account');

    $response->assertOk();
    expect($response->headers->get('Cache-Control'))->toContain('private', 'no-store')
        ->and(Storage::disk('page_cache')->allFiles())->toBeEmpty();
});

it('strips CDN cache directives so no edge stores a private page', function (): void {
    $request = Request::create('http://localhost/account');
    app()->instance('request', $request);

    $response = resolve(HtmlCacheMiddleware::class)->handle($request, static function (Request $request): Response {
        PrivateFrontendResponse::mark($request);

        return response('<main>Orders for this visitor</main>', 200, [
            'Content-Type' => 'text/html',
            'CDN-Cache-Control' => 'public, max-age=600',
            'Cloudflare-CDN-Cache-Control' => 'public, max-age=600',
            'Surrogate-Control' => 'max-age=600',
        ]);
    });

    expect($response->headers->get('CDN-Cache-Control'))->toBe('no-store')
        ->and($response->headers->get('Cloudflare-CDN-Cache-Control'))->toBe('no-store')
        ->and($response->headers->get('Surrogate-Control'))->toBe('no-store')
        ->and($response->headers->get('Cache-Control'))->toContain('private', 'no-store');
});

function pushedPurgeCount(): int
{
    $queue = Queue::getFacadeRoot();

    if (! $queue instanceof QueueFake) {
        throw new LogicException('The queue must be faked to count edge purges.');
    }

    // Edge purges are unique jobs, so they are pushed under the unique decorator.
    return $queue->pushed(UniqueJobDecorator::class, static fn (JobDecorator $job): bool => ($job->getParameters()[0] ?? null) instanceof EdgeCachePurgeData)->count()
        + $queue->pushed(JobDecorator::class, static fn (JobDecorator $job): bool => $job->getAction() instanceof DeliverPrivateRoutePurgesAction)->count();
}

/**
 * Runs every private-route purge job pushed so far through a worker, as the queue would.
 *
 * @return list<JobDecorator>
 */
function runPushedPurges(): array
{
    $queue = Queue::getFacadeRoot();

    if (! $queue instanceof QueueFake) {
        throw new LogicException('The queue must be faked to run edge purges.');
    }

    $jobs = [];
    foreach ($queue->pushed(JobDecorator::class)->all() as $job) {
        if ($job instanceof JobDecorator && $job->getAction() instanceof DeliverPrivateRoutePurgesAction) {
            $jobs[] = $job;
        }
    }

    Queue::fake();

    foreach ($jobs as $job) {
        $job->withFakeQueueInteractions();

        try {
            $job->handle();
        } catch (Throwable $throwable) {
            // The worker marks the job failed and then runs its failure callback.
            $job->fail($throwable);
            $job->failed($throwable);
        }
    }

    return $jobs;
}

it('recognises the application middleware inside a group or behind another alias', function (string $middleware): void {
    Route::middlewareGroup('account-area', ['frontend.application:account']);
    Route::aliasMiddleware('account-page', ResolveApplicationPageContext::class);
    seedSharedAccountCopy('/account');
    Route::middleware(['frontend.cache', $middleware])->get('/account', static fn (): Response => response('<main>Orders for this visitor</main>', 200, ['Content-Type' => 'text/html']));

    $response = $this->get('http://localhost/account');

    expect($response->headers->get('X-Frontend-Cache'))->not->toBe('HIT')
        ->and($response->getContent())->not->toContain('Earlier visitor orders');
})->with(['middleware group' => 'account-area', 'other alias' => 'account-page:account']);

it("keeps the shared copy of a public page when one visitor's request is marked private", function (): void {
    seedSharedAccountCopy('/public');
    Route::aliasMiddleware('mark-visitor-specific', MarkVisitorSpecificRequest::class);
    Route::middleware(['mark-visitor-specific', 'frontend.cache'])
        ->get('/public', static fn (): Response => response('<main>Hello, this visitor</main>', 200, ['Content-Type' => 'text/html']));

    $response = $this->get('http://localhost/public');

    expect($response->headers->get('Cache-Control'))->toContain('private', 'no-store')
        ->and($response->getContent())->toContain('Hello, this visitor')
        ->and(array_filter(Storage::disk('page_cache')->allFiles(), static fn (string $file): bool => ! str_starts_with($file, 'error/')))->not->toBeEmpty()
        ->and(pushedPurgeCount())->toBe(0);
});

/**
 * @return list<string>
 */
function nonErrorPageCacheFiles(): array
{
    return array_values(array_filter(Storage::disk('page_cache')->allFiles(), static fn (string $file): bool => ! str_starts_with($file, 'error/')));
}

function trackAccountUrl(string $url, string $path, Site $site): void
{
    CachedModelUrl::query()->create([
        'url' => $url,
        'url_hash' => CachedModelUrl::hashUrl($url),
        'path' => $path,
        'site_id' => $site->id,
        'site_domain_id' => $site->siteDomains()->firstOrFail()->id,
        'cacheable_type' => (new Page)->getMorphClass(),
        'cacheable_id' => Page::query()->firstOrFail()->getKey(),
    ]);
}

function registerApplicationGet(string $uri): void
{
    Route::middleware(['frontend.cache', 'frontend.application:account'])
        ->get($uri, static fn (): Response => response('<main>Orders for this visitor</main>', 200, ['Content-Type' => 'text/html']));
}

function registerPublicGet(string $uri): void
{
    Route::middleware('frontend.cache')->get($uri, static fn (): Response => response('<main>Public page</main>', 200, ['Content-Type' => 'text/html']));
}

function useStaticArtefactRoot(): string
{
    $root = storage_path('framework/testing/static-artefacts-' . bin2hex(random_bytes(4)));
    config()->set('capell-frontend.static_artifacts_path', $root);

    return $root;
}

function exportStaticArtefact(string $root, string $file): void
{
    File::ensureDirectoryExists(dirname($root . '/' . $file));
    File::put($root . '/' . $file, '<main>Exported page</main>');
}

function owedWholeSitePurges(): int
{
    return HtmlCachePrivateRoutePurge::query()->whereNull('purged_at')->whereNull('cancelled_at')
        ->where('url', RetirePrivateApplicationRoutesAction::PURGE_ALL_LABEL)->count();
}

it('clears both cache roots and owes a whole-site purge when the private routes change', function (): void {
    $root = useStaticArtefactRoot();
    seedSharedAccountCopy('/account');
    seedSharedAccountCopy('/about');
    trackAccountUrl('http://localhost/about', '/about', $this->site);
    exportStaticArtefact($root, 'http.localhost/account/index.html');
    exportStaticArtefact($root, 'http.localhost/about/index.html');
    registerAccountRoute('/account', cacheOutsideApplication: true);
    registerPublicGet('/about');
    app()->instance(CachePurger::class, $provider = new FakeEdgePurgeProvider);

    try {
        $this->artisan('capell:html-cache:retire-private-routes')->assertSuccessful();
        runPushedPurges();

        expect(nonErrorPageCacheFiles())->toBe([])
            ->and(File::allFiles($root))->toBe([])
            ->and(CachedModelUrl::query()->count())->toBe(0)
            ->and($provider->sentPurgeAll())->toBeTrue()
            ->and(owedWholeSitePurges())->toBe(0);
    } finally {
        File::deleteDirectory($root);
    }
});

it('leaves the caches alone while the private routes are unchanged', function (): void {
    registerAccountRoute('/account', cacheOutsideApplication: true);
    registerPublicGet('/about');
    $this->artisan('capell:html-cache:retire-private-routes')
        ->expectsOutputToContain('The private application routes changed')
        ->assertSuccessful();
    runPushedPurges();
    seedSharedAccountCopy('/about');

    $this->artisan('capell:html-cache:retire-private-routes')
        ->expectsOutputToContain('The private application routes are unchanged')
        ->assertSuccessful();

    expect(nonErrorPageCacheFiles())->not->toBe([])
        ->and(pushedPurgeCount())->toBe(0);
});

it('lets the public pages be rebuilt after the caches are cleared', function (): void {
    seedSharedAccountCopy('/about');
    registerAccountRoute('/account', cacheOutsideApplication: true);
    registerPublicGet('/about');
    $this->artisan('capell:html-cache:retire-private-routes')->assertSuccessful();
    expect(nonErrorPageCacheFiles())->toBe([]);

    // Warming requests each public page through the cache middleware, as a visitor does.
    $this->get('http://localhost/about')->assertOk();
    $this->get('http://localhost/about')->assertOk();

    expect(nonErrorPageCacheFiles())->not->toBe([]);
});

it('clears a static export that a repeated `/index.html` address writes to', function (): void {
    // The exporter finishes every path with `/index.html`, so `/account/index.html/index.html` is written to `account/index.html`.
    $root = useStaticArtefactRoot();
    exportStaticArtefact($root, 'http.localhost/account/index.html');
    registerApplicationGet('/account/index.html/index.html');
    registerPublicGet('/account');
    registerPublicGet('/account/index.html');

    try {
        $this->artisan('capell:html-cache:retire-private-routes')->assertSuccessful();

        expect(File::exists($root . '/http.localhost/account/index.html'))->toBeFalse();
    } finally {
        File::deleteDirectory($root);
    }
});

it('fails closed when a fragment sidecar is left behind, naming it and keeping the purge owed', function (): void {
    $disk = Storage::disk('page_cache');
    $disk->put('http.localhost/kept/account.html.fragments.json', '{}');
    chmod($disk->path('http.localhost/kept'), 0555);
    registerAccountRoute('/account', cacheOutsideApplication: true);

    try {
        $this->artisan('capell:html-cache:retire-private-routes')
            ->expectsOutputToContain('http.localhost/kept/account.html.fragments.json (could not be deleted)')
            ->assertFailed();

        expect(owedWholeSitePurges())->toBe(1);
    } finally {
        // The clear may have moved the directory out of every visitor's reach before it failed to delete it.
        foreach ($disk->allDirectories() as $directory) {
            if (basename($directory) === 'kept') {
                chmod($disk->path($directory), 0755);
            }
        }
    }

    // An incomplete clear is not recorded, so the next run clears again.
    $this->artisan('capell:html-cache:retire-private-routes')->assertSuccessful();
    expect(nonErrorPageCacheFiles())->toBe([]);
});

it('deletes every private copy however long that takes, so a large site can still deploy', function (): void {
    foreach (range(1, 5) as $visitor) {
        Storage::disk('page_cache')->put('http.localhost/account/' . $visitor . '.html', '<main>Earlier visitor orders</main>');
    }

    registerAccountRoute('/account', cacheOutsideApplication: true);
    // A second passes at every look at the clock, so whatever has a limit runs out of time.
    $startedAt = CarbonImmutable::now();
    $looks = 0;
    Date::setTestNow(static function () use ($startedAt, &$looks): CarbonImmutable {
        return $startedAt->addSeconds(++$looks);
    });

    try {
        $this->artisan('capell:html-cache:retire-private-routes')->assertSuccessful();
    } finally {
        Date::setTestNow();
    }

    expect(nonErrorPageCacheFiles())->toBe([]);
});

it('removes a symbolic link without following it, and still clears the static exports', function (): void {
    $root = useStaticArtefactRoot();
    exportStaticArtefact($root, 'http.localhost/account/index.html');
    $target = storage_path('framework/testing/link-target-' . bin2hex(random_bytes(4)));
    File::ensureDirectoryExists($target);
    File::put($target . '/kept.html', '<main>Not cache</main>');
    $disk = Storage::disk('page_cache');
    $disk->makeDirectory('http.localhost');
    symlink($target, $disk->path('http.localhost/linked'));
    registerAccountRoute('/account', cacheOutsideApplication: true);

    try {
        $this->artisan('capell:html-cache:retire-private-routes')->assertSuccessful();

        expect(is_link($disk->path('http.localhost/linked')))->toBeFalse()
            ->and(File::exists($target . '/kept.html'))->toBeTrue()
            ->and(File::exists($root . '/http.localhost/account/index.html'))->toBeFalse();
    } finally {
        File::deleteDirectory($root);
        File::deleteDirectory($target);
    }
});

it('fails closed when a static export is still present after its deletion, and keeps the purge owed', function (): void {
    $root = useStaticArtefactRoot();
    exportStaticArtefact($root, 'http.localhost/account/index.html');
    registerAccountRoute('/account', cacheOutsideApplication: true);
    chmod($root . '/http.localhost/account', 0555);

    try {
        $this->artisan('capell:html-cache:retire-private-routes')
            ->expectsOutputToContain('http.localhost/account/index.html (could not be deleted)')
            ->assertFailed();

        expect(File::exists($root . '/http.localhost/account/index.html'))->toBeTrue()
            ->and(owedWholeSitePurges())->toBe(1);
    } finally {
        chmod($root . '/http.localhost/account', 0755);
        File::deleteDirectory($root);
    }
});

it('counts a route whose controller fails with an HTTP error while its middleware is read as private', function (): void {
    Route::middleware('frontend.application:account')->get('/orders', [ControllerFailingWithHttpError::class, 'show']);

    expect(PrivateApplicationRoute::is(Route::getRoutes()->match(Request::create('http://localhost/orders'))))->toBeTrue();
});

it('counts a route as private on every lookup after its controller fails while its middleware is read', function (): void {
    Route::middleware('frontend.application:account')->get('/orders/{id}', [ControllerFailingToBuild::class, 'show']);

    expect(PrivateApplicationRoute::is(Route::getRoutes()->match(Request::create('http://localhost/orders/1'))))->toBeTrue()
        ->and(PrivateApplicationRoute::is(Route::getRoutes()->match(Request::create('http://localhost/orders/2'))))->toBeTrue();
});

it('retries a refused whole-site purge from the schedule until the provider confirms it', function (): void {
    seedSharedAccountCopy('/account');
    $provider = (new FakeEdgePurgeProvider)->rejectWhen(static fn (): bool => true);
    app()->instance(CachePurger::class, $provider);
    registerAccountRoute('/account', cacheOutsideApplication: true);

    // The deploy delivers inline: a refusing provider leaves the purge owed and the command fails.
    $this->artisan('capell:html-cache:retire-private-routes')
        ->expectsOutputToContain('still owed')
        ->assertFailed();

    expect(owedWholeSitePurges())->toBe(1);

    // Visitor traffic never retries it.
    $this->get('http://localhost/account')->assertOk();
    expect(pushedPurgeCount())->toBe(0);

    app()->instance(CachePurger::class, $provider = new FakeEdgePurgeProvider);
    $this->travel(DeliverPrivateRoutePurgesAction::RETRY_AFTER_MINUTES + 1)->minutes();
    $scheduled = collect(resolve(Schedule::class)->events())
        ->first(static fn ($event): bool => $event->description === 'capell-html-cache:deliver-private-route-purges');
    if (! $scheduled instanceof Event) {
        throw new LogicException('The private-route purge delivery must be scheduled.');
    }

    $scheduled->run(app());
    runPushedPurges();

    expect(owedWholeSitePurges())->toBe(0)
        ->and($provider->sentPurgeAll())->toBeTrue();

    // A later deploy with the same private routes purges nothing again.
    $this->artisan('capell:html-cache:retire-private-routes')->assertSuccessful();
    expect(pushedPurgeCount())->toBe(0);
});

it('gives a private-route purge job its retries and backoff', function (): void {
    $job = new JobDecorator(DeliverPrivateRoutePurgesAction::class, [1]);

    expect($job->tries)->toBe(5)
        ->and($job->backoff())->toBe([5, 30, 120, 300]);
});

it('fails the deploy and keeps the purge owed when the provider refuses on a sync queue', function (): void {
    // A real sync queue, as a deploy without a worker runs.
    config()->set('queue.default', 'sync');
    app()->forgetInstance('queue');
    Queue::clearResolvedInstances();
    seedSharedAccountCopy('/account');
    app()->instance(CachePurger::class, (new FakeEdgePurgeProvider)->rejectWhen(static fn (): bool => true));
    registerAccountRoute('/account', cacheOutsideApplication: true);

    $this->artisan('capell:html-cache:retire-private-routes')
        ->expectsOutputToContain('still owed')
        ->assertFailed();

    expect(owedWholeSitePurges())->toBe(1);
});

it('keeps the purge debt of a run interrupted part-way', function (): void {
    Storage::fake('page_cache', ['throw' => true]);
    seedSharedAccountCopy('/account');
    registerAccountRoute('/account', cacheOutsideApplication: true);
    $directory = Storage::disk('page_cache')->path('http.localhost');
    chmod($directory, 0555);

    try {
        $this->artisan('capell:html-cache:retire-private-routes')->assertFailed();
    } finally {
        chmod($directory, 0755);
    }

    expect(owedWholeSitePurges())->toBe(1);
});

it('retires an address that becomes private by a route constraint change alone', function (): void {
    $account = Route::middleware(['frontend.cache', 'frontend.application:account'])
        ->get('/account/{tab}', static fn (): Response => response('<main>Orders for this visitor</main>', 200, ['Content-Type' => 'text/html']))
        ->where('tab', 'settings');
    registerPublicGet('/account/{slug}');
    app()->instance(CachePurger::class, $provider = new FakeEdgePurgeProvider);

    $this->artisan('capell:html-cache:retire-private-routes')->assertSuccessful();
    seedSharedAccountCopy('/account/profile');
    expect(nonErrorPageCacheFiles())->not->toBe([]);

    // The URI is unchanged, but /account/profile is now answered by the private route.
    $account->where('tab', 'settings|profile');
    $this->artisan('capell:html-cache:retire-private-routes')->assertSuccessful();

    expect(nonErrorPageCacheFiles())->toBe([])
        ->and($provider->sentPurgeAll())->toBeTrue()
        ->and(owedWholeSitePurges())->toBe(0);
});

it('leaves a purge alone until the origin copies are confirmed gone, then delivers it', function (): void {
    app()->instance(CachePurger::class, $provider = new FakeEdgePurgeProvider);
    // Debt recorded, origin deletion not yet confirmed (the clear is still running or failed).
    $purge = HtmlCachePrivateRoutePurge::query()->create([
        'url' => RetirePrivateApplicationRoutesAction::PURGE_ALL_LABEL,
        'url_hash' => hash('sha256', RetirePrivateApplicationRoutesAction::PURGE_ALL_LABEL),
        'tags' => [],
        'attempts' => 0,
    ]);

    DeliverPrivateRoutePurgesAction::make()->asJob([$purge->id]);
    $scheduled = DeliverPrivateRoutePurgesAction::run();

    expect($provider->sentPurgeAll())->toBeFalse()
        ->and($scheduled['dispatched'])->toBe(0)
        ->and($purge->refresh()->purged_at)->toBeNull();

    $purge->update(['origin_cleared_at' => now()]);
    DeliverPrivateRoutePurgesAction::make()->asJob([$purge->id]);

    expect($provider->sentPurgeAll())->toBeTrue()
        ->and($purge->refresh()->purged_at)->not->toBeNull();
});

it('keeps a purge owed when a new deploy reopens it while an earlier worker is still delivering', function (): void {
    seedSharedAccountCopy('/account');
    registerAccountRoute('/account', cacheOutsideApplication: true);
    app()->instance(CachePurger::class, $provider = new FakeEdgePurgeProvider);
    $this->artisan('capell:html-cache:retire-private-routes')->assertSuccessful();
    $purge = HtmlCachePrivateRoutePurge::query()->firstOrFail();
    $purge->update(['purged_at' => null]);

    $ready = $purge->refresh();

    // A worker selected the ready debt; before it acknowledges, a new deploy reopens the debt.
    $provider->afterAccepted(static function () use ($ready): void {
        $ready->newQuery()->whereKey($ready->getKey())->update([
            'generation' => $ready->generation + 1,
            'origin_cleared_at' => null,
            'purged_at' => null,
        ]);
    });
    DeliverPrivateRoutePurgesAction::make()->asJob([$ready->id]);
    $row = $ready->refresh();

    expect($row->purged_at)->toBeNull()
        ->and($row->origin_cleared_at)->toBeNull();

    // The new deploy clears the origin; its inline delivery then purges the row and only then reports success.
    $provider->afterAccepted(static fn (): null => null);
    Cache::forget(RetirePrivateApplicationRoutesAction::FINGERPRINT_KEY);
    seedSharedAccountCopy('/account');
    $this->artisan('capell:html-cache:retire-private-routes')->assertSuccessful();

    expect(owedWholeSitePurges())->toBe(0)
        ->and(nonErrorPageCacheFiles())->toBe([]);
});
