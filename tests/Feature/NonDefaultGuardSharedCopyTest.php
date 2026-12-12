<?php

declare(strict_types=1);

use Capell\Core\Models\SiteDomain;
use Capell\HtmlCache\Support\Cache\PageCache;
use Capell\HtmlCache\Tests\HtmlCacheTestCase;
use Capell\Tests\Fixtures\Models\User;
use Illuminate\Auth\SessionGuard;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/*
 * A visitor can be signed in through a guard other than the default one, for example a
 * customer or panel guard. $request->user() asks only the default guard, so it does not show
 * that visitor. These tests drive real routes through the frontend cache middleware stack and
 * check that such a visitor's render never becomes the shared copy other visitors are served.
 */

uses(HtmlCacheTestCase::class);

beforeEach(function (): void {
    Storage::fake('page_cache');
    config([
        'capell-html-cache.enabled' => true,
        'capell-html-cache.write_enabled' => true,
        'session.cookie' => 'capell_session',
        'auth.guards.customer' => ['driver' => 'session', 'provider' => 'users'],
    ]);
    SiteDomain::factory()->create(['scheme' => 'https', 'domain' => 'example.test', 'path' => null]);

    // A public page whose render greets a visitor signed in through the customer guard.
    Route::get('/offers', static function (): Response {
        $customer = auth('customer')->user();
        $body = $customer instanceof User
            ? '<p>Offers for ' . e($customer->name) . '</p>'
            : '<p>Offers for everyone</p>';

        return response('<html><body><main>' . $body . '</main></body></html>', 200, ['Content-Type' => 'text/html']);
    })->middleware(['frontend.no_session_cookies_on_cache', 'web', 'frontend.cache']);
});

function nonDefaultGuardSharedCopy(string $url): ?string
{
    $copy = resolve(PageCache::class)->getCachePage(Request::create($url));

    return is_string($copy) ? $copy : null;
}

function customerGuardRememberedUser(): User
{
    $user = User::factory()->create(['name' => 'Alice Example']);
    $user->forceFill(['remember_token' => Str::random(60)])->save();

    return $user;
}

it('keeps a visitor remembered only by a non-default guard out of the shared copy', function (): void {
    $user = customerGuardRememberedUser();
    $recallerName = 'remember_customer_' . sha1(SessionGuard::class);
    $url = 'https://example.test/offers';

    // Only the customer guard's remember-me cookie: no session cookie, no default-guard sign-in.
    $signedIn = $this->withCookie($recallerName, sprintf('%d|%s|%s', $user->id, $user->getRememberToken(), $user->getAuthPassword()))
        ->get($url);

    $signedIn->assertOk()->assertSee('Offers for Alice Example');
    expect(nonDefaultGuardSharedCopy($url))->toBeNull()
        ->and((string) $signedIn->headers->get('Cache-Control'))->toContain('private')->toContain('no-store');

    // A different visitor: no cookies, a fresh session and no guard state from the last request.
    $this->defaultCookies = [];
    $this->flushSession();
    auth()->forgetGuards();
    $anonymous = $this->get($url);

    $anonymous->assertOk()->assertSee('Offers for everyone')->assertDontSee('Alice Example');
    expect(nonDefaultGuardSharedCopy($url))->toContain('Offers for everyone')->not->toContain('Alice Example');
});

it('keeps a visitor signed in to a non-default guard by session out of the shared copy on a shared-session path', function (): void {
    // The application declared this path's anonymous sessions safe to share.
    config(['capell-html-cache.anonymous_session_cookie.shared_paths' => ['offers']]);
    $user = customerGuardRememberedUser();
    $url = 'https://example.test/offers';

    $this->withSession(['login_customer_' . sha1(SessionGuard::class) => $user->getAuthIdentifier()]);
    $signedIn = $this->get($url);

    $signedIn->assertOk()->assertSee('Offers for Alice Example');
    expect(nonDefaultGuardSharedCopy($url))->toBeNull()
        ->and((string) $signedIn->headers->get('Cache-Control'))->toContain('private')->toContain('no-store');
});

it('keeps a visitor signed in to a non-default guard out of a shared-session path whose route asks for public caching', function (): void {
    config(['capell-html-cache.anonymous_session_cookie.shared_paths' => ['public-offers']]);
    Route::get('/public-offers', static function (): Response {
        $customer = auth('customer')->user();
        $body = $customer instanceof User ? 'Offers for ' . e($customer->name) : 'Offers for everyone';

        return response('<html><body><main><p>' . $body . '</p></main></body></html>', 200, [
            'Content-Type' => 'text/html',
            'Cache-Control' => 'public, max-age=60, s-maxage=600',
        ]);
    })->middleware(['frontend.no_session_cookies_on_cache', 'web', 'frontend.cache']);
    $user = customerGuardRememberedUser();
    $url = 'https://example.test/public-offers';

    // A real session cookie whose session holds only the customer guard's login key.
    $this->withSession(['login_customer_' . sha1(SessionGuard::class) => $user->getAuthIdentifier()]);
    $signedIn = $this->withCookie('capell_session', session()->getId())->get($url);

    $signedIn->assertOk()->assertSee('Offers for Alice Example');
    expect(nonDefaultGuardSharedCopy($url))->toBeNull()
        ->and((string) $signedIn->headers->get('Cache-Control'))->toContain('private')->toContain('no-store')->not->toContain('s-maxage');
});

it('treats a remember-me cookie it cannot read as anonymous', function (): void {
    $url = 'https://example.test/offers';

    // EncryptCookies keeps a cookie it cannot decrypt (for example after an APP_KEY rotation) with a null value.
    $response = $this->withUnencryptedCookie('remember_customer_' . sha1(SessionGuard::class), 'not-encrypted')->get($url);

    $response->assertOk()->assertSee('Offers for everyone');
    expect(nonDefaultGuardSharedCopy($url))->toContain('Offers for everyone');
});

it('keeps serving and caching pages when a configured session guard cannot be built', function (): void {
    config(['auth.guards.broken' => ['driver' => 'session', 'provider' => 'missing-provider']]);
    $url = 'https://example.test/offers';

    $response = $this->get($url);

    $response->assertOk()->assertSee('Offers for everyone');
    expect(nonDefaultGuardSharedCopy($url))->toContain('Offers for everyone');
});

it('reports a session guard that cannot be built once per request, not on every check', function (): void {
    config(['auth.guards.broken' => ['driver' => 'session', 'provider' => 'missing-provider']]);
    Exceptions::fake();

    // The cache middleware stack asks whether the visitor is signed in several times per request.
    $this->get('https://example.test/offers')->assertOk();

    Exceptions::assertReportedCount(1);

    // A second request builds its guards afresh, so a guard fixed between requests is used.
    $this->get('https://example.test/offers?page=2')->assertOk();

    Exceptions::assertReportedCount(2);
});
