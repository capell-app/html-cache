<?php

declare(strict_types=1);

namespace Capell\HtmlCache\Support\StaticSite;

use Capell\Core\Support\Cache\AfterSave;
use Capell\Core\Support\Cache\CapellCacheManager;
use Closure;
use Illuminate\Container\Container;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Foundation\Application as FoundationApplication;
use Illuminate\Support\Facades\Facade;
use Illuminate\Translation\Translator;
use Livewire\Livewire;
use ReflectionProperty;

/**
 * Gives one page drawn inside a longer process what a request of its own would have: request-scoped services of its
 * own, which end with it. Without this a process that draws many pages keeps the layout, records and render data of
 * every one of them.
 *
 * The caller's own scoped services are put back afterwards. A warm-up can run inside another command, such as an
 * upgrade on a synchronous queue, and that command still needs what it holds.
 */
final class PageDrawScope
{
    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $draw
     * @return TResult
     */
    public static function during(Closure $draw): mixed
    {
        $container = Container::getInstance();
        $callers = self::scopedInstances($container);
        $callbacks = self::terminatingCallbacks($container);
        self::forgetScopedInstances($container);

        try {
            $drawn = $draw();

            // What the page asked to have done at its end is done. Left in place it would be done again after every
            // later page. After a page that broke off it may not be done yet, so then it stays.
            self::terminatingCallbacks($container, $callbacks);

            return $drawn;
        } finally {
            self::forgetScopedInstances($container);

            foreach ($callers as $abstract => $instance) {
                $container->instance($abstract, $instance);
            }

            self::forgetTextsWithoutTranslation($container);

            // The process keeps its own copy of each value read from the store. While a save is open those copies
            // stand for what is not committed yet, so they stay.
            if (! $container->make(AfterSave::class)->isWaiting()) {
                $container->make(CapellCacheManager::class)->flushLocalCache();
            }

            // A drawn page is made of objects that point at each other. PHP frees those only once ten thousand of them
            // wait, which is far more than a small memory limit holds, so they go now.
            gc_collect_cycles();
        }
    }

    private static function forgetScopedInstances(Container $container): void
    {
        $container->forgetScopedInstances();
        // A facade keeps the object it found first, so it would go on answering with the scope that has ended.
        Facade::clearResolvedInstances();

        // Livewire notes that it has written its script, so only the first page of the process would get it. In a
        // request of the admin this would also end the component that is at work there.
        if ($container->make(Application::class)->runningInConsole()) {
            Livewire::flushState();
        }
    }

    /**
     * A page's title and text pass through the translator, which remembers every text it was asked for, whole. The
     * language files it read stay.
     */
    private static function forgetTextsWithoutTranslation(Container $container): void
    {
        $translator = $container->make('translator');

        if (! $translator instanceof Translator) {
            return;
        }

        $translator->flushParsedKeys();
        $loaded = new ReflectionProperty(Translator::class, 'loaded')->getValue($translator);

        if (! is_array($loaded) || ! is_array($loaded['*'] ?? null)) {
            return;
        }

        $loaded['*'] = array_filter(
            $loaded['*'],
            static fn (mixed $lines, int|string $group): bool => $group === '*' || array_filter((array) $lines) !== [],
            ARRAY_FILTER_USE_BOTH,
        );
        $translator->setLoaded($loaded);
    }

    /**
     * The application can add to these callbacks but not list or forget them.
     *
     * @param  array<array-key, mixed>|null  $keep  what to leave in place
     * @return array<array-key, mixed>
     */
    private static function terminatingCallbacks(Container $container, ?array $keep = null): array
    {
        if (! $container instanceof FoundationApplication) {
            return [];
        }

        $property = new ReflectionProperty(FoundationApplication::class, 'terminatingCallbacks');

        if ($keep !== null) {
            $property->setValue($container, $keep);
        }

        $callbacks = $property->getValue($container);

        return is_array($callbacks) ? $callbacks : [];
    }

    /** @return array<string, mixed> */
    private static function scopedInstances(Container $container): array
    {
        // The container can forget its scoped instances but not list them.
        $scoped = new ReflectionProperty(Container::class, 'scopedInstances')->getValue($container);
        $instances = new ReflectionProperty(Container::class, 'instances')->getValue($container);

        return array_intersect_key(
            is_array($instances) ? $instances : [],
            array_flip(array_filter(is_array($scoped) ? $scoped : [], is_string(...))),
        );
    }
}
