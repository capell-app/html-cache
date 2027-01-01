<?php

declare(strict_types=1);

namespace Capell\HtmlCache\Http\Middleware;

use Capell\HtmlCache\Support\Cache\HtmlCachePublicationGuard;
use Capell\HtmlCache\Support\ModelServing\ModelEventRegistrar;
use Capell\HtmlCache\Support\ModelServing\RetrievedModelStore;
use Capell\HtmlCache\Support\StoredPagesSwitch;
use Closure;
use Illuminate\Http\Request;

final class EnsureModelEventsRegistered
{
    public function __construct(
        private readonly ModelEventRegistrar $modelEventRegistrar,
    ) {}

    public function handle(Request $request, Closure $next): mixed
    {
        if (StoredPagesSwitch::extensionIsOff()) {
            return $next($request);
        }

        $this->modelEventRegistrar->registerModels();

        // A page made for one visitor alone is not stored, and noted nothing. Asked now, a change from before this visit
        // is not mistaken for one during it, which would take away the stored page of everybody else.
        $guard = resolve(HtmlCachePublicationGuard::class);
        $withdrawalsBefore = $guard->withdrawalsBefore($request) ?? $guard->withdrawalSequence();

        try {
            return $next($request);
        } finally {
            $store = resolve(RetrievedModelStore::class);
            // The cache write runs after this middleware returns; it refuses a
            // render whose models were withdrawn while it ran.
            $request->attributes->set(HtmlCachePublicationGuard::RENDERED_MODELS_ATTRIBUTE, $store->modelKeys());
            $store->flushToUrl($request->url(), $withdrawalsBefore);
        }
    }
}
