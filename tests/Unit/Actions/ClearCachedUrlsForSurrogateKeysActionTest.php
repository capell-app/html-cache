<?php

declare(strict_types=1);

use Capell\Core\Events\FrontendSurrogateKeysInvalidated;
use Capell\Core\Models\Page;
use Capell\Core\Models\SiteDomain;
use Capell\HtmlCache\Actions\ClearCachedUrlsForSurrogateKeysAction;
use Capell\HtmlCache\Actions\PurgeEdgeCacheAction;
use Capell\HtmlCache\Data\EdgeCachePurgeData;
use Capell\HtmlCache\Models\CachedModelUrl;
use Capell\HtmlCache\Support\Cache\HtmlCachePathResolver;
use Capell\HtmlCache\Support\Cache\HtmlCachePublicationGuard;
use Capell\HtmlCache\Support\Cache\PageCache;
use Capell\HtmlCache\Tests\HtmlCacheTestCase;
use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Database\Eloquent\Model as EloquentModel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Testing\Fakes\QueueFake;
use Lorisleiva\Actions\Decorators\UniqueJobDecorator;

uses(HtmlCacheTestCase::class);

/**
 * A site whose every address shows every page, as a menu or a listing does.
 *
 * @return array{0: SiteDomain, 1: list<string>}
 */
function siteOfSharedAddressesForClearTest(int $addresses, int $pages): array
{
    $siteDomain = EloquentModel::withoutEvents(static fn (): SiteDomain => SiteDomain::factory()->create([
        'scheme' => 'https', 'domain' => 'shared-addresses.test', 'path' => null,
    ]));
    $files = [];
    $rows = [];

    foreach (range(1, $addresses) as $address) {
        $url = 'https://shared-addresses.test/page-' . $address;
        $files[] = resolve(HtmlCachePathResolver::class)->pathForUrl('/page-' . $address, $siteDomain);
        Storage::disk('page_cache')->put($files[$address - 1], 'old page');

        foreach (range(1, $pages) as $page) {
            $rows[] = [
                'url' => $url, 'url_hash' => CachedModelUrl::hashUrl($url), 'path' => '/page-' . $address,
                'site_id' => $siteDomain->site_id, 'site_domain_id' => $siteDomain->getKey(), 'language_id' => $siteDomain->language_id,
                'cacheable_type' => (new Page)->getMorphClass(), 'cacheable_id' => $page,
                'cached_at' => now(), 'last_seen_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ];
        }
    }

    foreach (array_chunk($rows, 500) as $chunk) {
        CachedModelUrl::query()->insert($chunk);
    }

    return [$siteDomain, $files];
}

/**
 * @param  class-string  $action
 * @return list<UniqueJobDecorator>
 */
function queuedJobsForClearTest(string $action = ClearCachedUrlsForSurrogateKeysAction::class): array
{
    $queue = Queue::getFacadeRoot();
    assert($queue instanceof QueueFake);
    $jobs = [];

    foreach ($queue->pushed(UniqueJobDecorator::class) as $job) {
        if ($job instanceof UniqueJobDecorator && $job->decorates($action)) {
            $jobs[] = $job;
        }
    }

    return $jobs;
}

/**
 * @return array{0: SiteDomain, 1: Page, 2: string, 3: string}
 */
function cachedPageForSurrogateKeyTest(string $path, string $domain = 'example.test'): array
{
    return EloquentModel::withoutEvents(function () use ($path, $domain): array {
        $siteDomain = SiteDomain::factory()->create([
            'scheme' => 'https',
            'domain' => $domain,
            'path' => null,
        ]);
        $page = Page::factory()
            ->recycle($siteDomain->site)
            ->withTranslations()
            ->create();
        $url = 'https://' . $domain . $path;
        $cachePath = resolve(HtmlCachePathResolver::class)->pathForUrl($path, $siteDomain);

        Storage::disk('page_cache')->put($cachePath, 'old cached page');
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

        return [$siteDomain, $page, $url, $cachePath];
    });
}

it('clears cached html for a page surrogate key', function (): void {
    Storage::fake('page_cache');

    [, $page, $url, $cachePath] = cachedPageForSurrogateKeyTest('/about');

    expect(ClearCachedUrlsForSurrogateKeysAction::run(['page-' . $page->id]))->toBe(1)
        ->and(Storage::disk('page_cache')->exists($cachePath))->toBeFalse()
        ->and(CachedModelUrl::query()->where('url', $url)->exists())->toBeFalse();
});

it('still clears cached html for a site surrogate key', function (): void {
    Storage::fake('page_cache');

    [$siteDomain, , $url, $cachePath] = cachedPageForSurrogateKeyTest('/about');

    expect(ClearCachedUrlsForSurrogateKeysAction::run(['site-' . $siteDomain->site_id]))->toBe(1)
        ->and(Storage::disk('page_cache')->exists($cachePath))->toBeFalse()
        ->and(CachedModelUrl::query()->where('url', $url)->exists())->toBeFalse();
});

it('clears both page and site scoped surrogate keys in a single call', function (): void {
    Storage::fake('page_cache');

    [, $pageOne, , $cachePathOne] = cachedPageForSurrogateKeyTest('/page-one', 'example-one.test');
    [$siteDomainTwo, , , $cachePathTwo] = cachedPageForSurrogateKeyTest('/page-two', 'example-two.test');

    $cleared = ClearCachedUrlsForSurrogateKeysAction::run([
        'page-' . $pageOne->id,
        'site-' . $siteDomainTwo->site_id,
    ]);

    expect($cleared)->toBe(2)
        ->and(Storage::disk('page_cache')->exists($cachePathOne))->toBeFalse()
        ->and(Storage::disk('page_cache')->exists($cachePathTwo))->toBeFalse();
});

it('ignores surrogate keys that match neither the page nor the site format', function (): void {
    Storage::fake('page_cache');

    expect(ClearCachedUrlsForSurrogateKeysAction::run(['lang-en', 'not-a-real-key', '']))->toBe(0);
});

it('does not resolve a page surrogate key against an unrelated site id', function (): void {
    Storage::fake('page_cache');

    [$siteDomain, $page, , $cachePath] = cachedPageForSurrogateKeyTest('/about');
    $unrelatedSiteId = $siteDomain->site_id + 999;

    expect(ClearCachedUrlsForSurrogateKeysAction::run(['site-' . $unrelatedSiteId]))->toBe(0)
        ->and(Storage::disk('page_cache')->exists($cachePath))->toBeTrue()
        ->and(CachedModelUrl::query()->where('cacheable_id', $page->getKey())->exists())->toBeTrue();
});

it('clears indexed site URLs without treating wildcard domains as concrete cache roots', function (?string $scheme, ?string $domain): void {
    Storage::fake('page_cache');
    [$siteDomain, , $url, $cachePath] = cachedPageForSurrogateKeyTest('/about');
    $wildcardDomain = EloquentModel::withoutEvents(fn (): SiteDomain => SiteDomain::factory()
        ->site($siteDomain->site)
        ->language($siteDomain->language)
        ->create(['scheme' => $scheme, 'domain' => $domain, 'path' => '/docs']));

    expect(ClearCachedUrlsForSurrogateKeysAction::run(['site-' . $siteDomain->site_id]))->toBe(1)
        ->and(Storage::disk('page_cache')->exists($cachePath))->toBeFalse()
        ->and(CachedModelUrl::query()->where('url', $url)->exists())->toBeFalse()
        ->and($wildcardDomain->fresh())->not->toBeNull();
})->with([
    'path-only domain' => ['https', null],
    'non-concrete wildcard hostname' => ['https', '*.example.test'],
    'scheme-agnostic domain' => [null, 'example.test'],
    'host and scheme agnostic domain' => [null, null],
]);

it('clears unindexed standard pages and sidecars while preserving neighbouring sites', function (): void {
    Storage::fake('page_cache');
    $domain = SiteDomain::factory()->create(['scheme' => 'https', 'domain' => 'shared-standard.test', 'port' => null, 'path' => null]);
    SiteDomain::factory()->create(['scheme' => 'https', 'domain' => 'shared-standard.test', 'port' => null, 'path' => '/neighbour']);
    $disk = Storage::disk('page_cache');
    foreach (['pc__index__pc.html', 'nested/page.html', 'nested/page.404.html', 'nested/page~f1234567890abcdef.html'] as $file) {
        $disk->put('https.shared-standard.test/' . $file, 'old theme');
        $disk->put('https.shared-standard.test/' . $file . PageCache::FRAGMENT_METADATA_EXTENSION, '{}');
    }
    $disk->put('https.shared-standard.test/neighbour/page.html', 'neighbour');
    $disk->put('https.shared-standard.test/neighbour.html', 'neighbour homepage');
    $disk->put('https.unrelated.test/page.html', 'unrelated');
    $disk->put('~port-8080/https.shared-standard.test/neighbour/page.html', 'port neighbour');

    expect(CachedModelUrl::query()->count())->toBe(0)
        ->and(ClearCachedUrlsForSurrogateKeysAction::run(['site-' . $domain->site_id]))->toBe(4)
        ->and($disk->allFiles('https.shared-standard.test'))->toBe(['https.shared-standard.test/neighbour.html', 'https.shared-standard.test/neighbour/page.html'])
        ->and($disk->get('https.unrelated.test/page.html'))->toBe('unrelated')
        ->and($disk->get('~port-8080/https.shared-standard.test/neighbour/page.html'))->toBe('port neighbour');
});

it('clears only the selected standard mount without a dependency index', function (): void {
    Storage::fake('page_cache');
    $domain = SiteDomain::factory()->create(['scheme' => 'https', 'domain' => 'mounted-standard.test', 'port' => null, 'path' => '/selected']);
    SiteDomain::factory()->create(['scheme' => 'https', 'domain' => 'mounted-standard.test', 'port' => null, 'path' => null]);
    $disk = Storage::disk('page_cache');
    $disk->put('https.mounted-standard.test/selected/page.html', 'selected');
    $disk->put('https.mounted-standard.test/selected-other/page.html', 'sibling');
    $disk->put('https.mounted-standard.test/page.html', 'root site');

    expect(ClearCachedUrlsForSurrogateKeysAction::run(['site-' . $domain->site_id]))->toBe(1)
        ->and($disk->exists('https.mounted-standard.test/selected/page.html'))->toBeFalse()
        ->and($disk->get('https.mounted-standard.test/selected-other/page.html'))->toBe('sibling')
        ->and($disk->get('https.mounted-standard.test/page.html'))->toBe('root site');
});

it('clears an unindexed mounted homepage with its variants and sidecars', function (string $mount): void {
    Storage::fake('page_cache');
    $domain = SiteDomain::factory()->create(['scheme' => 'https', 'domain' => 'mounted-home.test', 'port' => null, 'path' => $mount]);
    SiteDomain::factory()->create(['scheme' => 'https', 'domain' => 'mounted-home.test', 'port' => null, 'path' => null]);
    $disk = Storage::disk('page_cache');
    $homepage = resolve(HtmlCachePathResolver::class)->pathForRequestUrl($domain->full_url, $domain);
    $stem = substr($homepage, 0, -strlen('.html'));
    foreach (['.html', '.404.html', '~1234567890abcdef.html', '~f1234567890abcdef.404.html', '.json', '.xml'] as $suffix) {
        $disk->put($stem . $suffix, 'old theme');
        $disk->put($stem . $suffix . PageCache::FRAGMENT_METADATA_EXTENSION, '{}');
    }
    $disk->put('https.mounted-home.test/pc__index__pc.html', 'root homepage');
    $disk->put($stem . '-other.html', 'sibling');

    expect(CachedModelUrl::query()->count())->toBe(0)
        ->and(ClearCachedUrlsForSurrogateKeysAction::run(['site-' . $domain->site_id]))->toBe(4)
        ->and($disk->allFiles('https.mounted-home.test'))->toEqualCanonicalizing([
            'https.mounted-home.test/pc__index__pc.html', $stem . '-other.html',
        ])
        ->and($disk->get('https.mounted-home.test/pc__index__pc.html'))->toBe('root homepage')
        ->and($disk->get($stem . '-other.html'))->toBe('sibling');
})->with(['/selected', '/selected.404', '/nested/selected', '/selected/index']);

it('preserves unindexed neighbouring mounts whose names resemble cache suffixes', function (string $mount): void {
    Storage::fake('page_cache');
    $domain = SiteDomain::factory()->create(['scheme' => 'https', 'domain' => 'suffix-neighbour.test', 'port' => null, 'path' => null]);
    $neighbour = SiteDomain::factory()->create(['scheme' => 'https', 'domain' => 'suffix-neighbour.test', 'port' => null, 'path' => $mount]);
    $disk = Storage::disk('page_cache');
    $homepage = resolve(HtmlCachePathResolver::class)->pathForRequestUrl($neighbour->full_url, $neighbour);
    $stem = substr($homepage, 0, -strlen('.html'));
    $preserved = [];
    foreach (['.html', '.404.html', '~1234567890abcdef.html', '~f1234567890abcdef.404.html'] as $suffix) {
        $preserved[$stem . $suffix] = 'neighbour theme ' . $suffix;
        $preserved[$stem . $suffix . PageCache::FRAGMENT_METADATA_EXTENSION] = '{}';
    }
    foreach ($preserved as $file => $contents) {
        $disk->put($file, $contents);
    }
    $disk->put('https.suffix-neighbour.test/pc__index__pc.html', 'selected theme');

    expect(CachedModelUrl::query()->count())->toBe(0)
        ->and(ClearCachedUrlsForSurrogateKeysAction::run(['site-' . $domain->site_id]))->toBe(1)
        ->and($disk->allFiles('https.suffix-neighbour.test'))->toEqualCanonicalizing(array_keys($preserved));
    foreach ($preserved as $file => $contents) {
        expect($disk->get($file))->toBe($contents);
    }
})->with(['/neighbour.404', '/neighbour~1234567890abcdef', '/neighbour~f1234567890abcdef']);

it('finishes a site clear when a probe left a format-character path in the cache', function (string $segment): void {
    Storage::fake('page_cache');
    $domain = SiteDomain::factory()->create(['scheme' => 'https', 'domain' => 'format-probe.test', 'port' => null, 'path' => null]);
    $disk = Storage::disk('page_cache');
    $disk->put('https.format-probe.test/pc__index__pc.html', 'old homepage');
    $disk->put('https.format-probe.test/nested/page.html', 'old page');
    // Flysystem refuses to write this name, but an earlier release wrote it natively.
    $probe = $disk->path('https.format-probe.test') . '/' . $segment . '/credentials.404.html';
    File::ensureDirectoryExists(dirname($probe));
    File::put($probe, 'probe not found page');

    expect(ClearCachedUrlsForSurrogateKeysAction::run(['site-' . $domain->site_id]))->toBe(3)
        ->and(File::exists($probe))->toBeFalse()
        ->and($disk->exists('https.format-probe.test/pc__index__pc.html'))->toBeFalse()
        ->and($disk->exists('https.format-probe.test/nested/page.html'))->toBeFalse();
})->with([
    'byte order mark' => ["\u{FEFF}"],
    'zero-width space' => ["\u{200B}"],
]);

it('reads the URL index once per host while sweeping a site, not once per cached file', function (): void {
    Storage::fake('page_cache');
    $domain = SiteDomain::factory()->create(['scheme' => 'https', 'domain' => 'large-site.test', 'port' => null, 'path' => null]);
    $disk = Storage::disk('page_cache');
    foreach (range(1, 25) as $page) {
        $disk->put('https.large-site.test/page-' . $page . '.html', 'old page');
    }

    $indexScans = 0;
    DB::listen(static function (QueryExecuted $query) use (&$indexScans): void {
        if (str_contains($query->sql, 'cached_model_urls') && str_contains(strtolower($query->sql), ' like ')) {
            $indexScans++;
        }
    });

    // Per-file scans made a large site's clear outlast the queue timeout.
    expect(ClearCachedUrlsForSurrogateKeysAction::run(['site-' . $domain->site_id]))->toBe(25)
        ->and($disk->allFiles('https.large-site.test'))->toBe([])
        ->and($indexScans)->toBe(1);
});

it('gives a queued site clear a timeout that fits a large site, not the worker default', function (): void {
    $queue = Queue::fake();

    ClearCachedUrlsForSurrogateKeysAction::dispatch(['site-1']);

    $job = $queue->pushed(UniqueJobDecorator::class, static fn (UniqueJobDecorator $job): bool => $job->decorates(ClearCachedUrlsForSurrogateKeysAction::class))->first();
    assert($job instanceof UniqueJobDecorator);

    // capell.app's worker runs with --timeout=120 and its queue retry_after is 2100.
    expect($job->timeout)->toBeGreaterThan(120)->toBeLessThan(2100)
        // Laravel's default queue hands a job out again after 90 seconds, and its worker stops one after 60.
        ->and(ClearCachedUrlsForSurrogateKeysAction::SECONDS_PER_JOB)->toBeLessThan(60);
});

it('clears an indexed page whose URL holds a format character written before such keys were refused', function (): void {
    Storage::fake('page_cache');
    // Persian text uses the zero-width non-joiner (U+200C) inside words.
    [$siteDomain, $page] = cachedPageForSurrogateKeyTest('/placeholder');
    $url = 'https://example.test/' . rawurlencode("\u{0645}\u{06CC}\u{200C}\u{062E}\u{0648}\u{0627}\u{0645}");
    $file = Storage::disk('page_cache')->path('https.example.test') . "/\u{0645}\u{06CC}\u{200C}\u{062E}\u{0648}\u{0627}\u{0645}.html";
    File::put($file, 'withdrawn page');
    CachedModelUrl::query()->create([
        'url' => $url, 'url_hash' => CachedModelUrl::hashUrl($url), 'path' => parse_url($url, PHP_URL_PATH),
        'site_id' => $siteDomain->site_id, 'site_domain_id' => $siteDomain->getKey(), 'language_id' => $siteDomain->language_id,
        'cacheable_type' => $page->getMorphClass(), 'cacheable_id' => $page->getKey(), 'cached_at' => now(), 'last_seen_at' => now(),
    ]);

    expect(ClearCachedUrlsForSurrogateKeysAction::run(['page-' . $page->id]))->toBe(2)
        ->and(File::exists($file))->toBeFalse()
        ->and(CachedModelUrl::query()->where('url', $url)->exists())->toBeFalse();
});

it('clears each address of a site once, however many pages show on it', function (): void {
    Storage::fake('page_cache');
    Queue::fake();
    [$siteDomain, $files] = siteOfSharedAddressesForClearTest(addresses: 4, pages: 30);
    $deletes = 0;
    DB::listen(static function (QueryExecuted $query) use (&$deletes): void {
        $deletes += (int) str_starts_with(strtolower($query->sql), 'delete from');
    });

    expect(ClearCachedUrlsForSurrogateKeysAction::run(['site-' . $siteDomain->site_id]))->toBe(4)
        ->and(CachedModelUrl::query()->count())->toBe(0)
        ->and($deletes)->toBe(4);
    Storage::disk('page_cache')->assertMissing($files);

    // The addresses together, and the site's own tag.
    $purges = array_map(static fn (UniqueJobDecorator $job): mixed => $job->getParameters()[0], queuedJobsForClearTest(PurgeEdgeCacheAction::class));
    assert(($purges[0] ?? null) instanceof EdgeCachePurgeData);
    expect($purges)->toHaveCount(2)
        ->and($purges[0]->urls)->toHaveCount(4);
});

it('stores a page made while the rest of the site is still being cleared', function (): void {
    Storage::fake('page_cache');
    Queue::fake();
    [$siteDomain] = siteOfSharedAddressesForClearTest(addresses: 3, pages: 1);
    $guard = resolve(HtmlCachePublicationGuard::class);
    $before = $guard->snapshot();
    $during = null;
    DB::listen(static function (QueryExecuted $query) use (&$during, $guard): void {
        if (str_starts_with(strtolower($query->sql), 'delete from')) {
            $during ??= $guard->snapshot();
        }
    });

    ClearCachedUrlsForSurrogateKeysAction::run(['site-' . $siteDomain->site_id]);

    // The token of a render that began before the clear is refused, the one that began in it is not.
    expect($during)->toBeString()->not->toBe($before)
        ->and($guard->snapshot())->toBe($during);
});

it('hands the rest of a long clear to a job of its own and leaves pages made meanwhile alone', function (): void {
    Storage::fake('page_cache');
    Queue::fake();
    [$siteDomain, $files] = siteOfSharedAddressesForClearTest(addresses: 5, pages: 3);
    $siteKey = 'site-' . $siteDomain->site_id;
    $slowDeletes = 0;
    DB::listen(function (QueryExecuted $query) use (&$slowDeletes): void {
        if (str_starts_with(strtolower($query->sql), 'delete from') && ++$slowDeletes <= 2) {
            $this->travel(25)->seconds();
        }
    });

    ClearCachedUrlsForSurrogateKeysAction::makeJob([$siteKey])->handle();

    $rest = queuedJobsForClearTest();
    expect($rest)->toHaveCount(1)
        ->and(CachedModelUrl::query()->distinct()->count('url_hash'))->toBe(3);
    Storage::disk('page_cache')->assertMissing(array_slice($files, 0, 2));

    // A visitor asks for the first address again before the rest is cleared.
    $first = CachedModelUrl::query()->firstOrFail()->replicate()->fill([
        'url' => 'https://shared-addresses.test/page-1', 'url_hash' => CachedModelUrl::hashUrl('https://shared-addresses.test/page-1'), 'path' => '/page-1',
    ]);
    $first->save();

    $rest[0]->handle();

    expect(queuedJobsForClearTest())->toHaveCount(1)
        ->and(CachedModelUrl::query()->pluck('url')->all())->toBe(['https://shared-addresses.test/page-1']);
    Storage::disk('page_cache')->assertMissing($files);
});

it('clears the other addresses when one of them fails, and still reports the failure', function (): void {
    Storage::fake('page_cache');
    Queue::fake();
    [$siteDomain, $files] = siteOfSharedAddressesForClearTest(addresses: 3, pages: 1);
    $failing = CachedModelUrl::query()->oldest('id')->firstOrFail()->id;
    DB::listen(static function (QueryExecuted $query) use ($failing): void {
        throw_if(str_starts_with(strtolower($query->sql), 'delete from') && str_contains($query->toRawSql(), '(' . $failing . ')'), RuntimeException::class, 'The first address failed.');
    });

    expect(static fn (): int => ClearCachedUrlsForSurrogateKeysAction::run(['site-' . $siteDomain->site_id]))
        ->toThrow(RuntimeException::class, 'The first address failed.');
    Storage::disk('page_cache')->assertMissing($files);
});

it('queues one clear for each site while it waits, and another once it has started', function (): void {
    Storage::fake('page_cache');
    Queue::fake();
    $keys = static fn (): array => array_map(static fn (UniqueJobDecorator $job): array => $job->getParameters()[0], queuedJobsForClearTest());

    event(new FrontendSurrogateKeysInvalidated(['site-1']));
    event(new FrontendSurrogateKeysInvalidated(['site-1', 'site-2', 'page-7']));
    event(new FrontendSurrogateKeysInvalidated(['site-2']));

    expect($keys())->toBe([['site-1'], ['page-7'], ['site-2']]);

    queuedJobsForClearTest()[0]->handle();
    event(new FrontendSurrogateKeysInvalidated(['site-1']));

    expect($keys())->toBe([['site-1'], ['page-7'], ['site-2'], ['site-1']]);
});

it('does not join a waiting clear before its own change is saved', function (): void {
    Storage::fake('page_cache');
    Queue::fake();

    DB::transaction(static function (): void {
        event(new FrontendSurrogateKeysInvalidated(['site-1']));

        expect(queuedJobsForClearTest())->toBe([])
            ->and(new UniqueLock(resolve(Repository::class))->acquire(ClearCachedUrlsForSurrogateKeysAction::makeJob(['site-1'])))->toBeTrue();
        new UniqueLock(resolve(Repository::class))->release(ClearCachedUrlsForSurrogateKeysAction::makeJob(['site-1']));
    });

    expect(queuedJobsForClearTest())->toHaveCount(1);
});
