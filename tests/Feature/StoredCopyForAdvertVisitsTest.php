<?php

declare(strict_types=1);

use Capell\Core\Models\SiteDomain;
use Capell\HtmlCache\Support\Cache\PageCache;
use Capell\HtmlCache\Tests\HtmlCacheTestCase;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Js;

uses(HtmlCacheTestCase::class);

// Catches: a crowd from an advert that has every page drawn anew, because each click carries its own number, and one
// visitor's number in the copy that everybody else is given.
beforeEach(function (): void {
    Storage::fake('page_cache');
    config(['capell-html-cache.enabled' => true, 'capell-html-cache.write_enabled' => true]);
    SiteDomain::factory()->create(['scheme' => 'https', 'domain' => 'example.test', 'path' => null]);
});

/** A page whose template prints the address in the way a site's own template may do it. */
function advertVisitPage(string $prints): void
{
    Route::get('/offer', static fn (Request $request): Response => response('<html><body><main>Offer</main><p>' . e(match ($prints) {
        'the address' => $request->fullUrl(),
        'the raw address' => $request->getRequestUri(),
        'the number asked for by name' => $request->string('fbclid') . '|' . $request->server->getString('QUERY_STRING'),
        'the address as data' => '',
        default => 'nothing',
    }) . '</p>' . ($prints === 'the address as data' ? '<script>const visit = ' . Js::from(['at' => urldecode($request->getRequestUri())]) . '</script>' : '') . '</body></html>', 200, ['Content-Type' => 'text/html']))->middleware('frontend.cache');
}

function advertVisitStoredCopy(): string
{
    $copy = resolve(PageCache::class)->getCachePage(Request::create('https://example.test/offer'));

    return is_string($copy) ? $copy : '';
}

it('gives a visitor from an advert the stored copy', function (string $name): void {
    advertVisitPage('nothing');
    $this->get('https://example.test/offer')->assertHeader('X-Frontend-Cache', 'MISS');

    $this->get('https://example.test/offer?' . $name . '=click-of-this-visitor')
        ->assertOk()->assertSee('Offer')->assertHeader('X-Frontend-Cache', 'HIT');
})->with(['fbclid', 'gclid', 'gbraid', 'wbraid', 'dclid', 'msclkid', 'ttclid', 'twclid', 'li_fat_id', 'mc_cid', 'mc_eid']);

it('never keeps the number of the visitor who came first in the copy for the next one', function (string $prints): void {
    advertVisitPage($prints);

    $this->get('https://example.test/offer?fbclid=click-of-the-first-visitor')->assertOk();
    $next = $this->get('https://example.test/offer?fbclid=click-of-the-second-visitor')->assertOk();

    expect((string) $next->getContent())->toContain('Offer')->not->toContain('first-visitor')
        ->and(advertVisitStoredCopy())->not->toContain('click-of');
})->with(['the address', 'the raw address', 'the number asked for by name']);

it('does not keep what somebody wrote into the address in place of a number', function (string $prints, string $query): void {
    advertVisitPage($prints);

    $this->get('https://example.test/offer?' . $query)->assertOk();

    expect(strtolower(advertVisitStoredCopy()))->not->toContain('mark');
})->with(['the raw address', 'the address as data'])->with(['fbclid=mark%2F%22%3Cb%3E', 'fbclid[mark]=1', 'fbclid=mark%20two', 'fbclid=MARK']);

it('keeps a page although it has a word of the campaign in it', function (): void {
    config(['capell-html-cache.bypass.ignored_query_parameters' => ['utm_*', 'fbclid']]);
    advertVisitPage('nothing');

    $this->get('https://example.test/offer?utm_campaign=offer&fbclid=click-of-this-visitor')->assertOk();

    expect(advertVisitStoredCopy())->toContain('Offer');
});

it('draws the page for a visit whose address says something else', function (string $query): void {
    advertVisitPage('nothing');
    $this->get('https://example.test/offer')->assertHeader('X-Frontend-Cache', 'MISS');

    expect($this->get('https://example.test/offer?' . $query)->assertOk()->headers->get('X-Frontend-Cache'))->not->toBe('HIT');
})->with(['a campaign' => 'utm_source=letter', 'a campaign with a number' => 'utm_source=letter&fbclid=x', 'a choice' => 'colour=blue&gclid=x', 'a list' => 'fbclid_note=x']);
