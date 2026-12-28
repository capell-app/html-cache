<?php

declare(strict_types=1);

namespace Capell\HtmlCache\Support\StaticSite;

use Capell\Core\Support\Cache\AfterSave;
use Capell\Core\Support\Cache\CapellCacheManager;
use Closure;
use Illuminate\Container\Container;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Facade;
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
        self::forgetScopedInstances($container);

        try {
            return $draw();
        } finally {
            self::forgetScopedInstances($container);

            foreach ($callers as $abstract => $instance) {
                $container->instance($abstract, $instance);
            }

            // The process keeps its own copy of each value read from the store. While a save is open those copies
            // stand for what is not committed yet, so they stay.
            if (! $container->make(AfterSave::class)->isWaiting()) {
                $container->make(CapellCacheManager::class)->flushLocalCache();
            }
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
