<?php

declare(strict_types=1);

use Capell\Core\Models\SiteDomain;
use Capell\HtmlCache\Actions\DeleteCachedUrlArtefactsAction;
use Capell\HtmlCache\Support\Cache\HtmlCachePathResolver;
use Capell\HtmlCache\Support\Cache\PageCache;
use Capell\HtmlCache\Tests\HtmlCacheTestCase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

uses(HtmlCacheTestCase::class);

beforeEach(function (): void {
    Storage::fake('page_cache');
    config()->set('capell-html-cache.enabled', true);
    config()->set('capell-html-cache.write_enabled', true);
});

it('evicts the keys a URL was cached under before its path changed', function (): void {
    // Bug caught: dropping the stored-path sweep leaves the old slug's page served after an edit.
    $domain = SiteDomain::factory()->create(['scheme' => 'https', 'domain' => 'example.test', 'path' => null]);
    $paths = resolve(HtmlCachePathResolver::class);
    $request = Request::create('https://example.test/new-slug');
    [$historicalPage, $historicalError] = $paths->historicalPathsForStoredPath('/old-slug', $request, $domain);
    $disk = Storage::disk('page_cache');
    $disk->put($historicalPage, 'old slug page');
    $disk->put($historicalError, 'old slug 404');
    $disk->put('unrelated.html', 'unrelated page');

    DeleteCachedUrlArtefactsAction::run($request, $domain, storedPaths: ['/old-slug']);

    expect($disk->exists($historicalPage))->toBeFalse()
        ->and($disk->exists($historicalError))->toBeFalse()
        ->and($disk->exists('unrelated.html'))->toBeTrue();
});

it('evicts the cached 404 page of the URL', function (): void {
    // Bug caught: dropping the error key keeps serving a stale 404 after the page is published.
    $domain = SiteDomain::factory()->create(['scheme' => 'https', 'domain' => 'example.test', 'path' => null]);
    $paths = resolve(HtmlCachePathResolver::class);
    $request = Request::create('https://example.test/now-published');
    $errorPath = $paths->pathForRequestUrl($request, $domain, error: true);
    $disk = Storage::disk('page_cache');
    $disk->put($errorPath, 'cached not found');
    $disk->put('unrelated.html', 'unrelated page');

    expect($errorPath)->toEndWith(PageCache::ERROR_EXTENSION);

    DeleteCachedUrlArtefactsAction::run($request, $domain);

    expect($disk->exists($errorPath))->toBeFalse()
        ->and($disk->exists('unrelated.html'))->toBeTrue();
});
