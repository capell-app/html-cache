<?php

declare(strict_types=1);

namespace Capell\HtmlCache\Support\Cache;

use Illuminate\Auth\SessionGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Throwable;
use WeakMap;

/**
 * Whether a request belongs to a signed-in visitor, through any session guard.
 *
 * $request->user() asks only the default guard. A visitor signed in through another guard
 * (a customer or panel guard) carries that guard's remember-me cookie or session key, and
 * any code that reads that guard during the render sees them. Their render must never become
 * the shared copy, so every guard counts. Other guards are checked by cookie and session key
 * names only, so they add no user lookup to a cache hit.
 */
final class SignedInVisitor
{
    /**
     * The session guards built for each request. The cache middleware asks several times per
     * request, and a guard that cannot be built is never kept by the auth manager, so without
     * this it would be built and reported again on every call.
     *
     * @var WeakMap<Request, list<SessionGuard>>|null
     */
    private static ?WeakMap $sessionGuards = null;

    public static function detect(Request $request): bool
    {
        if ($request->user() !== null) {
            return true;
        }

        $session = $request->hasSession() ? $request->session() : null;

        foreach (self::sessionGuardsFor($request) as $guard) {
            // EncryptCookies keeps a cookie it cannot decrypt with a null value. Like
            // SessionGuard::recaller(), only a readable cookie can sign anyone in.
            $recaller = $request->cookies->get($guard->getRecallerName());

            if (is_string($recaller) && $recaller !== '') {
                return true;
            }

            if ($session?->has($guard->getName()) === true) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<SessionGuard>
     */
    private static function sessionGuardsFor(Request $request): array
    {
        self::$sessionGuards ??= new WeakMap;

        return self::$sessionGuards[$request] ??= self::sessionGuards();
    }

    /**
     * @return list<SessionGuard>
     */
    private static function sessionGuards(): array
    {
        $configured = config('auth.guards', []);

        if (! is_array($configured)) {
            return [];
        }

        $guards = [];

        foreach ($configured as $name => $definition) {
            // Only the framework's session driver is built here: building a guard for an
            // unknown driver would throw. Token and header guards are covered by the
            // Authorization header check.
            if (! is_string($name) || ! is_array($definition) || ($definition['driver'] ?? null) !== 'session') {
                continue;
            }

            try {
                $guard = Auth::guard($name);
            } catch (Throwable $throwable) {
                // A guard that cannot be built cannot sign anyone in, so skipping it cannot
                // let a signed-in render through. Failing here would take down every page.
                report($throwable);

                continue;
            }

            if ($guard instanceof SessionGuard) {
                $guards[] = $guard;
            }
        }

        return $guards;
    }
}
