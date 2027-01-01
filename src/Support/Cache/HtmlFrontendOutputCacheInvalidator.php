<?php

declare(strict_types=1);

namespace Capell\HtmlCache\Support\Cache;

use Capell\Core\Support\Cache\AfterSave;
use Capell\Core\Support\TableName;
use Capell\Frontend\Contracts\FrontendOutputCacheInvalidator;
use Capell\HtmlCache\Actions\ClearAllHtmlCacheAction;
use Capell\HtmlCache\Actions\ExpireOverdueStaleCachedUrlsAction;
use Capell\HtmlCache\Actions\MarkAllCachedUrlsStaleAction;
use Capell\HtmlCache\Actions\ScheduleOriginStaleCachedUrlRefreshAction;
use Illuminate\Support\Facades\Schema;
use Override;

/**
 * What a person changes for the whole site, such as a theme colour, is what the
 * next visitor sees: every stored page goes. Changes made in the background
 * (critical CSS promotion, a deployment) do not withdraw any URL, so there the
 * pages are stale-marked and kept, only while a worker heartbeat proves one is
 * polling the refresh connection: visitors get the previous copy while the
 * refresh runs, instead of every page becoming a cold inline render and
 * already-refreshed rows losing their files.
 */
final class HtmlFrontendOutputCacheInvalidator implements FrontendOutputCacheInvalidator
{
    private bool $migrated = false;

    #[Override]
    public function invalidateAll(): void
    {
        // Before html-cache has migrated nothing is tracked or cached, so there is nothing to
        // invalidate. Callers such as other packages' install migrations can run in that state.
        if (! $this->migrated()) {
            return;
        }

        ExpireOverdueStaleCachedUrlsAction::run();

        if (config('capell-html-cache.invalidation.mode', 'instant') === 'scheduled' || ($this->isInTheBackground() && $this->workerCanRefresh())) {
            // Falls back to a full clear when no URL is tracked yet.
            MarkAllCachedUrlsStaleAction::run('frontend_output_changed');

            return;
        }

        // Before the save is committed a visit would store the old look again.
        if (resolve(AfterSave::class)->isWaiting()) {
            resolve(OutdatedStoredPages::class)->clearAll();

            return;
        }

        ClearAllHtmlCacheAction::run();
    }

    /** Nobody has just saved this and looks for it on the site: a queued job or a command, such as critical CSS after a deployment. */
    private function isInTheBackground(): bool
    {
        return app()->runningInConsole();
    }

    /** A table that exists stays; one that does not is checked again next time, as the migration may run later. */
    private function migrated(): bool
    {
        if ($this->migrated) {
            return true;
        }

        return $this->migrated = Schema::hasTable(TableName::resolve('stale_cached_urls'))
            && Schema::hasTable(TableName::resolve('cached_model_urls'));
    }

    private function workerCanRefresh(): bool
    {
        $connection = ScheduleOriginStaleCachedUrlRefreshAction::durableConnection();

        return $connection !== null && resolve(RefreshWorkerHeartbeat::class)->isAlive($connection);
    }
}
