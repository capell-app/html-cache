<?php

declare(strict_types=1);

namespace Capell\HtmlCache\Actions;

use Capell\HtmlCache\Data\EdgeCachePurgeData;
use Capell\HtmlCache\Models\CachedModelUrl;
use Capell\HtmlCache\Support\Cache\HtmlCacheDependencyTracking;
use Capell\HtmlCache\Support\Cache\HtmlCacheStore;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use RuntimeException;
use Throwable;

/**
 * Removes every copy this package stored, for a site that stops using stored
 * pages: a web server or CDN reads them without asking Capell, and nothing
 * renews them any more. A clear is not enough, because it leaves the stored
 * error and maintenance pages in place for the extension to renew.
 *
 * @method static void run(bool $awaitEdgePurge = true, bool $withMaintenancePages = true)
 */
final class RemoveStoredCopiesAction
{
    use AsFake;
    use AsObject;

    /**
     * @param  bool  $awaitEdgePurge  false sends the CDN purge to the queue, which retries it
     * @param  bool  $withMaintenancePages  false while the extension is on with caching switched off, when it still renews them
     *
     * @throws RuntimeException naming what could not be removed
     */
    public function handle(bool $awaitEdgePurge = true, bool $withMaintenancePages = true): void
    {
        $problems = [];

        try {
            $result = resolve(HtmlCacheStore::class)->deleteStoredCopies($withMaintenancePages);

            if (! $result->successful()) {
                $problems[] = (string) __('capell-html-cache::cache.off_files_left', ['paths' => implode(', ', $result->failures())]);
            }
        } catch (Throwable $throwable) {
            $problems[] = $throwable->getMessage();
        }

        // The CDN is purged after the files: before, its next miss could fetch one of them again.
        try {
            $purge = new EdgeCachePurgeData(purgeAll: true);
            $awaitEdgePurge ? PurgeEdgeCacheAction::run($purge) : PurgeEdgeCacheAction::dispatchAfterCommit($purge);
        } catch (Throwable $throwable) {
            $problems[] = (string) __('capell-html-cache::cache.off_edge_left', ['error' => $throwable->getMessage()]);
        }

        throw_if($problems !== [], RuntimeException::class, (string) __('capell-html-cache::cache.off_incomplete', ['problems' => implode(' ', $problems)]));

        if (Schema::hasTable((new CachedModelUrl)->getTable())) {
            CachedModelUrl::forgetRows(CachedModelUrl::query());
        }

        HtmlCacheDependencyTracking::markCurrent();

        // An earlier failure holds back the clean-up after a request; it has nothing to wait for now.
        Cache::forget(RemoveLeftoverStoredCopiesAction::RETRY_KEY);
    }
}
