<?php

declare(strict_types=1);

use Capell\Core\Events\FrontendSurrogateKeysInvalidated;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Models\Translation;
use Capell\Frontend\Support\Routing\FrontendRouteMiddlewareRegistry;
use Capell\HtmlCache\Actions\ClaimStaleCachedUrlAction;
use Capell\HtmlCache\Actions\ClearCachedUrlAction;
use Capell\HtmlCache\Actions\ClearCachedUrlsForModelAction;
use Capell\HtmlCache\Actions\MarkCachedUrlsForModelStaleAction;
use Capell\HtmlCache\Actions\MarkCachedUrlStaleAction;
use Capell\HtmlCache\Actions\RecordCachedModelUrlsAction;
use Capell\HtmlCache\Actions\RefreshCachedUrlAtomicallyAction;
use Capell\HtmlCache\Actions\ResolveCachedUrlsForModelAction;
use Capell\HtmlCache\Actions\ResolveCachedUrlsForSurrogateKeysAction;
use Capell\HtmlCache\Http\Middleware\EnsureModelEventsRegistered;
use Capell\HtmlCache\Http\Middleware\HtmlCacheMiddleware;
use Capell\HtmlCache\Jobs\RegisterCachedModelUrlsJob;
use Capell\HtmlCache\Models\CachedModelUrl;
use Capell\HtmlCache\Models\StaleCachedUrl;
use Capell\HtmlCache\Support\Cache\HtmlCachePathResolver;
use Capell\HtmlCache\Support\Cache\HtmlCachePublicationGuard;
use Capell\HtmlCache\Support\ModelServing\RetrievedModelStore;
use Capell\HtmlCache\Tests\HtmlCacheTestCase;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Eloquent\Model as EloquentModel;
use Illuminate\Database\Eloquent\Relations\MorphPivot;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Pipeline\Pipeline;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

require_once __DIR__ . '/../Support/CachedModelUrlsTestSupport.php';

uses(HtmlCacheTestCase::class);

/**
 * @return array{SiteDomain, Page}
 */
function htmlCacheCreateDomainAndPage(string $domain = 'example.test'): array
{
    $result = EloquentModel::withoutEvents(function () use ($domain): array {
        $siteDomain = SiteDomain::factory()->create([
            'scheme' => 'https',
            'domain' => $domain,
            'path' => null,
            'site_id' => Site::factory()->state([
                'uuid' => (string) Str::uuid(),
            ]),
        ]);

        return [
            $siteDomain,
            Page::factory()
                ->recycle($siteDomain->site)
                ->withTranslations()
                ->create(),
        ];
    });

    [$siteDomain, $page] = $result;

    throw_unless($siteDomain instanceof SiteDomain, RuntimeException::class, 'Expected site domain fixture.');
    throw_unless($page instanceof Page, RuntimeException::class, 'Expected page fixture.');

    return [$siteDomain, $page];
}

function htmlCacheCreateCachedModelUrl(string $url, SiteDomain $siteDomain, Page $page): CachedModelUrl
{
    return CachedModelUrl::query()->create([
        'url' => $url,
        'url_hash' => CachedModelUrl::hashUrl($url),
        'path' => '/about',
        'site_id' => $siteDomain->site_id,
        'site_domain_id' => $siteDomain->getKey(),
        'language_id' => $siteDomain->language_id,
        'cacheable_type' => $page->getMorphClass(),
        'cacheable_id' => $page->getKey(),
        'cached_at' => now(),
        'last_seen_at' => now(),
    ]);
}

/**
 * @return array<string, array<int, int|string>>
 */
function htmlCacheModelMap(EloquentModel ...$models): array
{
    $map = [];

    foreach ($models as $model) {
        $key = $model->getKey();

        throw_unless(is_int($key) || is_string($key), RuntimeException::class, 'Expected model key to be scalar.');

        $map[$model->getMorphClass()][] = $key;
    }

    return $map;
}

it('ignores morph pivot relations when tracking rendered models', function (): void {
    Relation::requireMorphMap();

    $page = new Page;
    $page->id = 123;
    $page->exists = true;

    $pivot = new MorphPivot;
    $pivot->setRawAttributes(['tag_id' => 1], true);
    $pivot->exists = true;

    $page->setRelation('pivot', $pivot);

    $store = new RetrievedModelStore;
    $store->track($page);

    expect($store->tracked($page->getMorphClass()))->toBe(1);
});

it('records cache dependencies and preserves links omitted by a later render', function (): void {
    [$siteDomain, $page] = htmlCacheCreateDomainAndPage();
    $translation = $page->translations()->first();
    throw_unless($translation instanceof Translation, RuntimeException::class, 'Expected page translation fixture.');

    $url = 'https://example.test/about';
    RecordCachedModelUrlsAction::run($url, htmlCacheModelMap($page, $translation, $siteDomain));
    $records = CachedModelUrl::query()->where('url', $url);

    expect($records->pluck('cacheable_type')->all())
        ->toEqualCanonicalizing([$page->getMorphClass(), $translation->getMorphClass(), $siteDomain->getMorphClass()])
        ->and((clone $records)->firstOrFail())
        ->site_id->toBe($siteDomain->site_id)
        ->site_domain_id->toBe($siteDomain->getKey())
        ->language_id->toBe($siteDomain->language_id)
        ->path->toBe('/about');

    $deleteQueryCount = 0;
    DB::listen(function (QueryExecuted $query) use (&$deleteQueryCount): void {
        if (str_contains($query->sql, 'cached_model_urls')
            && str_starts_with(strtolower(ltrim($query->sql)), 'delete')) {
            $deleteQueryCount++;
        }
    });

    // Cached render data can omit a dependency that the URL still shows.
    RecordCachedModelUrlsAction::run($url, htmlCacheModelMap($page));

    expect($records->pluck('cacheable_type')->all())
        ->toEqualCanonicalizing([$page->getMorphClass(), $translation->getMorphClass(), $siteDomain->getMorphClass()])
        ->and($deleteQueryCount)->toBe(0);
});

it('records rendered models with bounded cached-url queries', function (): void {
    [$siteDomain, $page] = htmlCacheCreateDomainAndPage();
    $translation = $page->translations()->first();

    expect($translation)->toBeInstanceOf(Translation::class);
    throw_unless($translation instanceof Translation, RuntimeException::class, 'Expected page translation fixture.');

    $queryCount = 0;
    DB::listen(function (QueryExecuted $query) use (&$queryCount): void {
        if (str_contains($query->sql, 'cached_model_urls')) {
            $queryCount++;
        }
    });

    RecordCachedModelUrlsAction::run(
        'https://example.test/about',
        htmlCacheModelMap($page, $translation),
    );

    // One read of the existing rows and one upsert; links are never pruned per render.
    expect($queryCount)->toBe(2);
});

it('configures cached model url registration retries and backoff', function (): void {
    $job = new RegisterCachedModelUrlsJob('https://example.test/about', []);

    expect($job->tries)->toBe(5)
        ->and($job->backoff())->toBe([1, 5, 15, 30]);
});

it('still notes a page from a job that an earlier version put in the queue', function (): void {
    $page = Page::factory()->withTranslations()->createOne();
    // What an earlier version stored in the queue says nothing of the withdrawals before the page was made.
    $queued = array_filter(
        new RegisterCachedModelUrlsJob('https://example.test/about', [$page->getMorphClass() => [$page->id]], CarbonImmutable::now())->__serialize(),
        static fn (string $name): bool => ! str_ends_with($name, 'withdrawalsBefore'),
        ARRAY_FILTER_USE_KEY,
    );
    $job = new ReflectionClass(RegisterCachedModelUrlsJob::class)->newInstanceWithoutConstructor();
    $job->__unserialize($queued);
    $this->travel(10)->seconds();

    $job->handle();

    expect(CachedModelUrl::query()->where('url', 'https://example.test/about')->pluck('cacheable_id')->all())->toBe([$page->id]);
});

it('clears cached files and table rows for a url', function (): void {
    Storage::fake('page_cache');

    $siteDomain = SiteDomain::factory()->create([
        'scheme' => 'https',
        'domain' => 'example.test',
        'path' => null,
    ]);
    $page = Page::factory()
        ->recycle($siteDomain->site)
        ->withTranslations()
        ->create();
    $url = 'https://example.test/about';
    $cachePath = resolve(HtmlCachePathResolver::class)->pathForUrl('/about', $siteDomain);
    $errorCachePath = resolve(HtmlCachePathResolver::class)->pathForUrl('/about', $siteDomain, error: true);

    Storage::disk('page_cache')->put($cachePath, 'cached page');
    Storage::disk('page_cache')->put($errorCachePath, 'cached error page');
    CachedModelUrl::query()->create([
        'url' => $url,
        'url_hash' => CachedModelUrl::hashUrl($url),
        'path' => '/about',
        'site_id' => $siteDomain->site_id,
        'site_domain_id' => $siteDomain->getKey(),
        'language_id' => $siteDomain->language_id,
        'cacheable_type' => $page->getMorphClass(),
        'cacheable_id' => $page->getKey(),
        'cached_at' => now(),
        'last_seen_at' => now(),
    ]);

    expect(ClearCachedUrlAction::run($url))->toBeTrue()
        ->and(Storage::disk('page_cache')->exists($cachePath))->toBeFalse()
        ->and(Storage::disk('page_cache')->exists($errorCachePath))->toBeFalse()
        ->and(CachedModelUrl::query()->where('url', $url)->exists())->toBeFalse();
});

it('takes stored pages away when a page or an address comes or goes, without a queue worker', function (): void {
    Storage::fake('page_cache');
    $siteDomain = SiteDomain::factory()->create([
        'scheme' => 'https',
        'domain' => 'durable-invalidation.test',
        'path' => null,
    ]);
    Queue::fake();
    $disk = Storage::disk('page_cache');
    $home = resolve(HtmlCachePathResolver::class)->pathForUrl('/', $siteDomain);
    $address = resolve(HtmlCachePathResolver::class)->pathForUrl('/durable', $siteDomain);

    // A new page can show anywhere, in a menu or a list.
    $disk->put($home, 'home page without the new page');
    $page = Page::factory()
        ->recycle($siteDomain->site)
        ->withTranslations()
        ->create();
    $disk->assertMissing($home);

    $disk->put($address, 'not found');

    $pageUrl = PageUrl::factory()
        ->for($siteDomain->site)
        ->for($siteDomain->language)
        ->page($page)
        ->create([
            'url' => '/durable',
        ]);
    $disk->assertMissing($address);

    $disk->put($address, 'the page');

    $pageUrl->delete();
    $disk->assertMissing($address);
});

it('clears cached files and table rows for invalidated site surrogate keys', function (): void {
    Storage::fake('page_cache');

    [$firstSiteDomain, $firstPage] = htmlCacheCreateDomainAndPage();
    [$secondSiteDomain, $secondPage] = htmlCacheCreateDomainAndPage('other.test');

    $firstUrl = 'https://example.test/about';
    $secondUrl = 'https://other.test/about';
    $firstCachePath = resolve(HtmlCachePathResolver::class)->pathForUrl('/about', $firstSiteDomain);
    $secondCachePath = resolve(HtmlCachePathResolver::class)->pathForUrl('/about', $secondSiteDomain);

    Storage::disk('page_cache')->put($firstCachePath, 'first cached page');
    Storage::disk('page_cache')->put($secondCachePath, 'second cached page');

    htmlCacheCreateCachedModelUrl($firstUrl, $firstSiteDomain, $firstPage);
    htmlCacheCreateCachedModelUrl($secondUrl, $secondSiteDomain, $secondPage);

    event(new FrontendSurrogateKeysInvalidated(['site-' . $firstSiteDomain->site_id]));

    expect(Storage::disk('page_cache')->exists($firstCachePath))->toBeFalse()
        ->and(CachedModelUrl::query()->where('url', $firstUrl)->exists())->toBeFalse()
        ->and(Storage::disk('page_cache')->exists($secondCachePath))->toBeTrue()
        ->and(CachedModelUrl::query()->where('url', $secondUrl)->exists())->toBeTrue();
});

it('keeps cached HTML when a language or a translation without a route is created', function (): void {
    Storage::fake('page_cache');

    [$siteDomain, $page] = htmlCacheCreateDomainAndPage();
    $url = 'https://example.test/about';
    $cachePath = resolve(HtmlCachePathResolver::class)->pathForUrl('/about', $siteDomain);
    Storage::disk('page_cache')->put($cachePath, 'cached page');
    $record = htmlCacheCreateCachedModelUrl($url, $siteDomain, $page);

    $language = Language::factory()->create();

    expect(Storage::disk('page_cache')->get($cachePath))->toBe('cached page')
        ->and(CachedModelUrl::query()->whereKey($record->getKey())->exists())->toBeTrue();

    Translation::factory()->translatable($page)->language($language)->create();

    expect(Storage::disk('page_cache')->get($cachePath))->toBe('cached page')
        ->and(CachedModelUrl::query()->whereKey($record->getKey())->exists())->toBeTrue();
});

it('marks model cached urls stale in scheduled invalidation mode without deleting the current cache', function (): void {
    Storage::fake('page_cache');
    config()->set('capell-html-cache.invalidation.mode', 'scheduled');

    [$siteDomain, $page] = htmlCacheCreateDomainAndPage();
    $url = 'https://example.test/about';
    $cachePath = resolve(HtmlCachePathResolver::class)->pathForUrl('/about', $siteDomain);

    Storage::disk('page_cache')->put($cachePath, 'old cached page');
    htmlCacheCreateCachedModelUrl($url, $siteDomain, $page);

    $page->update(['name' => 'Updated page']);

    expect(Storage::disk('page_cache')->exists($cachePath))->toBeTrue()
        ->and(Storage::disk('page_cache')->get($cachePath))->toBe('old cached page')
        ->and(CachedModelUrl::query()->where('url', $url)->exists())->toBeTrue()
        ->and(StaleCachedUrl::query()->where('url', $url)->first())
        ->not->toBeNull()
        ->status->toBe(StaleCachedUrl::STATUS_PENDING)
        ->cache_path->toBe($cachePath);
});

it('marks cached urls stale for a model from the cache map', function (): void {
    Storage::fake('page_cache');

    [$siteDomain, $page] = htmlCacheCreateDomainAndPage();
    $url = 'https://example.test/about';
    $urlHash = CachedModelUrl::hashUrl($url);

    CachedModelUrl::query()->create([
        'url' => $url,
        'url_hash' => $urlHash,
        'path' => '/about',
        'site_id' => $siteDomain->site_id,
        'site_domain_id' => $siteDomain->getKey(),
        'language_id' => $siteDomain->language_id,
        'cacheable_type' => $page->getMorphClass(),
        'cacheable_id' => $page->getKey(),
        'cached_at' => now(),
        'last_seen_at' => now(),
    ]);
    StaleCachedUrl::query()->create([
        'url' => $url,
        'url_hash' => $urlHash,
        'path' => '/about',
        'stale_key' => StaleCachedUrl::staleKey($urlHash, $siteDomain->site_id, $siteDomain->id, '/about'),
        'site_id' => $siteDomain->site_id,
        'site_domain_id' => $siteDomain->getKey(),
        'language_id' => $siteDomain->language_id,
        'reason' => 'previous_failure',
        'status' => StaleCachedUrl::STATUS_FAILED,
        'attempts' => 4,
        'failed_at' => now()->subMinutes(6),
    ]);

    expect(MarkCachedUrlsForModelStaleAction::run($page))->toBe(1)
        ->and(StaleCachedUrl::query()->where('url', $url)->first())
        ->status->toBe(StaleCachedUrl::STATUS_PENDING)
        ->attempts->toBe(0);
});

it('clears only the selected site scope when clearing a cached model url row', function (): void {
    Storage::fake('page_cache');

    [$firstSiteDomain, $firstPage] = htmlCacheCreateDomainAndPage('first.test');
    [$secondSiteDomain, $secondPage] = htmlCacheCreateDomainAndPage('second.test');
    $url = 'https://shared.test/about';
    $firstCachePath = resolve(HtmlCachePathResolver::class)->pathForUrl('/about', $firstSiteDomain);
    $secondCachePath = resolve(HtmlCachePathResolver::class)->pathForUrl('/about', $secondSiteDomain);

    Storage::disk('page_cache')->put($firstCachePath, 'first cached page');
    Storage::disk('page_cache')->put($secondCachePath, 'second cached page');

    $firstCachedModelUrl = CachedModelUrl::query()->create([
        'url' => $url,
        'url_hash' => CachedModelUrl::hashUrl($url),
        'path' => '/about',
        'site_id' => $firstSiteDomain->site_id,
        'site_domain_id' => $firstSiteDomain->getKey(),
        'language_id' => $firstSiteDomain->language_id,
        'cacheable_type' => $firstPage->getMorphClass(),
        'cacheable_id' => $firstPage->getKey(),
        'cached_at' => now(),
        'last_seen_at' => now(),
    ]);
    $secondCachedModelUrl = CachedModelUrl::query()->create([
        'url' => $url,
        'url_hash' => CachedModelUrl::hashUrl($url),
        'path' => '/about',
        'site_id' => $secondSiteDomain->site_id,
        'site_domain_id' => $secondSiteDomain->getKey(),
        'language_id' => $secondSiteDomain->language_id,
        'cacheable_type' => $secondPage->getMorphClass(),
        'cacheable_id' => $secondPage->getKey(),
        'cached_at' => now(),
        'last_seen_at' => now(),
    ]);

    expect(ClearCachedUrlAction::run($firstCachedModelUrl))->toBeTrue()
        ->and(Storage::disk('page_cache')->exists($firstCachePath))->toBeFalse()
        ->and(Storage::disk('page_cache')->exists($secondCachePath))->toBeTrue()
        ->and(CachedModelUrl::query()->whereKey($firstCachedModelUrl->getKey())->exists())->toBeFalse()
        ->and(CachedModelUrl::query()->whereKey($secondCachedModelUrl->getKey())->exists())->toBeTrue();
});

it('keeps the newer sighting of every record on a page with more records than one query part', function (): void {
    $url = 'https://example.test/showcase';
    $newer = CarbonImmutable::parse('2026-01-02 12:00:00');
    $older = $newer->subHour();

    RecordCachedModelUrlsAction::run($url, ['page' => range(1, 1_100)], $newer);
    RecordCachedModelUrlsAction::run($url, ['page' => range(1, 1_200)], $older);

    $records = CachedModelUrl::query()->where('url', $url);

    expect((clone $records)->where('last_seen_at', $newer)->count())->toBe(1_100)
        ->and((clone $records)->where('last_seen_at', $older)->min('cacheable_id'))->toBe(1_101)
        ->and((clone $records)->where('last_seen_at', $older)->count())->toBe(100);
});

it('does not carry the records of a page that could not be noted into the next page', function (): void {
    [$siteDomain, $page] = htmlCacheCreateDomainAndPage();
    $request = Request::create('https://example.test/first');
    $request->attributes->set(HtmlCacheMiddleware::SYNTHETIC_RENDER_ATTRIBUTE, true);

    app()->instance('request', $request);
    $store = new RetrievedModelStore;

    $database = new class
    {
        public bool $refuses = true;
    };
    DB::beforeExecuting(static function (string $query) use ($database): void {
        throw_if($database->refuses && str_contains($query, 'cached_model_urls'), RuntimeException::class, 'The database refused the records.');
    });
    $store->track($page);
    expect(fn () => $store->flushToUrl('https://example.test/first'))->toThrow(RuntimeException::class, 'The database refused the records.');
    $database->refuses = false;

    $store->track($siteDomain->withoutRelations());
    $store->flushToUrl('https://example.test/second');

    expect(CachedModelUrl::query()->where('url', 'https://example.test/second')->pluck('cacheable_type')->all())
        ->toContain($siteDomain->getMorphClass())
        ->not->toContain($page->getMorphClass());
});

it('keeps a page visited right after a change, and not one that was being made during it', function (bool $changesDuringTheRender): void {
    Storage::fake('page_cache');
    config()->set('capell-html-cache.model_event_registration_mode', 'sync');
    bindHtmlCacheFrontendContext();
    [, $page] = htmlCacheCreateDomainAndPage();
    $url = 'https://example.test/about';
    $guard = resolve(HtmlCachePublicationGuard::class);
    $change = static fn () => $guard->fence([], [HtmlCachePublicationGuard::modelKey($page->getMorphClass(), $page->id)]);
    $change();

    $request = Request::create($url);
    app()->instance('request', $request);
    $guard->capture($request);
    resolve(EnsureModelEventsRegistered::class)->handle($request, static function () use ($page, $change, $changesDuringTheRender): SymfonyResponse {
        resolve(RetrievedModelStore::class)->track($page->withoutRelations());
        if ($changesDuringTheRender) {
            $change();
        }

        return new SymfonyResponse('page');
    });

    expect(CachedModelUrl::query()->where('url', $url)->exists())->toBe(! $changesDuringTheRender);
})->with(['changed before' => [false], 'changed during' => [true]]);

it('notes only what a refreshed page shows, not what the process read before it', function (): void {
    Storage::fake('page_cache');
    bindHtmlCacheFrontendContext();
    [$siteDomain, $page] = htmlCacheCreateDomainAndPage();
    $url = 'https://example.test/about';
    $kernel = Mockery::mock(Kernel::class);
    $kernel->shouldReceive('handle')->once()->andReturnUsing(static fn (Request $request): SymfonyResponse => resolve(HtmlCacheMiddleware::class)
        ->handle($request, static fn (): mixed => resolve(EnsureModelEventsRegistered::class)->handle($request, static function () use ($page): SymfonyResponse {
            resolve(RetrievedModelStore::class)->track($page->withoutRelations());

            return response('<main>About</main>', 200, ['Content-Type' => 'text/html', 'Cache-Control' => 'public']);
        })));
    $kernel->shouldReceive('terminate')->once();
    app()->instance(Kernel::class, $kernel);
    MarkCachedUrlStaleAction::run($url);
    $stale = StaleCachedUrl::query()->where('url', $url)->sole();
    expect(ClaimStaleCachedUrlAction::run($stale))->toBeTrue();

    resolve(RetrievedModelStore::class)->track($siteDomain->withoutRelations());
    RefreshCachedUrlAtomicallyAction::run($stale->refresh());

    expect(CachedModelUrl::query()->where('url', $url)->pluck('cacheable_type')->unique()->all())->toBe([$page->getMorphClass()]);
});

it('registers html cache middleware into the real frontend route middleware stack', function (): void {
    $route = Route::getRoutes()->getByName('capell-frontend.page');

    expect($route)->not->toBeNull();

    throw_if($route === null, RuntimeException::class, 'Expected frontend route to be registered.');

    // The route only names the `capell-frontend` group; the stack lives in the group.
    $middleware = collect($route->gatherMiddleware())
        ->flatMap(static fn (mixed $name): array => is_string($name) ? (Route::getMiddlewareGroups()[$name] ?? [$name]) : [$name])
        ->values()
        ->all();
    $frontendCachePosition = array_search('frontend.cache', $middleware, true);
    $webPosition = array_search('web', $middleware, true);
    $frontendResolvePosition = array_search('frontend.resolve', $middleware, true);
    $modelEventsPosition = array_search('frontend.model_events', $middleware, true);
    $anonymousCacheableRenderPosition = array_search('frontend.anonymous_cacheable_render', $middleware, true);

    assert(is_int($frontendCachePosition));
    assert(is_int($webPosition));
    assert(is_int($frontendResolvePosition));
    assert(is_int($modelEventsPosition));
    assert(is_int($anonymousCacheableRenderPosition));

    expect($middleware)
        ->toContain('frontend.cache')
        ->toContain('frontend.model_events')
        ->toContain('frontend.no_session_cookies_on_cache')
        ->and(array_search('frontend.model_events_start', $middleware, true))
        ->toBeLessThan($frontendResolvePosition)
        ->and($frontendCachePosition)
        ->toBeGreaterThan($webPosition)
        ->and($frontendCachePosition)
        ->toBeLessThan($frontendResolvePosition)
        ->and($modelEventsPosition)
        ->toBeGreaterThan($anonymousCacheableRenderPosition);
});

/*
 * Under php-fpm each visit is a new process, as this test is: nothing listens to models yet. The page is looked up
 * before most of the stack runs.
 */
it('notes the page itself and its translation on the first visit of a process', function (): void {
    [, $page] = htmlCacheCreateDomainAndPage();
    $url = 'https://example.test/about';
    $request = Request::create($url);
    app()->instance('request', $request);
    $lookup = static function (Request $request, Closure $next) use ($page): mixed {
        Page::query()->with('translation')->findOrFail($page->getKey());

        return $next($request);
    };
    $stack = array_filter(
        resolve(FrontendRouteMiddlewareRegistry::class)->all(),
        static fn (string $name): bool => in_array($name, ['frontend.model_events_start', 'frontend.resolve', 'frontend.model_events'], true),
    );
    $aliases = Route::getMiddleware();

    resolve(Pipeline::class)
        ->send($request)
        ->through(array_map(static fn (string $name): Closure|string => $name === 'frontend.resolve' ? $lookup : $aliases[$name], array_values($stack)))
        ->then(static fn (): SymfonyResponse => response('<main>About</main>'));
    resolve(DeferredCallbackCollection::class)->invoke();

    $noted = CachedModelUrl::query()->where('url', $url)->get()->map(static fn (CachedModelUrl $row): string => $row->cacheable_type . ':' . $row->cacheable_id)->all();
    $translation = $page->translations()->sole();

    expect($noted)->toContain($page->getMorphClass() . ':' . $page->id, $translation->getMorphClass() . ':' . $translation->id);
});

it('clears stale cached url rows when the url no longer resolves to a site domain', function (): void {
    [$siteDomain, $page] = htmlCacheCreateDomainAndPage();
    $url = 'https://old-domain.test/about';

    $cachedUrl = CachedModelUrl::query()->create([
        'url' => $url,
        'url_hash' => CachedModelUrl::hashUrl($url),
        'path' => '/about',
        'site_id' => $siteDomain->site_id,
        'site_domain_id' => $siteDomain->getKey(),
        'language_id' => $siteDomain->language_id,
        'cacheable_type' => $page->getMorphClass(),
        'cacheable_id' => $page->getKey(),
        'cached_at' => now(),
        'last_seen_at' => now(),
    ]);

    expect(ClearCachedUrlAction::run($url))->toBeFalse()
        ->and($cachedUrl->fresh())->not->toBeNull();

    expect(ClearCachedUrlAction::run($cachedUrl))->toBeTrue()
        ->and(CachedModelUrl::query()->where('url', $url)->exists())->toBeFalse();
});

it('clears historical cached files from stored rows when the url no longer resolves', function (): void {
    Storage::fake('page_cache');

    [$siteDomain, $page] = htmlCacheCreateDomainAndPage('old-domain.test');
    $url = 'https://missing-domain.test/about';
    $cachePath = resolve(HtmlCachePathResolver::class)->pathForUrl('/about', $siteDomain);

    Storage::disk('page_cache')->put($cachePath, 'stale cached page');
    $cachedUrl = CachedModelUrl::query()->create([
        'url' => $url,
        'url_hash' => CachedModelUrl::hashUrl($url),
        'path' => '/about',
        'site_id' => $siteDomain->site_id,
        'site_domain_id' => $siteDomain->getKey(),
        'language_id' => $siteDomain->language_id,
        'cacheable_type' => $page->getMorphClass(),
        'cacheable_id' => $page->getKey(),
        'cached_at' => now(),
        'last_seen_at' => now(),
    ]);

    expect(ClearCachedUrlAction::run($url))->toBeFalse()
        ->and($cachedUrl->fresh())->not->toBeNull();

    expect(ClearCachedUrlAction::run($cachedUrl))->toBeTrue()
        ->and(Storage::disk('page_cache')->exists($cachePath))->toBeFalse()
        ->and(CachedModelUrl::query()->where('url', $url)->exists())->toBeFalse();
});

it('clears cached urls for a deleted model without restoring the model from the queue', function (): void {
    Storage::fake('page_cache');

    $siteDomain = SiteDomain::factory()->create([
        'scheme' => 'https',
        'domain' => 'example.test',
        'path' => null,
    ]);
    $page = Page::factory()
        ->recycle($siteDomain->site)
        ->withTranslations()
        ->create();
    $morphClass = $page->getMorphClass();
    $pageKey = (int) $page->getKey();
    $url = 'https://example.test/deleted-model';

    CachedModelUrl::query()->create([
        'url' => $url,
        'url_hash' => CachedModelUrl::hashUrl($url),
        'path' => '/deleted-model',
        'site_id' => $siteDomain->site_id,
        'site_domain_id' => $siteDomain->getKey(),
        'language_id' => $siteDomain->language_id,
        'cacheable_type' => $morphClass,
        'cacheable_id' => $pageKey,
        'cached_at' => now(),
        'last_seen_at' => now(),
    ]);

    DB::table('pages')->where('id', $pageKey)->delete();

    expect(ClearCachedUrlsForModelAction::dispatchSync($morphClass, $pageKey))->toBe(0)
        ->and(CachedModelUrl::query()->where('url', $url)->exists())->toBeFalse();
});

it('clears cached urls for a page and other urls that recorded the page as a dependency', function (): void {
    Storage::fake('page_cache');

    $siteDomain = SiteDomain::factory()->create([
        'scheme' => 'https',
        'domain' => 'example.test',
        'path' => null,
    ]);
    $page = Page::factory()
        ->recycle($siteDomain->site)
        ->withTranslations()
        ->create([
            'visible_from' => now()->subDay(),
            'visible_until' => null,
        ]);
    $ownUrl = 'https://example.test/unpublished-page';
    $dependentUrl = 'https://example.test/page-that-uses-unpublished-page';
    $ownCachePath = resolve(HtmlCachePathResolver::class)->pathForUrl('/unpublished-page', $siteDomain);
    $dependentCachePath = resolve(HtmlCachePathResolver::class)->pathForUrl('/page-that-uses-unpublished-page', $siteDomain);

    Storage::disk('page_cache')->put($ownCachePath, 'cached unpublished page');
    Storage::disk('page_cache')->put($dependentCachePath, 'cached dependent page');

    foreach ([
        [$ownUrl, '/unpublished-page'],
        [$dependentUrl, '/page-that-uses-unpublished-page'],
    ] as [$url, $path]) {
        CachedModelUrl::query()->create([
            'url' => $url,
            'url_hash' => CachedModelUrl::hashUrl($url),
            'path' => $path,
            'site_id' => $siteDomain->site_id,
            'site_domain_id' => $siteDomain->getKey(),
            'language_id' => $siteDomain->language_id,
            'cacheable_type' => $page->getMorphClass(),
            'cacheable_id' => $page->getKey(),
            'cached_at' => now(),
            'last_seen_at' => now(),
        ]);
    }

    $page->visible_until = now();
    $page->save();

    expect(Storage::disk('page_cache')->exists($ownCachePath))->toBeFalse()
        ->and(Storage::disk('page_cache')->exists($dependentCachePath))->toBeFalse()
        ->and(CachedModelUrl::query()->whereIn('url', [$ownUrl, $dependentUrl])->exists())->toBeFalse();
});

it('clears a draft 404 cache file when the page is published', function (): void {
    Storage::fake('page_cache');

    $siteDomain = SiteDomain::factory()->create([
        'scheme' => 'https',
        'domain' => 'example.test',
        'path' => null,
    ]);
    $page = Page::factory()
        ->recycle($siteDomain->site)
        ->withTranslations()
        ->create();
    PageUrl::factory()->create([
        'site_id' => $siteDomain->site_id,
        'language_id' => $siteDomain->language_id,
        'pageable_type' => $page->getMorphClass(),
        'pageable_id' => $page->getKey(),
        'url' => '/draft-page',
    ]);
    $errorCachePath = resolve(HtmlCachePathResolver::class)->pathForUrl('/draft-page', $siteDomain, error: true);

    Storage::disk('page_cache')->put($errorCachePath, 'cached draft 404');

    expect(CachedModelUrl::query()->count())->toBe(0)
        ->and(ClearCachedUrlsForModelAction::run($page))->toBeGreaterThan(0)
        ->and(Storage::disk('page_cache')->exists($errorCachePath))->toBeFalse();
});

it('resolves the same distinct cache scope as clearing without mutating tracked entries', function (): void {
    Storage::fake('page_cache');
    [$siteDomain, $page] = htmlCacheCreateDomainAndPage();
    $pageUrl = EloquentModel::withoutEvents(fn (): PageUrl => PageUrl::factory()->create([
        'site_id' => $siteDomain->site_id,
        'language_id' => $siteDomain->language_id,
        'pageable_type' => $page->getMorphClass(),
        'pageable_id' => $page->getKey(),
        'url' => '/fallback',
    ]));
    $trackedUrls = ['https://example.test/one', 'https://example.test/two', 'https://example.test/three'];

    foreach ($trackedUrls as $url) {
        htmlCacheCreateCachedModelUrl($url, $siteDomain, $page);
    }

    $before = CachedModelUrl::query()->get()->toArray();
    $writes = [];
    DB::listen(function (QueryExecuted $query) use (&$writes): void {
        if (preg_match('/^\s*(insert|update|delete|replace)\b/i', $query->sql) === 1) {
            $writes[] = $query->sql;
        }
    });
    $urls = ResolveCachedUrlsForModelAction::run($page);

    expect($urls->all())->toBe([...$trackedUrls, $pageUrl->fullUrl()])
        ->and(ResolveCachedUrlsForModelAction::run($page, includePageUrls: false)->all())->toBe($trackedUrls)
        ->and(ResolveCachedUrlsForModelAction::run($page->getMorphClass(), $page->id)->all())->toBe($urls->all())
        ->and(CachedModelUrl::query()->get()->toArray())->toBe($before)
        ->and(ResolveCachedUrlsForSurrogateKeysAction::run(['site-' . $siteDomain->site_id, 'page-' . $page->id, 'unknown-key'])->sort()->values()->all())->toBe($urls->sort()->values()->all())
        ->and(ResolveCachedUrlsForSurrogateKeysAction::run(['site-' . $siteDomain->site_id])->all())->toBe($trackedUrls)
        ->and($writes)->toBe([]);

    foreach ($urls as $url) {
        $cachePath = resolve(HtmlCachePathResolver::class)->pathForRequestUrl($url, $siteDomain);
        Storage::disk('page_cache')->put($cachePath, 'cached response');
    }

    expect(ClearCachedUrlsForModelAction::run($page))->toBe(4)
        ->and(CachedModelUrl::query()->count())->toBe(0);

    foreach ($urls as $url) {
        $cachePath = resolve(HtmlCachePathResolver::class)->pathForRequestUrl($url, $siteDomain);
        expect(Storage::disk('page_cache')->exists($cachePath))->toBeFalse();
    }
});

it('deduplicates a page URL already present in tracked cache URLs', function (): void {
    [$siteDomain, $page] = htmlCacheCreateDomainAndPage();
    $pageUrl = EloquentModel::withoutEvents(fn (): PageUrl => PageUrl::factory()->create([
        'site_id' => $siteDomain->site_id,
        'language_id' => $siteDomain->language_id,
        'pageable_type' => $page->getMorphClass(),
        'pageable_id' => $page->getKey(),
        'url' => '/tracked',
    ]));
    htmlCacheCreateCachedModelUrl($pageUrl->fullUrl(), $siteDomain, $page);

    expect(ResolveCachedUrlsForModelAction::run($page)->all())->toBe([$pageUrl->fullUrl()]);
});

it('takes every stored page away when a trashed page is restored', function (): void {
    Storage::fake('page_cache');
    $siteDomain = SiteDomain::factory()->create([
        'scheme' => 'https',
        'domain' => 'restored-page.test',
        'path' => null,
    ]);

    $page = Page::factory()
        ->recycle($siteDomain->site)
        ->withTranslations()
        ->create();

    $page->delete();

    Queue::fake();
    $home = resolve(HtmlCachePathResolver::class)->pathForUrl('/', $siteDomain);
    Storage::disk('page_cache')->put($home, 'home page without the restored page');

    $page->restore();

    Storage::disk('page_cache')->assertMissing($home);
});
