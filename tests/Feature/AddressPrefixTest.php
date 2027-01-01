<?php

declare(strict_types=1);

use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Models\Translation;
use Capell\HtmlCache\Support\Cache\PageCache;
use Capell\HtmlCache\Tests\HtmlCacheTestCase;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

uses(HtmlCacheTestCase::class);

// Catches: an address that shows another page of the site, and a site behind a proxy whose pages are made anew for
// every visitor. The pages are real ones, answered by the route that answers visitors.
beforeEach(function (): void {
    Storage::fake('page_cache');
    config(['capell-html-cache.enabled' => true, 'capell-html-cache.write_enabled' => true]);

    $domain = SiteDomain::factory()->create(['scheme' => 'https', 'domain' => 'example.test', 'path' => null, 'port' => null]);

    foreach (['/first' => 'The first page', '/second/first' => 'The second page'] as $address => $title) {
        $page = Page::factory()->site($domain->site)->withTranslations($domain->language)->create(['visible_from' => now()->subDay()]);
        Translation::query()->where('translatable_type', $page->getMorphClass())->where('translatable_id', $page->id)->update(['title' => $title]);
        PageUrl::factory()->page($page)->site($domain->site)->language($domain->language)->create(['url' => $address]);
    }

    TrustProxies::at('*');
});

afterEach(function (): void {
    TrustProxies::flushState();
    Request::setTrustedProxies([], 0);
});

function addressPrefixStoredCopy(): string
{
    $copy = resolve(PageCache::class)->getCachePage(Request::create('https://example.test/first'));

    return is_string($copy) ? $copy : '';
}

it('shows the page of an address after the same path was visited under a folder', function (string $folder): void {
    $response = $this->get('https://example.test/first', ['X-Forwarded-Prefix' => $folder]);

    $this->get('https://example.test/first')->assertOk()->assertSee('The first page')->assertDontSee('The second page');
    expect(addressPrefixStoredCopy())->toContain('The first page')->not->toContain('The second page')
        // A CDN keeps copies under the address as well.
        ->and((string) $response->headers->get('Cache-Control'))->toContain('no-store')->not->toContain('public');
})->with(['a folder with a page' => '/second', 'a folder without one' => '/nowhere']);

it('shows a visitor under a folder the page of that folder, not the stored one', function (): void {
    $this->get('https://example.test/first')->assertOk()->assertSee('The first page');

    $this->get('https://example.test/first', ['X-Forwarded-Prefix' => '/second'])->assertOk()->assertSee('The second page');
});

it('keeps the stored page of an address when the same path is visited under a folder that is never stored', function (): void {
    config(['capell-html-cache.bypass.paths' => ['second/*']]);
    $this->get('https://example.test/first')->assertOk();
    expect(addressPrefixStoredCopy())->toContain('The first page');

    $this->get('https://example.test/first', ['X-Forwarded-Prefix' => '/second'])->assertOk();

    expect(addressPrefixStoredCopy())->toContain('The first page');
});

it('gives visitors the stored page behind an ordinary proxy', function (array $headers, ?int $trustedHeaders): void {
    if ($trustedHeaders !== null) {
        TrustProxies::withHeaders($trustedHeaders);
    }

    $headers += ['X-Forwarded-For' => '203.0.113.9', 'X-Forwarded-Proto' => 'https', 'X-Forwarded-Host' => 'example.test', 'X-Forwarded-Port' => '443'];

    // The proxy speaks http to the application.
    $this->get('http://example.test/first', $headers)->assertOk()->assertSee('The first page')->assertHeader('X-Frontend-Cache', 'MISS');
    $this->get('http://example.test/first', $headers)->assertOk()->assertSee('The first page')->assertHeader('X-Frontend-Cache', 'HIT');
})->with([
    'that names no folder' => [[], null],
    'that names the top folder' => [['X-Forwarded-Prefix' => '/'], null],
    'that leaves the folder empty' => [['X-Forwarded-Prefix' => ''], null],
    'whose folder the site does not listen to' => [
        ['X-Forwarded-Prefix' => '/second'],
        Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_HOST | Request::HEADER_X_FORWARDED_PORT | Request::HEADER_X_FORWARDED_PROTO,
    ],
]);

it('gives visitors the stored page where no proxy is trusted', function (): void {
    TrustProxies::at([]);

    $this->get('https://example.test/first', ['X-Forwarded-Prefix' => '/second'])->assertOk()->assertSee('The first page');
    $this->get('https://example.test/first')->assertOk()->assertHeader('X-Frontend-Cache', 'HIT');
});
