<?php

declare(strict_types=1);

use Capell\Admin\Data\Diagnostics\DiagnosticCheckData;
use Capell\Admin\Data\Diagnostics\DiagnosticSectionData;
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
use Capell\HtmlCache\Support\Admin\HtmlCacheSiteHealthReportExtender;
use Capell\HtmlCache\Support\ModelServing\RetrievedModelStore;
use Capell\HtmlCache\Support\StaticSite\PageDrawScope;
use Capell\HtmlCache\Support\StaticSite\StaticSiteExtensionRegistry;
use Capell\HtmlCache\Support\StaticSite\StaticSiteGenerator;
use Capell\HtmlCache\Support\Warm\WarmEveryPublicPage;
use Capell\HtmlCache\Support\Warm\WorkerMemoryRoom;
use Capell\HtmlCache\Tests\HtmlCacheTestCase;
use Capell\Tests\Fixtures\Models\User;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\Wormhole;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Livewire\Mechanisms\FrontendAssets\FrontendAssets;
use Symfony\Component\HttpFoundation\Response;

uses(HtmlCacheTestCase::class);

/** What one page may leave behind in a process that draws many. A page of a real site left 1.7 to 2.7 MB. */
const WARM_UP_KILOBYTES_KEPT_PER_PAGE = 64;

/** Laravel stops a worker above this by itself. The test process is larger than a worker, so it is out of the way here. */
const WARM_UP_WORKER_MEGABYTES = 4096;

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
            // Its text passes through the translator, and something is left to do once the page is sent.
            __(str_repeat($request->getPathInfo(), 50_001));
            $sent = str_repeat($request->getPathInfo(), 50_002);
            app()->terminating(static fn (): int => strlen($sent));

            return new Response('ok');
        });
    });
    $kernel->shouldReceive('terminate');
    app()->instance(Kernel::class, $kernel);
}

/** A queue of its own, so that a real worker does the rebuild. */
function warmUpQueue(): void
{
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
}

/**
 * Pages that leave $kilobytes behind each: in objects that point at each other, or for good, as PHP itself does.
 *
 * @param  ArrayObject<int, string>  $drawn
 * @param  ArrayObject<int, string>|null  $keptByProcess
 */
function drawPagesThatLeave(int $kilobytes, ArrayObject $drawn, ?ArrayObject $keptByProcess = null): void
{
    $kernel = Mockery::mock(Kernel::class);
    $kernel->shouldReceive('handle')->andReturnUsing(static function (Request $request) use ($kilobytes, $drawn, $keptByProcess): Response {
        $drawn->append($request->getPathInfo());
        $content = str_repeat('x', $kilobytes * 1024);

        if ($keptByProcess instanceof ArrayObject) {
            $keptByProcess->append($content);
        } else {
            $page = new stdClass;
            $page->layout = new stdClass;
            $page->layout->page = $page;
            $page->content = $content;
        }

        return new Response('ok');
    });
    $kernel->shouldReceive('terminate');
    app()->instance(Kernel::class, $kernel);
}

/**
 * Pages of which some end the process that draws them, as often as the list says.
 *
 * @param  ArrayObject<int, string>  $drawn
 * @param  array<string, int>  $deadly  address => how many times
 */
function drawPagesThatEndTheWorker(ArrayObject $drawn, array $deadly): void
{
    $kernel = Mockery::mock(Kernel::class);
    $kernel->shouldReceive('handle')->andReturnUsing(static function (Request $request) use ($drawn, &$deadly): Response {
        $path = $request->getPathInfo();

        if (($deadly[$path] ?? 0) > 0) {
            $deadly[$path]--;
            Fiber::suspend();
        }

        $drawn->append($path);

        return new Response('ok');
    });
    $kernel->shouldReceive('terminate');
    app()->instance(Kernel::class, $kernel);
}

/**
 * Runs one worker after another until the queue is empty. A worker whose page ends it is dropped in the middle of that
 * page: nothing after it runs and nothing is caught, as when PHP runs out of memory.
 *
 * @return int how many workers were ended by a page
 */
function runWorkersUntilTheQueueIsEmpty(int $atMost = 40): int
{
    $ended = 0;

    for ($started = 0; $started < $atMost && DB::table('jobs')->exists(); $started++) {
        $worker = new Fiber(static fn (): int => Artisan::call('queue:work', ['connection' => 'warm-up', '--stop-when-empty' => true, '--memory' => WARM_UP_WORKER_MEGABYTES]));
        $worker->start();

        if (! $worker->isTerminated()) {
            $ended++;
            unset($worker);
            gc_collect_cycles();

            // The time limit of the job went with its process.
            if (function_exists('pcntl_alarm')) {
                pcntl_alarm(0);
            }
        }

        // The queue hands out a job again when its worker has not been heard of for a while.
        new Wormhole(2)->minutes();
    }

    return $ended;
}

/** @return list<string> */
function warmUpPaths(int $pages): array
{
    return array_map(static fn (int $page): string => '/page-' . $page, range(1, $pages));
}

/** @return list<DiagnosticCheckData> what Site health says about the stored pages of this site */
function storedPagesInSiteHealth(int $siteId): array
{
    return array_values(collect(resolve(HtmlCacheSiteHealthReportExtender::class)->sectionsForSite($siteId))
        ->flatMap(static fn (DiagnosticSectionData $section): array => $section->checks)
        ->filter(static fn (DiagnosticCheckData $check): bool => $check->label === __('capell-html-cache::admin.stored_pages_rebuild'))
        ->all());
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
    warmUpQueue();
    $held = new ArrayObject;
    drawPagesThatRead($held);

    dispatch(new WarmPageUrlBatchJob($siteDomain->id));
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

it('does what a page leaves for its end once, and keeps what the process itself has to do', function (): void {
    // Catches: every page of a large rebuild repeating the closing work of all the pages before it.
    $done = [];
    app()->terminating(static function () use (&$done): void {
        $done[] = 'process';
    });

    foreach (['first', 'second'] as $page) {
        PageDrawScope::during(static function () use (&$done, $page): void {
            app()->terminating(static function () use (&$done, $page): void {
                $done[] = $page;
            });
            app()->terminate();
        });
    }

    expect($done)->toBe(['process', 'first', 'process', 'second']);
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

it('makes all pages of a large site again without filling the worker', function (): void {
    // Catches: 25 pages of 0.4 MB each filling a worker that has 128 MB, which then stored nothing more.
    $siteDomain = warmUpSite(60);
    warmUpQueue();
    $drawn = new ArrayObject;
    drawPagesThatLeave(1024, $drawn);
    dispatch(new WarmPageUrlBatchJob($siteDomain->id));

    gc_collect_cycles();
    memory_reset_peak_usage();
    $before = memory_get_usage();
    $this->artisan('queue:work', ['connection' => 'warm-up', '--stop-when-empty' => true, '--memory' => WARM_UP_WORKER_MEGABYTES]);

    expect($drawn->getArrayCopy())->toBe(warmUpPaths(60))
        ->and((memory_get_peak_usage() - $before) / 1024 / 1024)->toBeLessThan(15);
});

it('lets a new worker go on before the old one reaches the memory limit', function (int $smallPieces): void {
    // Catches: a worker that dies in the middle of a page because the pages before it left something behind.
    // Outcome: every page of a large site is stored again, however long the worker has been running.
    // What a process remembers of its first page is set back by hand, because all the workers here share one process.
    // Small pieces of which one in forty stays: PHP goes on counting all their room towards its limit.
    $pieces = array_map(static fn (int $piece): string => str_repeat((string) ($piece % 10), 500), $smallPieces > 0 ? range(1, $smallPieces) : []);
    $pieces = array_filter($pieces, static fn (int $piece): bool => $piece % 40 === 0, ARRAY_FILTER_USE_KEY);
    gc_mem_caches();
    $siteDomain = warmUpSite(60);
    warmUpQueue();
    $drawn = new ArrayObject;
    $keptByProcess = new ArrayObject;
    drawPagesThatLeave(2048, $drawn, $keptByProcess);
    dispatch(new WarmPageUrlBatchJob($siteDomain->id));

    $usualLimit = ini_get('memory_limit');
    // Just enough for all 60 pages, so that a worker that takes no notice fails here and not the whole test run.
    $limit = intdiv((memory_get_usage(true) + 60 * 2 * 1024 * 1024) * 24, 23);
    $leftWithoutNotice = intdiv($limit, 24);
    ini_set('memory_limit', (string) $limit);
    $closest = $limit;
    $workers = 0;
    $afterFirstPage = new ReflectionProperty(WorkerMemoryRoom::class, 'afterFirstPage');
    $afterFirstPage->setValue(null, null);

    try {
        while (DB::table('jobs')->exists() && $workers < 60) {
            $this->artisan('queue:work', ['connection' => 'warm-up', '--stop-when-empty' => true, '--memory' => WARM_UP_WORKER_MEGABYTES]);
            $closest = min($closest, $limit - memory_get_usage(true));
            $workers++;
            // A new worker is a new process.
            $keptByProcess->exchangeArray([]);
            gc_mem_caches();
            $afterFirstPage->setValue(null, null);
            resolve('queue.worker')->shouldQuit = false;
        }
    } finally {
        ini_set('memory_limit', $usualLimit);
    }

    expect($drawn->getArrayCopy())->toBe(warmUpPaths(60))
        ->and($workers)->toBeGreaterThan(1)
        ->and($closest)->toBeGreaterThan($leftWithoutNotice)
        ->and($pieces)->toHaveCount(intdiv($smallPieces, 40));
})->with(['a process that uses all it holds' => 0, 'a process with room it cannot use for a page' => 200_000]);

it('says in Site health that pages are not stored after a rebuild that stopped, and what to do', function (string $end): void {
    // Catches: a failed job as the only sign that a site has become slower.
    $siteDomain = warmUpSite(3);
    $otherSite = Site::factory()->createOne();
    config(['cache.default' => 'array']);
    Queue::fake();
    $this->actingAs(User::factory()->create()->assignRole('super_admin'));
    resolve(WarmEveryPublicPage::class)->warm();

    expect(storedPagesInSiteHealth($siteDomain->site_id))->toBe([]);

    if ($end === 'the job gave up') {
        new WarmPageUrlBatchJob($siteDomain->id)->failed(new RuntimeException('out of attempts'));
    } else {
        $this->travel(1)->hours();
    }

    $checks = storedPagesInSiteHealth($siteDomain->site_id);

    expect($checks)->toHaveCount(1)
        ->and($checks[0]->needsAttention())->toBeTrue()
        ->and($checks[0]->detail)->toContain('8.8.8.8')
        ->and($checks[0]->remediation)->toContain('capell:runtime-refresh')
        ->and(storedPagesInSiteHealth($otherSite->id))->toBe([]);

    drawPagesThatLeave(1, new ArrayObject);
    new WarmPageUrlBatchJob($siteDomain->id)->handle();

    expect(storedPagesInSiteHealth($siteDomain->site_id))->toBe([]);
})->with(['the job gave up', 'no worker went on']);

it('says nothing in Site health about a site that is switched off', function (): void {
    // Catches: a notice that never goes, because a rebuild leaves this site out.
    $siteDomain = warmUpSite(1);
    config(['cache.default' => 'array']);
    $this->actingAs(User::factory()->create()->assignRole('super_admin'));
    new WarmPageUrlBatchJob($siteDomain->id)->failed(new RuntimeException('out of attempts'));

    expect(storedPagesInSiteHealth($siteDomain->site_id))->toHaveCount(1);

    Site::query()->whereKey($siteDomain->site_id)->update(['status' => false]);

    expect(storedPagesInSiteHealth($siteDomain->site_id))->toBe([]);
});

it('leaves the rebuild after a deploy to a worker that started after it', function (): void {
    // Catches: pages stored again by a worker that still holds the code from before the deploy.
    warmUpSite(3);
    warmUpQueue();
    config(['cache.default' => 'array']);
    app()->forgetInstance('cache.store');
    $drawn = new ArrayObject;
    drawPagesThatLeave(1, $drawn);

    // The deploy happens while the worker is at another job.
    $deployed = false;
    Queue::after(static function () use (&$deployed): void {
        if (! $deployed) {
            $deployed = true;
            resolve(WarmEveryPublicPage::class)->warm();
        }
    });
    dispatch(new WarmPageUrlBatchJob(0));
    $this->artisan('queue:work', ['connection' => 'warm-up', '--stop-when-empty' => true, '--memory' => WARM_UP_WORKER_MEGABYTES]);

    expect($deployed)->toBeTrue()
        ->and($drawn->getArrayCopy())->toBe([]);

    $this->artisan('queue:work', ['connection' => 'warm-up', '--stop-when-empty' => true, '--memory' => WARM_UP_WORKER_MEGABYTES]);

    expect($drawn->getArrayCopy())->toBe(warmUpPaths(3));
});

it('stores every other page when one ends the worker, and names that page in Site health', function (): void {
    // Catches: one page that needs too much memory keeping all pages after it from being stored, at every rebuild.
    $siteDomain = warmUpSite(30);
    warmUpQueue();
    config(['cache.default' => 'array']);
    $this->actingAs(User::factory()->create()->assignRole('super_admin'));
    $drawn = new ArrayObject;
    // Pages 7 and 28 always end the worker. Page 12 did nothing wrong: its worker was ended once from outside.
    drawPagesThatEndTheWorker($drawn, ['/page-7' => 99, '/page-12' => 1, '/page-28' => 99]);
    resolve(WarmEveryPublicPage::class)->warm();
    runWorkersUntilTheQueueIsEmpty();

    $notice = collect(storedPagesInSiteHealth($siteDomain->site_id))->map(static fn (DiagnosticCheckData $check): string => $check->detail)->implode(' ');
    preg_match_all('~/page-\d+~', $notice, $named);

    expect(array_values(array_unique($drawn->getArrayCopy())))->toEqualCanonicalizing(array_values(array_diff(warmUpPaths(30), ['/page-7', '/page-28'])))
        ->and($named[0])->toBe(['/page-7', '/page-28']);

    // The pages are lighter now.
    drawPagesThatEndTheWorker($drawn, []);
    resolve(WarmEveryPublicPage::class)->warm();
    runWorkersUntilTheQueueIsEmpty();

    expect($drawn->getArrayCopy())->toContain('/page-7', '/page-28')
        ->and(storedPagesInSiteHealth($siteDomain->site_id))->toBe([]);
});

it('gives up when the worker cannot make any page, and says so', function (): void {
    // Catches: a worker with too little memory being ended twice for each page of a large site.
    $siteDomain = warmUpSite(30);
    warmUpQueue();
    config(['cache.default' => 'array']);
    $this->actingAs(User::factory()->create()->assignRole('super_admin'));
    drawPagesThatEndTheWorker(new ArrayObject, array_fill_keys(warmUpPaths(30), 99));
    resolve(WarmEveryPublicPage::class)->warm();

    expect(runWorkersUntilTheQueueIsEmpty())->toBeLessThan(15)
        ->and(DB::table('jobs')->exists())->toBeFalse()
        ->and(storedPagesInSiteHealth($siteDomain->site_id))->not->toBeEmpty();
});
