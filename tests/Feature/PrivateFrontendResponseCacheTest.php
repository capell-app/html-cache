<?php

declare(strict_types=1);

use Capell\Core\Models\SiteDomain;
use Capell\Frontend\Contracts\CacheBypassResolver;
use Capell\Frontend\Support\Cache\PrivateFrontendResponse;
use Capell\HtmlCache\Http\Middleware\HtmlCacheMiddleware;
use Capell\HtmlCache\Support\Cache\HtmlCachePathResolver;
use Capell\HtmlCache\Tests\HtmlCacheTestCase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

uses(HtmlCacheTestCase::class);

beforeEach(function (): void {
    Storage::fake('page_cache');
    Queue::fake();
    config()->set('capell-html-cache.enabled', true);
    config()->set('capell-html-cache.write_enabled', true);
    config()->set('capell-html-cache.request_coalescing.enabled', false);
    $this->domain = SiteDomain::factory()->create(['scheme' => 'https', 'domain' => 'example.test', 'path' => null]);
});

function privateFrontendCacheRequest(string $path, bool $trustedWarm = false): Request
{
    $request = Request::create('https://example.test' . $path);
    $request->attributes->set(HtmlCacheMiddleware::BYPASS_CACHE_READ_ATTRIBUTE, $trustedWarm);
    app()->instance('request', $request);

    return $request;
}

function privateFrontendCacheRender(Request $request, bool $marked): Response
{
    return resolve(HtmlCacheMiddleware::class)->handle($request, static function (Request $request) use ($marked): Response {
        if ($marked) {
            PrivateFrontendResponse::mark($request);
        }

        return response('<main>Your orders</main>', 200, [
            'Content-Type' => 'text/html',
            'Cache-Control' => 'public, max-age=300, s-maxage=300',
        ]);
    });
}

it('keeps a marked application page out of the HTML cache while the same URL stays cacheable unmarked', function (): void {
    $path = resolve(HtmlCachePathResolver::class)->pathForUrl('/account', $this->domain);

    $request = privateFrontendCacheRequest('/account');
    $response = privateFrontendCacheRender($request, marked: true);

    expect($response->getContent())->toBe('<main>Your orders</main>')
        ->and($response->headers->get('Cache-Control'))->toContain('private', 'no-store')
        ->and($response->headers->get('Cache-Control'))->not->toContain('public')
        ->and($request->attributes->get(HtmlCacheMiddleware::PRIVATE_RESPONSE_ATTRIBUTE))->toBeTrue()
        ->and($request->attributes->get(HtmlCacheMiddleware::CACHE_WRITE_SUCCEEDED_ATTRIBUTE))->toBeFalse()
        ->and(Storage::disk('page_cache')->exists($path))->toBeFalse();

    privateFrontendCacheRender(privateFrontendCacheRequest('/account'), marked: false);

    expect(Storage::disk('page_cache')->exists($path))->toBeTrue();
});

it('fails closed for a marked page when HTML caching is disabled', function (): void {
    config()->set('capell-html-cache.enabled', false);

    $response = privateFrontendCacheRender(privateFrontendCacheRequest('/account'), marked: true);

    expect($response->headers->get('Cache-Control'))->toContain('private', 'no-store')
        ->and($response->headers->get('Cache-Control'))->not->toContain('public');
});

it('fails closed for a marked guest page when a custom resolver bypasses the cache', function (): void {
    app()->instance(CacheBypassResolver::class, new class implements CacheBypassResolver
    {
        #[Override]
        public function shouldBypass(): bool
        {
            return true;
        }
    });

    $response = privateFrontendCacheRender(privateFrontendCacheRequest('/account'), marked: true);

    expect($response->headers->get('Cache-Control'))->toContain('private', 'no-store')
        ->and($response->headers->get('Cache-Control'))->not->toContain('public');
});
