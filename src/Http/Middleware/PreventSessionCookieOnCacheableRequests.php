<?php

declare(strict_types=1);

namespace Capell\HtmlCache\Http\Middleware;

use Capell\HtmlCache\Support\Cache\CacheableResponseCookieStripper;
use Capell\HtmlCache\Support\StoredPagesSwitch;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class PreventSessionCookieOnCacheableRequests
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (
            ! StoredPagesSwitch::extensionIsOff()
            && ($request->isMethod('GET') || $request->isMethod('HEAD'))
            && in_array($response->getStatusCode(), [200, 301, 302, 303, 304, 307, 308, 404], true)
            && $this->isPubliclyCacheableResponse($response)
            && ! $this->isPrivateSignedInResponse($request, $response)
        ) {
            CacheableResponseCookieStripper::strip($response);
        }

        return $response;
    }

    /**
     * A signed-in visitor served the shared copy keeps the cookies that refresh their session.
     * The response is private and no-store, so no shared cache can hold those cookies.
     */
    private function isPrivateSignedInResponse(Request $request, Response $response): bool
    {
        if ($request->attributes->get(HtmlCacheMiddleware::SIGNED_IN_ATTRIBUTE) !== true) {
            return false;
        }

        $cacheControl = (string) $response->headers->get('Cache-Control');

        return str_contains($cacheControl, 'private')
            && str_contains($cacheControl, 'no-store')
            && ! str_contains($cacheControl, 'public')
            && ! str_contains($cacheControl, 's-maxage');
    }

    private function isPubliclyCacheableResponse(Response $response): bool
    {
        $cacheControl = (string) $response->headers->get('Cache-Control');

        return str_contains($cacheControl, 'public')
            || str_contains($cacheControl, 's-maxage')
            || $response->headers->get('X-Frontend-Cache') === 'HIT';
    }
}
