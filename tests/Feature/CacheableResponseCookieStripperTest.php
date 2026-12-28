<?php

declare(strict_types=1);

use Capell\Core\Models\SiteDomain;
use Capell\Frontend\Actions\Performance\RecordExtensionRenderContributionAction;
use Capell\HtmlCache\Http\Middleware\HtmlCacheMiddleware;
use Capell\HtmlCache\Http\Middleware\PreventSessionCookieOnCacheableRequests;
use Capell\HtmlCache\Support\Cache\CacheableResponseCookieStripper;
use Capell\HtmlCache\Tests\HtmlCacheTestCase;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Cookie;

uses(HtmlCacheTestCase::class);

beforeEach(function (): void {
    config()->set('capell-html-cache.enabled', true);
    config()->set('capell-html-cache.write_enabled', true);
    config()->set('capell-html-cache.cache_ttl', '3600');

    resolve(RecordExtensionRenderContributionAction::class)->clear();
});

it('lists the session, csrf, and debugbar cookies as a single source of truth', function (): void {
    config()->set('session.cookie', 'capell_session');

    expect(CacheableResponseCookieStripper::cookieNamesToStrip())
        ->toBe(['capell_session', 'XSRF-TOKEN', 'PHPDEBUGBAR_STACK_DATA']);
});

it('removes session, csrf, and debugbar cookies from a response', function (): void {
    config()->set('session.cookie', 'capell_session');

    $response = response('cached html', 200, ['Content-Type' => 'text/html']);
    $response->headers->setCookie(new Cookie('capell_session', 'value'));
    $response->headers->setCookie(new Cookie('XSRF-TOKEN', 'token'));
    $response->headers->setCookie(new Cookie('PHPDEBUGBAR_STACK_DATA', 'debug'));
    $response->headers->setCookie(new Cookie('keep_me', 'kept'));

    CacheableResponseCookieStripper::strip($response);

    $remainingCookieNames = array_map(
        static fn (Cookie $cookie): string => $cookie->getName(),
        $response->headers->getCookies(),
    );

    expect($remainingCookieNames)->toBe(['keep_me']);
});

it('strips the configured cookies through the prevent-session-cookie middleware path', function (string $method): void {
    config()->set('session.cookie', 'capell_session');

    $request = Request::create('https://example.test/about', $method);

    $response = resolve(PreventSessionCookieOnCacheableRequests::class)->handle(
        $request,
        function (): Response {
            $response = response('cached html', 200, ['Content-Type' => 'text/html', 'Cache-Control' => 'public, s-maxage=600']);

            foreach (CacheableResponseCookieStripper::cookieNamesToStrip() as $cookieName) {
                $response->headers->setCookie(new Cookie($cookieName, 'stripped'));
            }

            $response->headers->setCookie(new Cookie('keep_me', 'kept'));

            return $response;
        },
    );

    $remainingCookieNames = array_map(
        static fn (Cookie $cookie): string => $cookie->getName(),
        $response->headers->getCookies(),
    );

    expect($remainingCookieNames)->toBe(['keep_me']);
})->with([
    'GET' => Symfony\Component\HttpFoundation\Request::METHOD_GET,
    'HEAD' => Symfony\Component\HttpFoundation\Request::METHOD_HEAD,
]);

it('strips the configured cookies from the 304 that answers for a stored page', function (string $method): void {
    config()->set('session.cookie', 'capell_session');

    $response = resolve(PreventSessionCookieOnCacheableRequests::class)->handle(
        Request::create('https://example.test/about', $method),
        function (): Response {
            // A 304 names no content type; shared caches still read its headers into the copy they hold.
            $response = response('', 304, ['Cache-Control' => 'public, s-maxage=600', 'X-Frontend-Cache' => 'HIT']);

            foreach (CacheableResponseCookieStripper::cookieNamesToStrip() as $cookieName) {
                $response->headers->setCookie(new Cookie($cookieName, 'stripped'));
            }

            $response->headers->setCookie(new Cookie('keep_me', 'kept'));

            return $response;
        },
    );

    $remainingCookieNames = array_map(
        static fn (Cookie $cookie): string => $cookie->getName(),
        $response->headers->getCookies(),
    );

    expect($remainingCookieNames)->toBe(['keep_me']);
})->with([
    'GET' => Symfony\Component\HttpFoundation\Request::METHOD_GET,
    'HEAD' => Symfony\Component\HttpFoundation\Request::METHOD_HEAD,
]);

it('strips the configured cookies from a redirect only when outside caches may keep it', function (int $status, string $cacheControl, array $kept): void {
    config()->set('session.cookie', 'capell_session');

    $response = resolve(PreventSessionCookieOnCacheableRequests::class)->handle(
        Request::create('https://example.test/old-address'),
        function () use ($status, $cacheControl): Response {
            $response = response('', $status, ['Location' => 'https://example.test/about', 'Cache-Control' => $cacheControl]);
            $response->headers->setCookie(new Cookie('capell_session', 'a-new-session'));
            $response->headers->setCookie(new Cookie('keep_me', 'kept'));

            return $response;
        },
    );

    expect(array_map(static fn (Cookie $cookie): string => $cookie->getName(), $response->headers->getCookies()))->toBe($kept);
})->with([
    'moved for good' => [301, 'public, max-age=3600', ['keep_me']],
    'found' => [302, 'public, s-maxage=600', ['keep_me']],
    'see other' => [303, 'public, max-age=3600', ['keep_me']],
    'temporary' => [307, 'public, max-age=3600', ['keep_me']],
    'permanent' => [308, 'public, max-age=3600', ['keep_me']],
    'private' => [302, 'private, no-cache', ['capell_session', 'keep_me']],
]);

it('strips the configured cookies through the html-cache middleware path', function (): void {
    Storage::fake('page_cache');
    config()->set('session.cookie', 'capell_session');
    SiteDomain::factory()->create([
        'scheme' => 'https',
        'domain' => 'example.test',
        'path' => null,
    ]);

    $request = Request::create('https://example.test/about', Symfony\Component\HttpFoundation\Request::METHOD_GET);
    app()->instance('request', $request);

    $response = resolve(HtmlCacheMiddleware::class)->handle(
        $request,
        function (): Response {
            $response = response('fresh html', 200, ['Content-Type' => 'text/html']);

            foreach (CacheableResponseCookieStripper::cookieNamesToStrip() as $cookieName) {
                $response->headers->setCookie(new Cookie($cookieName, 'stripped'));
            }

            $response->headers->setCookie(new Cookie('keep_me', 'kept'));

            return $response;
        },
    );

    $remainingCookieNames = array_map(
        static fn (Cookie $cookie): string => $cookie->getName(),
        $response->headers->getCookies(),
    );

    expect($remainingCookieNames)->toBe(['keep_me'])
        ->and($response->headers->get('X-Frontend-Cache'))->toBe('MISS');
});
