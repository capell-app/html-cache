<?php

declare(strict_types=1);

namespace Capell\HtmlCache\Support\Cache;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Throwable;

/**
 * Whether code running in this request signed a user in, by any route.
 *
 * SignedInVisitor reads what the request brought: a session key or a remember-me cookie.
 * Auth::once(), setUser() and guards that read their own token (Passport's laravel_token
 * cookie, viaRequest guards) leave neither, yet the render can still greet that user. Such a
 * render must not become the shared copy, so the cache write asks here as well.
 *
 * Session guards announce every sign-in with Laravel's Authenticated event, which marks the
 * request even if the user is signed out again before the write. Request and token guards
 * send no event, so every configured guard is also asked whether it holds a user now.
 */
final class UserSetDuringRequest
{
    public const string ATTRIBUTE = 'capell.html_cache.user_set_during_request';

    public static function record(): void
    {
        if (! app()->bound('request')) {
            return;
        }

        $request = app('request');

        if ($request instanceof Request) {
            $request->attributes->set(self::ATTRIBUTE, true);
        }
    }

    public static function detect(Request $request): bool
    {
        if ($request->attributes->get(self::ATTRIBUTE) === true) {
            return true;
        }

        $configured = config('auth.guards', []);

        if (! is_array($configured)) {
            return false;
        }

        foreach (array_keys($configured) as $name) {
            if (! is_string($name)) {
                continue;
            }

            try {
                if (Auth::guard($name)->hasUser()) {
                    return true;
                }
            } catch (Throwable) {
                // A guard that cannot be built holds no user. SignedInVisitor reports it.
                continue;
            }
        }

        return false;
    }
}
