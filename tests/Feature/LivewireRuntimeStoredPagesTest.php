<?php

declare(strict_types=1);

use Capell\Core\Models\SiteDomain;
use Capell\HtmlCache\Actions\BuildHtmlCacheEligibilityReportAction;
use Capell\HtmlCache\Actions\ProcessStaleHtmlCacheAction;
use Capell\HtmlCache\Enums\HtmlCacheEligibilityReason;
use Capell\HtmlCache\Http\Middleware\HtmlCacheMiddleware;
use Capell\HtmlCache\Models\CachedModelUrl;
use Capell\HtmlCache\Models\StaleCachedUrl;
use Capell\HtmlCache\Support\Cache\HtmlCachePathResolver;
use Capell\HtmlCache\Tests\HtmlCacheTestCase;
use Capell\Tests\Support\Concerns\UsesIsolatedMigrationDatabase;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

uses(HtmlCacheTestCase::class, UsesIsolatedMigrationDatabase::class);

/*
 * A Livewire component whose page does not carry Livewire's script is a form that does nothing. The first
 * visitor is spared, because Livewire adds the script as the response leaves; the stored copy is not.
 */

const LIVE_PART = '<main><div wire:snapshot="{}" wire:id="a1">The form is not available yet.</div></main>';
const LIVE_SCRIPT = '<script src="https://example.test/livewire/livewire.js" data-csrf="" data-update-uri="https://example.test/livewire/update"></script>';

beforeEach(function (): void {
    config()->set('capell-html-cache.enabled', true);
    config()->set('capell-html-cache.write_enabled', true);
    config()->set('capell-html-cache.filesystem_ttl_seconds', 3600);
    Cache::clear();
    Storage::fake('page_cache');
    SiteDomain::factory()->create(['scheme' => 'https', 'domain' => 'example.test', 'path' => null]);
});

function visitContactPage(string $origin, string $method = SymfonyRequest::METHOD_GET): SymfonyResponse
{
    $request = Request::create('https://example.test/contact', $method);
    app()->instance('request', $request);

    return resolve(HtmlCacheMiddleware::class)->handle(
        $request,
        static fn (): Response => response($origin, SymfonyResponse::HTTP_OK, ['Content-Type' => 'text/html; charset=utf-8']),
    );
}

function storedContactPath(): string
{
    return 'https.example.test/contact.html';
}

it('never stores a page that holds a live part without the script it needs', function (): void {
    $response = visitContactPage(LIVE_PART);

    expect($response->getContent())->toBe(LIVE_PART)
        ->and((string) $response->headers->get('Cache-Control'))->toContain('no-store')
        ->and(Storage::disk('page_cache')->exists(storedContactPath()))->toBeFalse();

    $report = BuildHtmlCacheEligibilityReportAction::run(
        Request::create('https://example.test/contact'),
        response(LIVE_PART, SymfonyResponse::HTTP_OK, ['Content-Type' => 'text/html']),
    );

    expect($report->eligible)->toBeFalse()
        ->and($report->hasReason(HtmlCacheEligibilityReason::LivewireRuntimeMissing))->toBeTrue();
});

it('stores a page whose live part has its script, and a page without one', function (string $html): void {
    visitContactPage($html);

    expect(Storage::disk('page_cache')->get(storedContactPath()))->toContain('<main>')
        ->and(visitContactPage('<main>Not asked for</main>')->headers->get('X-Frontend-Cache'))->toBe('HIT');
})->with([
    'its script' => [LIVE_PART . LIVE_SCRIPT],
    'a script the theme bundles' => [LIVE_PART . '<script nonce="x">window.livewireScriptConfig = {"csrf":""};</script>'],
    'words about Livewire' => ['<main>Use <code>&lt;div wire:snapshot="{}"&gt;</code> here.</main>'],
]);

it('makes a page again that an earlier release stored without the script', function (): void {
    Storage::disk('page_cache')->put(storedContactPath(), LIVE_PART);

    // A question about the page changes nothing on disk.
    visitContactPage(LIVE_PART . LIVE_SCRIPT, SymfonyRequest::METHOD_HEAD);
    expect(Storage::disk('page_cache')->get(storedContactPath()))->toBe(LIVE_PART);

    $response = visitContactPage(LIVE_PART . LIVE_SCRIPT);

    expect($response->headers->get('X-Frontend-Cache'))->toBe('MISS')
        ->and($response->getContent())->toContain('data-update-uri')
        ->and(Storage::disk('page_cache')->get(storedContactPath()))->toContain('data-update-uri')
        ->and(visitContactPage('<main>Not asked for</main>')->headers->get('X-Frontend-Cache'))->toBe('HIT');
});

it('takes a page out of the store when a refresh cannot give it the script', function (): void {
    $siteDomain = SiteDomain::query()->sole();
    $url = 'https://example.test/contact';
    $hash = CachedModelUrl::hashUrl($url);
    Storage::disk('page_cache')->put(storedContactPath(), LIVE_PART);

    $kernel = Mockery::mock(Kernel::class);
    $kernel->shouldReceive('handle')->once()->andReturnUsing(static fn (Request $request): SymfonyResponse => resolve(HtmlCacheMiddleware::class)
        ->handle($request, static fn (): Response => response(LIVE_PART, SymfonyResponse::HTTP_OK, ['Content-Type' => 'text/html'])));
    $kernel->shouldReceive('terminate')->once();
    app()->instance(Kernel::class, $kernel);

    $staleCachedUrl = StaleCachedUrl::query()->create([
        'url' => $url,
        'url_hash' => $hash,
        'path' => '/contact',
        'stale_key' => StaleCachedUrl::staleKey($hash, $siteDomain->site_id, $siteDomain->id, '/contact'),
        'site_id' => $siteDomain->site_id,
        'site_domain_id' => $siteDomain->getKey(),
        'language_id' => $siteDomain->language_id,
        'cache_path' => storedContactPath(),
        'error_cache_path' => resolve(HtmlCachePathResolver::class)->pathForUrl('/contact', $siteDomain, error: true),
        'reason' => 'manual_clear',
        'status' => StaleCachedUrl::STATUS_PENDING,
    ]);

    ProcessStaleHtmlCacheAction::run(1);

    expect($staleCachedUrl->refresh()->status)->toBe(StaleCachedUrl::STATUS_NOT_APPLICABLE)
        ->and($staleCachedUrl->last_error)->toContain('Reason: livewire_runtime_missing')
        ->and(Storage::disk('page_cache')->exists(storedContactPath()))->toBeFalse();
});
