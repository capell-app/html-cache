<?php

declare(strict_types=1);

namespace Capell\HtmlCache\Http\Middleware;

use Capell\HtmlCache\Support\ModelServing\ModelEventRegistrar;
use Capell\HtmlCache\Support\StoredPagesSwitch;
use Closure;
use Illuminate\Http\Request;

/**
 * Notes models from before the page is looked up. Under php-fpm every request starts without the hooks, and
 * {@see EnsureModelEventsRegistered} comes after the lookup, so the page and its translation would be missed.
 */
final readonly class StartModelEvents
{
    public function __construct(private ModelEventRegistrar $modelEventRegistrar) {}

    public function handle(Request $request, Closure $next): mixed
    {
        if (! StoredPagesSwitch::extensionIsOff()) {
            $this->modelEventRegistrar->registerModels();
        }

        return $next($request);
    }
}
