<?php

declare(strict_types=1);

use Capell\Core\Models\SiteDomain;
use Capell\HtmlCache\Support\Cache\HtmlCachePublicationGuard;
use Capell\HtmlCache\Tests\HtmlCacheTestCase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

uses(HtmlCacheTestCase::class);

beforeEach(function (): void {
    Storage::fake('page_cache');
    Queue::fake();
    config()->set('capell-html-cache.enabled', true);
    config()->set('capell-html-cache.write_enabled', true);
    config()->set('capell-html-cache.invalidation_mode', 'scheduled');
});

it('stamps a render with the site the request is served by', function (): void {
    $domain = SiteDomain::factory()->createOne(['scheme' => 'https', 'domain' => 'cache.example', 'path' => null]);
    $request = Request::create('https://cache.example/pricing');

    expect(resolve(HtmlCachePublicationGuard::class)->capture($request))->not->toBeNull()
        ->and($request->attributes->get(HtmlCachePublicationGuard::REQUEST_SITE_ATTRIBUTE))->toBe($domain->site_id);
});

it('keeps the all-sites stamp, and reports it, when the request site cannot be loaded', function (): void {
    Exceptions::fake();
    $domain = SiteDomain::factory()->createOne(['scheme' => 'https', 'domain' => 'cache.example', 'path' => null]);
    // A site with no translation for its domain's language cannot be loaded by Core's resolver.
    $domain->site->translations()->delete();
    $request = Request::create('https://cache.example/pricing');

    expect(resolve(HtmlCachePublicationGuard::class)->capture($request))->not->toBeNull()
        ->and($request->attributes->has(HtmlCachePublicationGuard::REQUEST_SITE_ATTRIBUTE))->toBeTrue()
        ->and($request->attributes->get(HtmlCachePublicationGuard::REQUEST_SITE_ATTRIBUTE))->toBeNull();

    Exceptions::assertReported(fn (Exception $exception): bool => str_contains($exception->getMessage(), 'No translation found for site'));
});

it('keeps the all-sites stamp without reporting it when no site answers the host', function (): void {
    Exceptions::fake();
    SiteDomain::factory()->createOne(['scheme' => 'https', 'domain' => 'cache.example', 'path' => null]);
    $request = Request::create('https://unknown.example/pricing');

    expect(resolve(HtmlCachePublicationGuard::class)->capture($request))->not->toBeNull()
        ->and($request->attributes->get(HtmlCachePublicationGuard::REQUEST_SITE_ATTRIBUTE))->toBeNull();

    Exceptions::assertNothingReported();
});
