<?php

declare(strict_types=1);

namespace Capell\HtmlCache\Console\Commands;

use Capell\HtmlCache\Actions\ClearAllHtmlCacheAction;
use Capell\HtmlCache\Actions\MarkAllCachedUrlsStaleAction;
use Capell\HtmlCache\Actions\QueueEdgePurgeForClearedCachePathAction;
use Capell\HtmlCache\Actions\RefreshCachedUrlAtomicallyAction;
use Capell\HtmlCache\Actions\RemoveStoredCopiesAction;
use Capell\HtmlCache\Models\StaleCachedUrl;
use Capell\HtmlCache\Support\Cache\PageCache;
use Capell\HtmlCache\Support\StoredPagesSwitch;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Sleep;
use Throwable;

final class ClearHtmlCacheCommand extends Command
{
    private const array SECONDS_BEFORE_NEXT_TRY = [5, 15, 30];

    protected $description = 'Queue a full HTML cache refresh or clear a specific cache path.';

    protected $signature = 'capell:html-cache:clear {slug? : URL slug of page or directory to delete} {--recursive} {--process : Process queued stale URLs immediately in this CLI process}';

    public function handle(PageCache $cache): int
    {
        if (StoredPagesSwitch::extensionIsOff()) {
            return $this->removeStoredCopies();
        }

        $slug = $this->argument('slug');

        if (! is_string($slug) || $slug === '') {
            try {
                // Maintenance kept in the cache ends when the cache is cleared, as an upgrade does at its end.
                // `php artisan up` then finds nothing to end, so the old copies go here.
                $endedWithoutUp = ! app()->isDownForMaintenance() && StaleCachedUrl::waitForMaintenanceToEnd();
                $marked = MarkAllCachedUrlsStaleAction::run('manual_clear');

                // Without a marked page the action above has removed every copy itself.
                if ($endedWithoutUp && $marked > 0) {
                    ClearAllHtmlCacheAction::run();
                }
            } catch (Throwable $throwable) {
                $this->error(sprintf(
                    'Unable to clear the HTML cache. Check filesystem permissions for [%s]. %s',
                    public_path('page-cache'),
                    $throwable->getMessage(),
                ));

                return Command::FAILURE;
            }

            $this->info(sprintf(
                'Marked %d URL(s) stale. Nothing has been regenerated yet; the old HTML is still being served.',
                $marked,
            ));

            // Every page answers with the maintenance page now, so none can be made again.
            if ($this->option('process') === true && app()->isDownForMaintenance()) {
                if ($marked > 0) {
                    $this->line((string) __('capell-html-cache::cache.refresh_after_maintenance'));
                }

                return Command::SUCCESS;
            }

            if ($this->option('process') === true) {
                return $this->regenerate();
            }

            $this->line('Run capell:html-cache:process-stale (or pass --process) to regenerate them.');

            return Command::SUCCESS;
        }

        $recursive = $this->option('recursive') === true;

        try {
            $cleared = $recursive ? $cache->clear($slug) : $cache->forget($slug);
        } catch (Throwable $throwable) {
            $this->error((string) __('capell-html-cache::cache.clear_failed', ['error' => $throwable->getMessage()]));

            return Command::FAILURE;
        }

        try {
            // After the origin copy is gone, so the edge refetches a fresh render.
            $purged = QueueEdgePurgeForClearedCachePathAction::run($slug, $recursive);
        } catch (Throwable $throwable) {
            $this->error(sprintf(
                '%s for "%s", but the edge purge could not be queued, so the CDN may keep serving the old copy until its TTL ends. Run the command again to retry the purge. %s',
                $cleared ? 'HTML cache cleared' : 'No HTML cache found',
                $slug,
                $throwable->getMessage(),
            ));

            return Command::FAILURE;
        }

        $edge = $this->edgePurgeSummary($purged);

        $cleared
            ? $this->info(sprintf('HTML cache cleared for "%s".%s', $slug, $edge))
            : $this->warn(sprintf('No HTML cache found for "%s".%s', $slug, $edge));

        return Command::SUCCESS;
    }

    /**
     * A queue job that clears stored pages at the same moment makes the pages
     * regenerated here out of date before they are stored. Those are the only
     * ones worth waiting for: any other failure would be the same again.
     */
    private function regenerate(): int
    {
        foreach ([...self::SECONDS_BEFORE_NEXT_TRY, null] as $seconds) {
            if ($this->call('capell:html-cache:process-stale') === Command::SUCCESS) {
                return Command::SUCCESS;
            }

            $rejected = $this->rejectedByAClear()->count();

            if ($rejected === 0 || $seconds === null) {
                break;
            }

            $this->line((string) __('capell-html-cache::cache.refresh_waits', ['count' => $rejected, 'seconds' => $seconds]));
            Sleep::for($seconds)->seconds();
            $this->rejectedByAClear()->update(['status' => StaleCachedUrl::STATUS_PENDING, 'attempts' => 0, 'failed_at' => null]);
        }

        if ($this->rejectedByAClear()->exists()) {
            $this->error((string) __('capell-html-cache::cache.refresh_rejected'));
        }

        $reasons = StaleCachedUrl::query()->whereIn('status', [StaleCachedUrl::STATUS_FAILED, StaleCachedUrl::STATUS_EXHAUSTED])->latest('failed_at')->limit(3)->pluck('last_error');

        foreach ($reasons as $reason) {
            $this->line('- ' . (is_string($reason) ? $reason : ''));
        }

        if ($reasons->isNotEmpty() && ! $this->rejectedByAClear()->exists()) {
            $this->line((string) __('capell-html-cache::cache.refresh_failed'));
        }

        return Command::FAILURE;
    }

    /** @return Builder<StaleCachedUrl> */
    private function rejectedByAClear(): Builder
    {
        return StaleCachedUrl::query()
            ->whereIn('status', [StaleCachedUrl::STATUS_FAILED, StaleCachedUrl::STATUS_EXHAUSTED])
            ->where('last_error', 'like', '%' . RefreshCachedUrlAtomicallyAction::REJECTED_BY_A_CLEAR . '%');
    }

    /** The way to finish turning the extension off when its own removal failed. */
    private function removeStoredCopies(): int
    {
        try {
            RemoveStoredCopiesAction::run();
        } catch (Throwable $throwable) {
            $this->error($throwable->getMessage());

            return Command::FAILURE;
        }

        $this->info((string) __('capell-html-cache::cache.off_removed'));

        return Command::SUCCESS;
    }

    /** @param  list<string>  $purged */
    private function edgePurgeSummary(array $purged): string
    {
        $driver = config('capell-html-cache.purge.driver');

        if (! is_string($driver) || ! in_array($driver, ['cloudflare', 'http'], true)) {
            return '';
        }

        return $purged === []
            ? ' No tracked URL to purge at the edge.'
            : sprintf(' Edge purge queued for %d URL(s).', count($purged));
    }
}
