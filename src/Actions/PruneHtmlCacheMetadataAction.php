<?php

declare(strict_types=1);

namespace Capell\HtmlCache\Actions;

use Capell\HtmlCache\Models\HtmlCacheGenerationRun;
use Capell\HtmlCache\Models\HtmlCacheModelWithdrawal;
use Capell\HtmlCache\Models\StaleCachedUrl;
use Capell\HtmlCache\Support\Cache\HtmlCacheStore;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/** @method static int run() */
final class PruneHtmlCacheMetadataAction
{
    use AsFake;
    use AsObject;

    /**
     * A withdrawal only matters to renders still being published or indexed;
     * a day covers delayed queues and retries.
     */
    private const int MODEL_WITHDRAWAL_RETENTION_HOURS = 24;

    private const float SECONDS_OF_DELETING_PAGES = 60.0;

    public function handle(): int
    {
        $staleRetentionDays = $this->retentionDays('capell-html-cache.retention.processed_stale_days', 7);
        $generationRetentionDays = $this->retentionDays('capell-html-cache.retention.generation_run_days', 30);

        $staleDeleted = StaleCachedUrl::query()
            ->where('status', StaleCachedUrl::STATUS_PROCESSED)
            ->where('processed_at', '<', CarbonImmutable::now()->subDays($staleRetentionDays))
            ->delete();

        $staleDeleted = (is_int($staleDeleted) ? $staleDeleted : 0) + $this->forgetFailedRefreshesWithoutAnOldCopy();

        $runsDeleted = HtmlCacheGenerationRun::query()
            ->whereIn('status', [HtmlCacheGenerationRun::STATUS_COMPLETED, HtmlCacheGenerationRun::STATUS_FAILED])
            ->where('finished_at', '<', CarbonImmutable::now()->subDays($generationRetentionDays))
            ->delete();

        $withdrawalsDeleted = HtmlCacheModelWithdrawal::query()
            ->where('withdrawn_at', '<', CarbonImmutable::now()->subHours(self::MODEL_WITHDRAWAL_RETENTION_HOURS))
            ->delete();

        // What a clear of a very large site did not get round to.
        resolve(HtmlCacheStore::class)->deleteOutdated(self::SECONDS_OF_DELETING_PAGES);

        return $staleDeleted
            + (is_int($runsDeleted) ? $runsDeleted : 0)
            + (is_int($withdrawalsDeleted) ? $withdrawalsDeleted : 0);
    }

    /**
     * Site health warns about a page that would not refresh because its old copy is still served. Once that copy was
     * cleared, or a newer one took its place, there is nothing left to warn about.
     */
    private function forgetFailedRefreshesWithoutAnOldCopy(): int
    {
        $disk = Storage::disk('page_cache');
        $forgotten = 0;

        foreach (StaleCachedUrl::query()->where('status', StaleCachedUrl::STATUS_EXHAUSTED)->lazyById(100) as $refresh) {
            $paths = array_filter([$refresh->cache_path, $refresh->error_cache_path]);
            $isOld = static fn (string $path): bool => $disk->exists($path)
                && ($refresh->failed_at === null || $disk->lastModified($path) <= $refresh->failed_at->getTimestamp());

            if ($paths !== [] && ! array_any($paths, $isOld)) {
                $forgotten += $refresh->delete() === true ? 1 : 0;
            }
        }

        return $forgotten;
    }

    private function retentionDays(string $key, int $default): int
    {
        $configured = config($key, $default);

        return is_numeric($configured) ? max(1, (int) $configured) : $default;
    }
}
