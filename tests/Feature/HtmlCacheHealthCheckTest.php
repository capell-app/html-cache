<?php

declare(strict_types=1);

use Capell\Core\Data\Diagnostics\DoctorCheckResultData;
use Capell\Frontend\Support\Routing\FrontendRouteMiddlewareRegistry;
use Capell\HtmlCache\Health\HtmlCacheHealthCheck;
use Capell\HtmlCache\Http\Middleware\HtmlCacheMiddleware;
use Capell\HtmlCache\Tests\HtmlCacheTestCase;
use Capell\Tests\Support\Concerns\UsesIsolatedMigrationDatabase;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

uses(HtmlCacheTestCase::class, UsesIsolatedMigrationDatabase::class);

it('passes all diagnostics when the cache is fully wired', function (): void {
    Storage::fake('page_cache');
    config()->set('capell-html-cache.invalidation.mode', 'instant');

    $results = HtmlCacheHealthCheck::runDiagnostics();

    expect($results)->toHaveCount(8)
        ->and($results->every(static fn (DoctorCheckResultData $result): bool => $result->passed))->toBeTrue()
        ->and(HtmlCacheHealthCheck::passed())->toBeTrue();
});

it('accepts a Windows absolute page cache root regardless of the host operating system', function (): void {
    $disk = Mockery::mock(Filesystem::class);
    $disk->shouldReceive('path')->once()->with('')->andReturn('C:\\inetpub\\capell\\storage\\page-cache');

    Storage::shouldReceive('disk')->once()->with('page_cache')->andReturn($disk);

    expect((new HtmlCacheHealthCheck)->pageCacheDiskSupportsLocalPaths())->toBeTrue();
});

it('warns when multiple web nodes use node local cache storage without an edge purge driver', function (): void {
    Storage::fake('page_cache');
    config()->set('capell-html-cache.deployment.web_node_count', 2);
    config()->set('capell-html-cache.deployment.shared_page_cache', false);
    config()->set('capell-html-cache.purge.driver', 'null');

    $result = (new HtmlCacheHealthCheck)->multiNodePurgeSafetyCheck();

    expect($result->passed)->toBeFalse()
        ->and($result->message)->toContain('2 web nodes')
        ->and($result->message)->toContain('node-local')
        ->and($result->remediation)->toContain('shared POSIX')
        ->and($result->remediation)->toContain('Cloudflare')
        ->and(HtmlCacheHealthCheck::passed())->toBeFalse();
});

it('accepts an acknowledged shared page cache for multiple web nodes', function (): void {
    Storage::fake('page_cache');
    config()->set('capell-html-cache.deployment.web_node_count', 3);
    config()->set('capell-html-cache.deployment.shared_page_cache', true);
    config()->set('capell-html-cache.purge.driver', 'null');

    $result = (new HtmlCacheHealthCheck)->multiNodePurgeSafetyCheck();

    expect($result->passed)->toBeTrue()
        ->and($result->message)->toContain('3 web nodes')
        ->and($result->message)->toContain('shared page_cache')
        ->and($result->remediation)->toBeNull();
});

it('warns when an edge purge driver is configured over node-local storage for multiple web nodes', function (): void {
    Storage::fake('page_cache');
    config()->set('capell-html-cache.deployment.web_node_count', 4);
    config()->set('capell-html-cache.deployment.shared_page_cache', false);
    config()->set('capell-html-cache.purge.driver', 'cloudflare');

    $result = (new HtmlCacheHealthCheck)->multiNodePurgeSafetyCheck();

    expect($result->passed)->toBeFalse()
        ->and($result->message)->toContain('4 web nodes')
        ->and($result->message)->toContain('cloudflare')
        ->and($result->message)->toContain('withdrawn HTML')
        ->and($result->remediation)->toContain('does not replace')
        ->and(HtmlCacheHealthCheck::passed())->toBeFalse();
});

it('reports the disk writable, middleware wired, and tables present checks individually', function (): void {
    Storage::fake('page_cache');

    $check = new HtmlCacheHealthCheck;

    expect($check->isPageCacheDiskWritable())->toBeTrue()
        ->and($check->isFrontendCacheMiddlewareWired())->toBeTrue()
        ->and($check->hasFrontendCacheMiddlewareAlias())->toBeTrue()
        ->and($check->frontendCacheMiddlewareIsInFrontendStack())->toBeTrue()
        ->and($check->missingTables())->toBe([]);
});

it('cleans up the writable disk probe file', function (): void {
    Storage::fake('page_cache');

    $check = new HtmlCacheHealthCheck;

    expect($check->isPageCacheDiskWritable())->toBeTrue()
        ->and(Storage::disk('page_cache')->allFiles())->toBe([]);
});

it('fails the storage tables diagnostic when an html cache table is missing', function (): void {
    Storage::fake('page_cache');

    Schema::drop('stale_cached_urls');

    $check = new HtmlCacheHealthCheck;
    $result = $check->storageTablesCheck();

    expect($result->passed)->toBeFalse()
        ->and($result->message)->toContain('stale_cached_urls')
        ->and($result->remediation)->not->toBeNull()
        ->and(HtmlCacheHealthCheck::passed())->toBeFalse();
});

it('fails the middleware diagnostic when the frontend.cache alias is not wired', function (): void {
    Storage::fake('page_cache');

    Route::aliasMiddleware('frontend.cache', stdClass::class);

    $check = new HtmlCacheHealthCheck;
    $result = $check->frontendCacheMiddlewareWiredCheck();

    expect($result->passed)->toBeFalse()
        ->and($result->remediation)->not->toBeNull();

    Route::aliasMiddleware('frontend.cache', HtmlCacheMiddleware::class);
});

it('fails the middleware diagnostic when the frontend cache alias is missing from the frontend stack', function (): void {
    Storage::fake('page_cache');

    app()->instance(FrontendRouteMiddlewareRegistry::class, new FrontendRouteMiddlewareRegistry);

    $check = new HtmlCacheHealthCheck;
    $result = $check->frontendCacheMiddlewareWiredCheck();

    expect($check->hasFrontendCacheMiddlewareAlias())->toBeTrue()
        ->and($check->frontendCacheMiddlewareIsInFrontendStack())->toBeFalse()
        ->and($result->passed)->toBeFalse()
        ->and($result->remediation)->not->toBeNull();
});

it('does not require the stale command while invalidation mode is instant', function (): void {
    config()->set('capell-html-cache.invalidation.mode', 'instant');

    $result = (new HtmlCacheHealthCheck)->staleProcessingCommandRegisteredCheck();

    expect($result->passed)->toBeTrue()
        ->and($result->message)->toContain('instant');
});

it('passes the stale command diagnostic while invalidation mode is scheduled and the command is registered', function (): void {
    config()->set('capell-html-cache.invalidation.mode', 'scheduled');

    $check = new HtmlCacheHealthCheck;

    expect($check->isStaleProcessingCommandRegistered())->toBeTrue()
        ->and($check->staleProcessingCommandRegisteredCheck()->passed)->toBeTrue();
});

it('fails the stale command diagnostic when scheduled mode is active and the command is missing', function (): void {
    config()->set('capell-html-cache.invalidation.mode', 'scheduled');

    $originalKernel = resolve(ConsoleKernel::class);
    $kernel = Mockery::mock($originalKernel)->makePartial();
    $kernel->shouldReceive('all')->once()->andReturn([]);

    app()->instance(ConsoleKernel::class, $kernel);

    $result = (new HtmlCacheHealthCheck)->staleProcessingCommandRegisteredCheck();

    expect($result->passed)->toBeFalse()
        ->and($result->message)->toContain('capell:html-cache:process-stale')
        ->and($result->remediation)->not->toBeNull();
});
