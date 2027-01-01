<?php

declare(strict_types=1);

use Capell\Core\Models\SiteDomain;
use Capell\HtmlCache\Http\Middleware\HtmlCacheMiddleware;
use Capell\HtmlCache\Tests\HtmlCacheTestCase;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;

uses(HtmlCacheTestCase::class);

// Catches: one visitor who chooses, with values the address does not show, what every later visitor sees there.
it('shows visitors the page of an address after somebody sent values inside a request for it', function (): void {
    Storage::fake('page_cache');
    config(['capell-html-cache.enabled' => true, 'capell-html-cache.write_enabled' => true]);
    SiteDomain::factory()->create(['scheme' => 'https', 'domain' => 'example.test', 'port' => null, 'path' => null]);

    Route::get('/months', static fn (Request $request): Response => response(
        '<p>Months, part ' . $request->integer('archives', 1) . '</p>',
        headers: ['Content-Type' => 'text/html', 'Cache-Control' => 'public'],
    ))->middleware(HtmlCacheMiddleware::class);

    $visitWithValues = fn () => $this->call('GET', 'https://example.test/months', server: ['CONTENT_TYPE' => 'application/json'], content: '{"archives":2}');

    $answer = $visitWithValues()->assertOk()->assertSee('Months, part 2');
    expect((string) $answer->headers->get('Cache-Control'))->toContain('no-store')->not->toContain('public');

    $this->get('https://example.test/months')->assertOk()->assertSee('Months, part 1');

    // Nor does it take the stored page away.
    $visitWithValues()->assertOk();
    $this->get('https://example.test/months')->assertOk()->assertSee('Months, part 1')->assertHeader('X-Frontend-Cache', 'HIT');
});
