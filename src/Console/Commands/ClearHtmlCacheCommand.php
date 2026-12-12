<?php

declare(strict_types=1);

namespace Capell\HtmlCache\Console\Commands;

use Capell\HtmlCache\Actions\MarkAllCachedUrlsStaleAction;
use Capell\HtmlCache\Actions\QueueEdgePurgeForClearedCachePathAction;
use Capell\HtmlCache\Support\Cache\PageCache;
use Illuminate\Console\Command;
use Throwable;

final class ClearHtmlCacheCommand extends Command
{
    protected $description = 'Queue a full HTML cache refresh or clear a specific cache path.';

    protected $signature = 'capell:html-cache:clear {slug? : URL slug of page or directory to delete} {--recursive} {--process : Process queued stale URLs immediately in this CLI process}';

    public function handle(PageCache $cache): int
    {
        $slug = $this->argument('slug');

        if (! is_string($slug) || $slug === '') {
            try {
                $marked = MarkAllCachedUrlsStaleAction::run('manual_clear');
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

            if ($this->option('process') === true) {
                return $this->call('capell:html-cache:process-stale');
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
