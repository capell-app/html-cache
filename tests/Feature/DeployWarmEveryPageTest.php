<?php

declare(strict_types=1);

use Capell\Core\Actions\RuntimeRefresh\WarmRuntimeAction;
use Capell\Core\Contracts\RuntimeRefreshWarmer;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\HtmlCache\Jobs\WarmPageUrlBatchJob;
use Capell\HtmlCache\Support\Warm\WarmEveryPublicPage;
use Capell\HtmlCache\Tests\HtmlCacheTestCase;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;

uses(HtmlCacheTestCase::class);

/** A site with one public domain and $pages pages, returning the domain. */
function deployWarmSite(int $pages): SiteDomain
{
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

/** @return array<int, string> the /page-N paths the fake HTTP client was asked for, in order */
function deployWarmVisitedPages(): array
{
    return collect(Http::recorded())
        ->map(fn (array $pair): string => (string) (parse_url($pair[0]->url(), PHP_URL_PATH) ?? '/'))
        ->filter(fn (string $path): bool => str_starts_with($path, '/page-'))
        ->values()
        ->all();
}

beforeEach(function (): void {
    config(['capell-html-cache.static_generation.internal_requests' => false]);
});

it('renders every public page after a deploy, one bounded batch at a time', function (): void {
    deployWarmSite(5);
    config(['capell-html-cache.deploy_warm.batch_size' => 2, 'queue.default' => 'sync']);
    Http::fake(fn () => Http::response('ok', 200));

    $result = WarmRuntimeAction::run();

    expect($result->passed)->toBeTrue()
        ->and($result->message)->toContain('Capell public pages (queued)')
        ->and(deployWarmVisitedPages())->toBe(['/page-1', '/page-2', '/page-3', '/page-4', '/page-5']);
});

it('queues one batch per domain, and each batch queues only the next one', function (): void {
    $siteDomain = deployWarmSite(5);
    config(['capell-html-cache.deploy_warm.batch_size' => 2]);
    Http::fake(fn () => Http::response('ok', 200));
    Queue::fake();

    resolve(WarmEveryPublicPage::class)->warm();

    Queue::assertPushed(WarmPageUrlBatchJob::class, 1);
    Queue::assertPushed(WarmPageUrlBatchJob::class, fn (WarmPageUrlBatchJob $job): bool => $job->siteDomainId === $siteDomain->id && $job->afterPageUrlId === 0);

    new WarmPageUrlBatchJob($siteDomain->id)->handle();

    expect(deployWarmVisitedPages())->toBe(['/page-1', '/page-2']);
    Queue::assertPushed(WarmPageUrlBatchJob::class, 2);
});

it('keeps warming the rest of the site when one page fails to render', function (): void {
    deployWarmSite(3);
    config(['capell-html-cache.deploy_warm.batch_size' => 10, 'queue.default' => 'sync']);
    Http::fake(fn (ClientRequest $request) => str_ends_with($request->url(), '/page-2')
        ? Http::response('broken', 500)
        : Http::response('ok', 200));

    resolve(WarmEveryPublicPage::class)->warm();

    expect(deployWarmVisitedPages())->toBe(['/page-1', '/page-2', '/page-3']);
});

it('stores nothing more of a site or domain that is switched off during the rebuild', function (string $switchedOff): void {
    // Catches: a rebuild that goes on storing the pages of a site that was closed after it began.
    $siteDomain = deployWarmSite(3);
    Http::fake(fn () => Http::response('ok', 200));
    Queue::fake();
    resolve(WarmEveryPublicPage::class)->warm();

    if ($switchedOff === 'site') {
        Site::query()->whereKey($siteDomain->site_id)->update(['status' => false]);
    } else {
        SiteDomain::query()->whereKey($siteDomain->id)->update(['status' => false]);
    }

    new WarmPageUrlBatchJob($siteDomain->id)->handle();

    expect(deployWarmVisitedPages())->toBe([]);
})->with(['site', 'domain']);

it('queues nothing when the deploy warm is switched off', function (): void {
    deployWarmSite(2);
    config(['capell-html-cache.deploy_warm.enabled' => false]);
    Queue::fake();

    resolve(WarmEveryPublicPage::class)->warm();

    Queue::assertNothingPushed();
});

it('runs after the homepage warmer, so homepages are warm first', function (): void {
    $warmers = collect(app()->tagged(RuntimeRefreshWarmer::TAG))
        ->map(fn (object $warmer): string => $warmer::class)
        ->values();

    expect($warmers)->toContain(WarmEveryPublicPage::class)
        ->and($warmers->last())->toBe(WarmEveryPublicPage::class);
});

it('retries a failed batch and logs where the warm stopped once its attempts run out', function (): void {
    $job = new WarmPageUrlBatchJob(siteDomainId: 7, afterPageUrlId: 40);
    $log = Log::spy();

    $job->failed(new RuntimeException('origin timed out'));

    expect($job->tries)->toBeGreaterThan(1)
        ->and($job->backoff())->not->toBeEmpty();
    $log->shouldHaveReceived('warning')->once()->withArgs(
        fn (string $message, array $context): bool => $context === [
            'site_domain_id' => 7,
            'after_page_url_id' => 40,
            'exception' => RuntimeException::class,
        ],
    );
});
