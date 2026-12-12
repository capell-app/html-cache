<?php

declare(strict_types=1);

use Capell\Core\Models\SiteDomain;
use Capell\HtmlCache\Support\Cache\PageCache;
use Capell\HtmlCache\Tests\HtmlCacheTestCase;
use Capell\Tests\Fixtures\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;

/*
 * Some sign-ins leave nothing on the request for the cache to see beforehand: Auth::once(),
 * setUser(), and guards that read their own token (Passport's laravel_token cookie, viaRequest
 * guards). The render still greets that user, so it must never become the shared copy.
 */

uses(HtmlCacheTestCase::class);

beforeEach(function (): void {
    Storage::fake('page_cache');
    config([
        'capell-html-cache.enabled' => true,
        'capell-html-cache.write_enabled' => true,
        'session.cookie' => 'capell_session',
        'auth.guards.customer' => ['driver' => 'session', 'provider' => 'users'],
        'auth.guards.partner' => ['driver' => 'partner-token', 'provider' => 'users'],
    ]);
    SiteDomain::factory()->create(['scheme' => 'https', 'domain' => 'example.test', 'path' => null]);
    User::factory()->create(['name' => 'Alice Example', 'email' => 'alice@example.test']);

    // Stands in for a token guard such as Passport's: it signs in from a header the cache does not know.
    Auth::viaRequest('partner-token', static fn (Request $request): ?Authenticatable => $request->headers->get('X-Partner-Token') === 'alice'
        ? User::query()->where('email', 'alice@example.test')->first()
        : null);

    $page = static fn (?Authenticatable $user): Response => response(
        '<html><body><main><p>Offers for ' . e($user instanceof User ? $user->name : 'everyone') . '</p></main></body></html>',
        200,
        ['Content-Type' => 'text/html'],
    );

    Route::get('/once-offers', static function (Request $request) use ($page): Response {
        if ($request->headers->has('X-Sign-In')) {
            Auth::onceUsingId(User::query()->where('email', 'alice@example.test')->value('id'));
        }

        return $page(Auth::user());
    })->middleware(['frontend.no_session_cookies_on_cache', 'web', 'frontend.cache']);

    Route::get('/set-user-offers', static function (Request $request) use ($page): Response {
        if ($request->headers->has('X-Sign-In')) {
            Auth::guard('customer')->setUser(User::query()->where('email', 'alice@example.test')->firstOrFail());
        }

        return $page(Auth::guard('customer')->user());
    })->middleware(['frontend.no_session_cookies_on_cache', 'web', 'frontend.cache']);

    Route::get('/partner-offers', static fn (): Response => $page(Auth::guard('partner')->user()))
        ->middleware(['frontend.no_session_cookies_on_cache', 'web', 'frontend.cache']);
});

function userSetDuringRenderSharedCopy(string $url): ?string
{
    $copy = resolve(PageCache::class)->getCachePage(Request::create($url));

    return is_string($copy) ? $copy : null;
}

it('keeps a render signed in during the request out of the shared copy', function (string $path, array $signIn): void {
    $url = 'https://example.test' . $path;

    $signedIn = $this->withHeaders($signIn)->get($url);

    $signedIn->assertOk()->assertSee('Offers for Alice Example');
    expect(userSetDuringRenderSharedCopy($url))->toBeNull()
        ->and((string) $signedIn->headers->get('Cache-Control'))->toContain('private')->toContain('no-store')->not->toContain('s-maxage');

    // A different visitor with nothing on the request still gets, and stores, the anonymous page.
    $this->defaultHeaders = [];
    $this->flushSession();
    auth()->forgetGuards();
    $anonymous = $this->get($url);

    $anonymous->assertOk()->assertSee('Offers for everyone')->assertDontSee('Alice Example');
    expect(userSetDuringRenderSharedCopy($url))->toContain('Offers for everyone')->not->toContain('Alice Example');
})->with([
    'Auth::onceUsingId()' => ['/once-offers', ['X-Sign-In' => '1']],
    'setUser() on another session guard' => ['/set-user-offers', ['X-Sign-In' => '1']],
    'a token guard built with viaRequest' => ['/partner-offers', ['X-Partner-Token' => 'alice']],
]);
