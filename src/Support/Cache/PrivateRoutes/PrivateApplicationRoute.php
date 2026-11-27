<?php

declare(strict_types=1);

namespace Capell\HtmlCache\Support\Cache\PrivateRoutes;

use Capell\Frontend\Http\Middleware\ResolveApplicationPageContext;
use Illuminate\Container\Container;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Support\Str;
use Throwable;

/**
 * Whether a route is an application page, private for every visitor. This is route
 * configuration, the same for every request, unlike a per-request private marker.
 */
final class PrivateApplicationRoute
{
    public static function is(Route $route): bool
    {
        try {
            $router = resolve(Router::class);
            $action = $route->getAction();

            // An action that cannot be read cannot be shown to be public.
            if (! is_array($action)) {
                return true;
            }

            // A fresh copy is read, so a controller that throws while its middleware is gathered
            // cannot leave the shared route with an empty middleware list for the next lookup.
            $fresh = (new Route($route->methods(), $route->uri(), $action))
                ->setRouter($router)
                ->setContainer(Container::getInstance());

            // The router's own resolution expands groups and aliases to classes, so the
            // application middleware is found however the route was declared.
            foreach ($router->gatherRouteMiddleware($fresh) as $middleware) {
                if (is_string($middleware) && Str::before($middleware, ':') === ResolveApplicationPageContext::class) {
                    return true;
                }
            }
        } catch (Throwable $throwable) {
            // Fail closed: a route whose middleware cannot be read is treated as private.
            report($throwable);

            return true;
        }

        return false;
    }
}
