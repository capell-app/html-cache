<?php

declare(strict_types=1);

use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Support\Cache\CapellCacheManager;
use Capell\Core\Support\Marketplace\InstallReceipts;
use Capell\Frontend\Contracts\FrontendContextReader;
use Capell\Frontend\Facades\Frontend;
use Capell\HtmlCache\Http\Middleware\EnsureModelEventsRegistered;
use Capell\HtmlCache\Jobs\WarmPageUrlBatchJob;
use Capell\HtmlCache\Support\ModelServing\RetrievedModelStore;
use Capell\HtmlCache\Support\StaticSite\PageDrawScope;
use Capell\HtmlCache\Support\StaticSite\StaticSiteExtensionRegistry;
use Capell\HtmlCache\Support\StaticSite\StaticSiteGenerator;
use Capell\HtmlCache\Tests\HtmlCacheTestCase;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Mechanisms\FrontendAssets\FrontendAssets;
use Symfony\Component\HttpFoundation\Response;

uses(HtmlCacheTestCase::class);

/** What one page may leave behind in a process that draws many. A page of a real site left 1.7 to 2.7 MB. */
const WARM_UP_KILOBYTES_KEPT_PER_PAGE = 64;

/** A site whose $pages pages are public and not stored yet. */
function warmUpSite(int $pages): SiteDomain
{
    config([
        'capell-html-cache.static_generation.internal_requests' => true,
        // The test's own store lives in memory; the copies this is about are the ones the process keeps beside it.
        'cache.stores.nothing' => ['driver' => 'null'],
        'cache.default' => 'nothing',
    ]);

    return Model::withoutEvents(function () use ($pages): SiteDomain {
        $english = Language::factory()->english(isDefault: true)->createOne();
        $site = Site::factory()->createOne();
        $siteDomain = SiteDomain::factory()->site($site)->language($english)->createOne(['scheme' => 'https', 'domain' => '8.8.8.8', 'path' => null, 'port' => null, 'status' => true]);

        for ($index = 1; $index <= $pages; $index++) {
            $page = Page::factory()->site($site)->withTranslations($english)->createOne(['visible_from' => now()->subDay(), 'visible_until' => null]);
            PageUrl::factory()->page($page)->site($site)->language($english)->createOne(['url' => '/page-' . $index]);
        }

        return $siteDomain;
    });
}

/**
 * Draws pages that read what a real page reads, and notes what the process holds before each of them.
 *
 * @param  ArrayObject<int, int>  $held
 */
function drawPagesThatRead(ArrayObject $held): void
{
    app()->scoped('warm-up-test.layouts', static fn (): ArrayObject => new ArrayObject);

    $kernel = Mockery::mock(Kernel::class);
    $kernel->shouldReceive('handle')->andReturnUsing(static function (Request $request) use ($held): mixed {
        gc_collect_cycles();
        $held->append(memory_get_usage());

        return resolve(EnsureModelEventsRegistered::class)->handle($request, static function () use ($request): Response {
            // As a page does: render data in Capell's cache, prepared layouts in a request-scoped service.
            resolve(CapellCacheManager::class)->setToCache('drawn' . $request->getPathInfo(), str_repeat($request->getPathInfo(), 50_000));
            resolve('warm-up-test.layouts')->append(str_repeat($request->getPathInfo(), 50_000));

            return new Response('ok');
        });
    });
    $kernel->shouldReceive('terminate');
    app()->instance(Kernel::class, $kernel);
}

/**
 * The first pages also load classes, so the growth is taken from the third on.
 *
 * @param  ArrayObject<int, int>  $held
 */
function kilobytesKeptPerPage(ArrayObject $held): float
{
    $last = count($held) - 1;

    return ($held[$last] - $held[2]) / ($last - 2) / 1024;
}

it('does not keep what each page read once the page is drawn', function (): void {
    // Catches: a warm-up that holds every page it drew, so that a site of a few hundred pages ran out of memory.
    $siteDomain = warmUpSite(8);
    app()->instance(StaticSiteExtensionRegistry::class, new StaticSiteExtensionRegistry);
    $held = new ArrayObject;
    drawPagesThatRead($held);

    new StaticSiteGenerator($siteDomain->site)->process();

    expect($held)->toHaveCount(8)
        ->and(kilobytesKeptPerPage($held))->toBeLessThan(WARM_UP_KILOBYTES_KEPT_PER_PAGE);
});

it('gives the memory of 25 cold pages back in a queue worker', function (): void {
    // Catches: a worker that grows with every page of the batch it draws after a deploy.
    $siteDomain = warmUpSite(25);
    if (! Schema::hasTable('jobs')) {
        Schema::create('jobs', function (Blueprint $table): void {
            $table->id();
            $table->string('queue');
            $table->longText('payload');
            $table->unsignedTinyInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
            $table->unsignedInteger('created_at');
        });
    }
    config([
        'queue.default' => 'warm-up',
        'queue.connections.warm-up' => ['driver' => 'database', 'table' => 'jobs', 'queue' => 'warm-up', 'retry_after' => 90],
    ]);
    $held = new ArrayObject;
    drawPagesThatRead($held);

    WarmPageUrlBatchJob::dispatch($siteDomain->id);
    $this->artisan('queue:work', ['connection' => 'warm-up', '--max-jobs' => 1, '--stop-when-empty' => true]);
    gc_collect_cycles();
    $held->append(memory_get_usage());

    // The last figure is what the worker holds once the job has ended.
    expect($held)->toHaveCount(26)
        ->and(kilobytesKeptPerPage($held))->toBeLessThan(WARM_UP_KILOBYTES_KEPT_PER_PAGE);
});

it('gives each page request-scoped services of its own and hands the caller back what it held', function (): void {
    // Catches: a warm-up inside an upgrade dropping the licence receipts that the upgrade still needs.
    $receipts = resolve(InstallReceipts::class);
    $callersContext = Frontend::getFacadeRoot();

    $drawn = [];
    foreach (range(1, 2) as $page) {
        $drawn[] = PageDrawScope::during(static fn (): array => [
            resolve(FrontendContextReader::class),
            Frontend::getFacadeRoot(),
            resolve(RetrievedModelStore::class),
        ]);
    }

    expect($drawn[0][0])->not->toBe($callersContext)
        ->and($drawn[0][1])->toBe($drawn[0][0])
        ->and($drawn[1][0])->not->toBe($drawn[0][0])
        ->and($drawn[1][2])->not->toBe($drawn[0][2])
        ->and(resolve(InstallReceipts::class))->toBe($receipts)
        ->and(resolve(FrontendContextReader::class))->toBe($callersContext)
        ->and(Frontend::getFacadeRoot())->toBe($callersContext);
});

it('lets every page write the Livewire script, not only the first one of the process', function (): void {
    // Catches: stored pages without Livewire, on which a form or a live list does nothing.
    $written = [];

    foreach (range(1, 2) as $page) {
        PageDrawScope::during(static function () use (&$written): void {
            $assets = resolve(FrontendAssets::class);
            $written[] = $assets->hasRenderedScripts;
            $assets->hasRenderedScripts = true;
        });
    }

    expect($written)->toBe([false, false]);
});

it('hands the caller back what it held when a page fails', function (): void {
    $receipts = resolve(InstallReceipts::class);

    expect(static fn (): mixed => PageDrawScope::during(static fn (): never => throw new RuntimeException('broken page')))
        ->toThrow(RuntimeException::class, 'broken page')
        ->and(resolve(InstallReceipts::class))->toBe($receipts);
});

it('leaves the copies of an open save alone', function (): void {
    // Catches: a page drawn during a save dropping values that are not committed yet.
    config(['cache.stores.nothing' => ['driver' => 'null'], 'cache.default' => 'nothing']);
    $cache = resolve(CapellCacheManager::class);

    DB::transaction(function () use ($cache): void {
        $cache->setToCache('kept-in-save', 'not committed yet');
        PageDrawScope::during(static fn (): bool => true);

        expect($cache->getFromCache('kept-in-save'))->toBe('not committed yet');
    });
    $cache->setToCache('ended', 'read for one page');
    PageDrawScope::during(static fn (): bool => true);

    expect($cache->getFromCache('ended'))->toBeNull();
});
