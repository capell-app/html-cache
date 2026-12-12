<?php

declare(strict_types=1);

use Capell\Core\Contracts\Rendering\RenderHookExtensionInterface;
use Capell\Core\Data\Rendering\RenderHookContext;
use Capell\Core\Models\SiteDomain;
use Capell\Frontend\Data\RenderHookContributionData;
use Capell\Frontend\Enums\RenderHookLocation;
use Capell\Frontend\Support\Render\RenderHookFragmentRegistry;
use Capell\Frontend\Support\Render\RenderHookRegistry;
use Capell\HtmlCache\Support\Cache\PageCache;
use Capell\HtmlCache\Tests\HtmlCacheTestCase;
use Capell\Tests\Fixtures\Models\User;
use Illuminate\Auth\SessionGuard;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Cookie;

/*
 * Signed-in visitors are served the shared copy of a public page. These tests drive real routes
 * through the frontend cache middleware stack, so the session, the cookie stripper and the cache
 * middleware all run as they do in production.
 */

uses(HtmlCacheTestCase::class);

beforeEach(function (): void {
    Storage::fake('page_cache');
    config([
        'capell-html-cache.enabled' => true,
        'capell-html-cache.write_enabled' => true,
        'session.cookie' => 'capell_session',
    ]);
    SiteDomain::factory()->create(['scheme' => 'https', 'domain' => 'example.test', 'path' => null]);
});

/**
 * A public page whose origin render differs for a signed-in visitor, as an unguarded template
 * would. With markers it also carries an authoring attribute and the visitor's CSRF token, which
 * the shared-copy inspector rejects; without them only the visitor's name differs, which no
 * inspector can recognise, so only the signed-in rule keeps it out of the shared copy.
 */
function registerSignedInCachePage(string $path, bool $withInspectableMarkers = true): void
{
    Route::get($path, static function () use ($withInspectableMarkers): Response {
        $user = auth()->user();
        // Core's anonymous-render middleware clears the request's user resolver for cacheable
        // pages, so code after it sees no user on the request while the guard still has one.
        request()->setUserResolver(static fn (): null => null);

        $body = match (true) {
            ! $user instanceof User => '<p>Welcome, visitor</p>',
            $withInspectableMarkers => '<p data-capell-editable="title">Signed in as ' . e($user->name) . '</p>'
                . '<meta name="csrf-token" content="' . csrf_token() . '">',
            default => '<p>Signed in as ' . e($user->name) . '</p>',
        };

        return response('<html><body><main>' . $body . '</main></body></html>', 200, ['Content-Type' => 'text/html']);
    })->middleware(['frontend.no_session_cookies_on_cache', 'web', 'frontend.cache']);
}

/**
 * Session data that signs the visitor in on the next request.
 *
 * @param  array<string, mixed>  $extra
 * @return array<string, mixed>
 */
function signedInSharedCacheSession(User $user, array $extra = []): array
{
    auth()->forgetGuards();
    $guardName = auth()->guard()->getName();
    auth()->forgetGuards();

    return [$guardName => $user->getAuthIdentifier(), ...$extra];
}

function sharedCacheCopy(string $url): ?string
{
    $copy = resolve(PageCache::class)->getCachePage(Request::create($url));

    return is_string($copy) ? $copy : null;
}

/**
 * @param  TestResponse<Symfony\Component\HttpFoundation\Response>  $response
 * @return list<string>
 */
function sharedCacheResponseCookieNames(TestResponse $response): array
{
    return array_values(array_map(
        static fn (Cookie $cookie): string => $cookie->getName(),
        $response->headers->getCookies(),
    ));
}

it('serves a signed-in visitor the shared copy privately, without their own data', function (): void {
    registerSignedInCachePage('/pricing');
    $url = 'https://example.test/pricing';

    $anonymous = $this->get($url);
    expect($anonymous->headers->get('X-Frontend-Cache'))->toBe('MISS')
        ->and(sharedCacheCopy($url))->toContain('Welcome, visitor');

    $this->withSession(signedInSharedCacheSession(User::factory()->create(['name' => 'Alice Example'])));
    $signedIn = $this->get($url);

    $cacheControl = (string) $signedIn->headers->get('Cache-Control');
    $signedIn->assertOk()
        ->assertSee('Welcome, visitor')
        ->assertDontSee('Alice Example')
        ->assertDontSee('data-capell-editable', false)
        ->assertDontSee('csrf-token', false);
    expect($signedIn->headers->get('X-Frontend-Cache'))->toBe('HIT')
        // The response refreshes the visitor's session cookie, so no shared cache may keep it.
        ->and($cacheControl)->toContain('private')->toContain('no-store')->not->toContain('public')
        ->and($signedIn->headers->get('CDN-Cache-Control'))->toBe('no-store')
        ->and(sharedCacheResponseCookieNames($signedIn))->toContain('capell_session')
        ->and(sharedCacheCopy($url))->not->toContain('Alice Example');
});

it('never writes a signed-in miss into the shared copy, even when the render looks anonymous', function (): void {
    registerSignedInCachePage('/features', withInspectableMarkers: false);
    $url = 'https://example.test/features';

    $this->withSession(signedInSharedCacheSession(User::factory()->create(['name' => 'Alice Example'])));
    $signedIn = $this->get($url);

    $signedIn->assertOk()->assertSee('Signed in as Alice Example');
    expect(sharedCacheCopy($url))->toBeNull()
        ->and($signedIn->headers->get('X-Frontend-Cache'))->toBe('BYPASS')
        ->and((string) $signedIn->headers->get('Cache-Control'))->toContain('private')->toContain('no-store');

    $this->flushSession();
    auth()->forgetGuards();
    $anonymous = $this->get($url);

    $anonymous->assertOk()->assertSee('Welcome, visitor')->assertDontSee('Alice Example');
    expect($anonymous->headers->get('X-Frontend-Cache'))->toBe('MISS')
        ->and(sharedCacheCopy($url))->toContain('Welcome, visitor')->not->toContain('Alice Example');
});

it('renders each signed-in visitor their own account fragment around the shared shell', function (): void {
    app()->instance(RenderHookFragmentRegistry::class, new RenderHookFragmentRegistry);
    $hooks = new RenderHookRegistry;
    app()->instance(RenderHookRegistry::class, $hooks);
    $hooks->contribute(RenderHookContributionData::extension(
        location: RenderHookLocation::BodyEnd,
        extension: new class implements RenderHookExtensionInterface
        {
            public function render(RenderHookContext $context): string
            {
                $user = auth()->user();

                return '<nav data-account>' . ($user instanceof User ? 'Account: ' . e($user->name) : 'Sign in') . '</nav>';
            }
        },
        owner: 'vendor/account-nav',
        key: 'account-nav',
        cacheSafe: false,
        fragment: true,
    ));
    Route::get('/docs', static fn (): Response => response(
        '<html><body><main>Shared docs</main>' . $hooks->renderAll(RenderHookLocation::BodyEnd) . '</body></html>',
        200,
        ['Content-Type' => 'text/html'],
    ))->middleware(['frontend.no_session_cookies_on_cache', 'web', 'frontend.cache']);
    $url = 'https://example.test/docs';

    $this->get($url)->assertSee('Sign in');
    expect(sharedCacheCopy($url))->toContain('Shared docs')->not->toContain('Sign in');

    $this->withSession(signedInSharedCacheSession(User::factory()->create(['name' => 'Alice Example'])));
    $alice = $this->get($url);
    $this->flushSession();
    auth()->forgetGuards();
    $this->withSession(signedInSharedCacheSession(User::factory()->create(['name' => 'Bob Example'])));
    $bob = $this->get($url);

    $alice->assertSee('Shared docs')->assertSee('Account: Alice Example')->assertDontSee('Bob Example');
    $bob->assertSee('Shared docs')->assertSee('Account: Bob Example')->assertDontSee('Alice Example');
    expect($alice->headers->get('X-Frontend-Cache'))->toBe('HIT')
        ->and($bob->headers->get('X-Frontend-Cache'))->toBe('HIT')
        ->and((string) $bob->headers->get('Cache-Control'))->toContain('private')->toContain('no-store')
        ->and(sharedCacheCopy($url))->not->toContain('Alice Example')->not->toContain('Bob Example');
});

it('renders privately for a signed-in visitor whose session carries a flashed message', function (): void {
    registerSignedInCachePage('/newsletter');
    $url = 'https://example.test/newsletter';
    $this->get($url);

    $this->withSession(signedInSharedCacheSession(User::factory()->create(['name' => 'Alice Example']), [
        'status' => 'Subscribed',
        '_flash.old' => ['status'],
    ]));

    $response = $this->get($url);

    $response->assertSee('Signed in as Alice Example');
    expect($response->headers->get('X-Frontend-Cache'))->not->toBe('HIT')
        ->and((string) $response->headers->get('Cache-Control'))->toContain('no-store')
        ->and(sharedCacheCopy($url))->not->toContain('Alice Example');
});

it('renders privately for a signed-in visitor on a path the application declared per-session', function (): void {
    config(['capell-html-cache.anonymous_session_cookie.private_paths' => ['briefs/*']]);
    registerSignedInCachePage('/briefs/current');
    $url = 'https://example.test/briefs/current';
    $this->get($url);
    expect(sharedCacheCopy($url))->toContain('Welcome, visitor');

    $this->withSession(signedInSharedCacheSession(User::factory()->create(['name' => 'Alice Example'])));
    $response = $this->get($url);

    $response->assertSee('Signed in as Alice Example');
    expect($response->headers->get('X-Frontend-Cache'))->not->toBe('HIT')
        ->and(sharedCacheCopy($url))->not->toContain('Alice Example');
});

it('keeps every signed-in visitor on a private render when the opt-out is set', function (): void {
    config(['capell-html-cache.cache_skip_authenticated' => true]);
    registerSignedInCachePage('/about');
    $url = 'https://example.test/about';
    $this->get($url);

    $this->withSession(signedInSharedCacheSession(User::factory()->create(['name' => 'Alice Example'])));
    $response = $this->get($url);

    $response->assertSee('Signed in as Alice Example');
    expect($response->headers->get('X-Frontend-Cache'))->not->toBe('HIT')
        ->and((string) $response->headers->get('Cache-Control'))->toContain('no-store')
        ->and(sharedCacheCopy($url))->not->toContain('Alice Example');
});

it('serves a visitor signed in through a non-default guard the shared copy privately', function (): void {
    config(['auth.guards.customer' => ['driver' => 'session', 'provider' => 'users']]);
    Route::get('/offers', static function (): Response {
        $customer = auth('customer')->user();
        $body = $customer instanceof User ? '<p>Offers for ' . e($customer->name) . '</p>' : '<p>Offers for everyone</p>';

        return response('<html><body><main>' . $body . '</main></body></html>', 200, ['Content-Type' => 'text/html']);
    })->middleware(['frontend.no_session_cookies_on_cache', 'web', 'frontend.cache']);
    $url = 'https://example.test/offers';

    $this->get($url)->assertOk();
    expect(sharedCacheCopy($url))->toContain('Offers for everyone');

    // Signed in only through the customer guard: $request->user() asks the default guard and sees nobody.
    $user = User::factory()->create(['name' => 'Alice Example']);
    $this->withSession(['login_customer_' . sha1(SessionGuard::class) => $user->getAuthIdentifier()]);
    $signedIn = $this->withCookie('capell_session', session()->getId())->get($url);

    $cacheControl = (string) $signedIn->headers->get('Cache-Control');
    $signedIn->assertOk()->assertSee('Offers for everyone')->assertDontSee('Alice Example');
    expect($signedIn->headers->get('X-Frontend-Cache'))->toBe('HIT')
        ->and($cacheControl)->toContain('private')->toContain('no-store')->not->toContain('public')
        ->and(sharedCacheResponseCookieNames($signedIn))->toContain('capell_session')
        ->and(sharedCacheCopy($url))->not->toContain('Alice Example');
});
