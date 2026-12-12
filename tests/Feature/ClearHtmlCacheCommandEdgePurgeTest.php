<?php

declare(strict_types=1);

use Capell\Core\Models\SiteDomain;
use Capell\HtmlCache\Actions\PurgeEdgeCacheAction;
use Capell\HtmlCache\Actions\ResolveEdgeCacheTagsAction;
use Capell\HtmlCache\Data\EdgeCachePurgeData;
use Capell\HtmlCache\Models\CachedModelUrl;
use Capell\HtmlCache\Support\Cache\HtmlCachePathResolver;
use Capell\HtmlCache\Support\Cache\PageCache;
use Capell\HtmlCache\Tests\HtmlCacheTestCase;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Bootstrap\SetRequestForConsole;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

uses(HtmlCacheTestCase::class);

/** A cached page with its tracking row, as a public render leaves it. */
function cachedPathForEdgePurge(SiteDomain $domain, string $path): string
{
    $url = 'https://example.test' . $path;
    $file = resolve(HtmlCachePathResolver::class)->pathForUrl($path, $domain);
    Storage::disk('page_cache')->put($file, 'old ' . $path);
    CachedModelUrl::query()->create([
        'url' => $url,
        'url_hash' => CachedModelUrl::hashUrl($url),
        'path' => $path,
        'site_id' => $domain->site_id,
        'site_domain_id' => $domain->getKey(),
        'language_id' => $domain->language_id,
        'cacheable_type' => $domain->getMorphClass(),
        'cacheable_id' => $domain->getKey(),
        'cached_at' => now(),
        'last_seen_at' => now(),
    ]);

    return $file;
}

/** @param  list<string>  $urls */
function assertEdgePurgeQueuedFor(array $urls): void
{
    PurgeEdgeCacheAction::assertPushed(1, static fn (PurgeEdgeCacheAction $action, array $parameters): bool => $parameters[0] instanceof EdgeCachePurgeData
        && $parameters[0]->urls === $urls
        && $parameters[0]->tags === array_map(ResolveEdgeCacheTagsAction::urlTag(...), $urls)
        && ! $parameters[0]->purgeAll);
}

beforeEach(function (): void {
    Storage::fake('page_cache');
    Queue::fake();
    config()->set('capell-html-cache.purge.driver', 'http');
    // The request Laravel builds for an Artisan run, from the application URL.
    config()->set('app.url', 'https://example.test');
    new SetRequestForConsole()->bootstrap(app());
    $this->domain = SiteDomain::factory()->createQuietly(['scheme' => 'https', 'domain' => 'example.test', 'path' => null]);
});

it('purges the edge copy of a cleared path once, and harmlessly again on a rerun', function (): void {
    $file = cachedPathForEdgePurge($this->domain, '/about');

    capell_artisan('capell:html-cache:clear', ['slug' => 'about'])
        ->expectsOutput('HTML cache cleared for "about". Edge purge queued for 1 URL(s).')
        ->assertSuccessful();

    expect(Storage::disk('page_cache')->exists($file))->toBeFalse();
    assertEdgePurgeQueuedFor(['https://example.test/about']);

    // The origin copy is already gone; the purge still queued covers the rerun.
    capell_artisan('capell:html-cache:clear', ['slug' => 'about'])
        ->expectsOutput('No HTML cache found for "about". Edge purge queued for 1 URL(s).')
        ->assertSuccessful();

    assertEdgePurgeQueuedFor(['https://example.test/about']);
});

it('purges the edge for a path with no origin copy, which an earlier clear may have left at the edge', function (): void {
    capell_artisan('capell:html-cache:clear', ['slug' => 'pricing'])
        ->expectsOutput('No HTML cache found for "pricing". Edge purge queued for 1 URL(s).')
        ->assertSuccessful();

    assertEdgePurgeQueuedFor(['https://example.test/pricing']);
});

it('purges the tracked URLs under a recursively cleared directory and nothing else', function (): void {
    $first = cachedPathForEdgePurge($this->domain, '/blog/first');
    $second = cachedPathForEdgePurge($this->domain, '/blog/second');
    $outside = cachedPathForEdgePurge($this->domain, '/about');
    $directory = dirname($first);
    // A recursive clear deletes the directory under the cache root the disk serves.
    app()->instance(PageCache::class, new PageCache(new Filesystem)->setCachePath(Storage::disk('page_cache')->path('')));

    capell_artisan('capell:html-cache:clear', ['slug' => $directory, '--recursive' => true])
        ->expectsOutput(sprintf('HTML cache cleared for "%s". Edge purge queued for 2 URL(s).', $directory))
        ->assertSuccessful();

    expect(Storage::disk('page_cache')->exists($first))->toBeFalse()
        ->and(Storage::disk('page_cache')->exists($second))->toBeFalse()
        ->and(Storage::disk('page_cache')->exists($outside))->toBeTrue();
    assertEdgePurgeQueuedFor(['https://example.test/blog/first', 'https://example.test/blog/second']);
});

it('says nothing about the edge when no edge purge driver is configured', function (): void {
    config()->set('capell-html-cache.purge.driver', 'null');
    cachedPathForEdgePurge($this->domain, '/about');

    capell_artisan('capell:html-cache:clear', ['slug' => 'about'])
        ->expectsOutput('HTML cache cleared for "about".')
        ->assertSuccessful();
});
