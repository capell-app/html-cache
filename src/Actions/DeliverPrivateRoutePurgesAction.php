<?php

declare(strict_types=1);

namespace Capell\HtmlCache\Actions;

use Capell\HtmlCache\Data\EdgeCachePurgeData;
use Capell\HtmlCache\Models\HtmlCachePrivateRoutePurge;
use Illuminate\Support\Facades\Schema;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsJob;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

/**
 * Delivers the edge purges recorded for private application routes. Run on deploy by
 * RetirePrivateApplicationRoutesAction and by the schedule, never by visitor traffic.
 *
 * Each batch goes straight to the provider so only a confirmed purge marks its rows purged;
 * a refusal throws, the worker retries it, and rows still owed are picked up again by
 * the next scheduled run once RETRY_AFTER_MINUTES have passed.
 *
 * A deploy runs it inline (every owed row, now, in this process) so its exit status can say whether
 * the edge was purged; the schedule queues it and keeps retrying whatever stays owed.
 *
 * @method static array{dispatched: int, failed: int} run(bool $inline = false)
 * @method static mixed dispatch(list<int> $ids)
 */
final class DeliverPrivateRoutePurgesAction
{
    use AsFake;
    use AsJob;
    use AsObject;

    /** URLs per provider request; Cloudflare accepts 30 per call. */
    public const int BATCH_SIZE = 30;

    /** How long an attempted batch waits for its job before the schedule sends it again. */
    public const int RETRY_AFTER_MINUTES = 30;

    public int $jobTries = 5;

    /** @var list<int> */
    public array $jobBackoff = [5, 30, 120, 300];

    /**
     * @return array{dispatched: int, failed: int} purge batches dispatched, and batches left owed by a dispatch failure
     */
    public function handle(bool $inline = false): array
    {
        if (! Schema::hasTable((new HtmlCachePrivateRoutePurge)->getTable())) {
            return ['dispatched' => 0, 'failed' => 0];
        }

        $batches = 0;
        $failed = 0;
        HtmlCachePrivateRoutePurge::query()
            ->whereNull('purged_at')
            ->whereNull('cancelled_at')
            ->whereNotNull('origin_cleared_at')
            ->when(! $inline, static fn ($query) => $query->where(static fn ($query) => $query->whereNull('last_attempted_at')->orWhere('last_attempted_at', '<=', now()->subMinutes(self::RETRY_AFTER_MINUTES))))
            ->orderBy('id')
            ->chunkById(self::BATCH_SIZE, static function ($rows) use (&$batches, &$failed, $inline): void {
                $ids = array_values(array_map(static fn (HtmlCachePrivateRoutePurge $row): int => $row->id, $rows->all()));
                HtmlCachePrivateRoutePurge::query()->whereKey($ids)->update(['last_attempted_at' => now()]);
                HtmlCachePrivateRoutePurge::query()->whereKey($ids)->increment('attempts');
                try {
                    $inline ? (new self)->asJob($ids) : self::dispatch($ids);
                    $batches++;
                } catch (Throwable $throwable) {
                    // A queue outage, or a sync queue rethrowing a refusal, leaves the rows owed for the next run.
                    report($throwable);
                    $failed++;
                }
            });

        return ['dispatched' => $batches, 'failed' => $failed];
    }

    /**
     * @param  list<int>  $ids
     */
    public function asJob(array $ids): void
    {
        // Debt whose origin copies are not confirmed gone is left alone: the edge would refill from them.
        $owed = HtmlCachePrivateRoutePurge::query()->whereKey($ids)->whereNull('purged_at')->whereNull('cancelled_at')->whereNotNull('origin_cleared_at')->get();
        if ($owed->isEmpty()) {
            return;
        }

        // The generation each row had when it was selected; a reopened row has moved on.
        $generations = $owed->mapWithKeys(static fn (HtmlCachePrivateRoutePurge $row): array => [$row->id => $row->generation]);

        // A copy may have reached the edge under any address, so the whole site is purged.
        PurgeEdgeCacheAction::run(new EdgeCachePurgeData(purgeAll: true));

        // Kept as a record; the next clear reopens it. A row reopened since it was selected stays owed:
        // this purge may have run before that clear finished, so the edge could have refilled from the origin.
        foreach ($generations as $id => $generation) {
            HtmlCachePrivateRoutePurge::query()
                ->whereKey($id)
                ->where('generation', $generation)
                ->whereNotNull('origin_cleared_at')
                ->whereNull('purged_at')
                ->update(['purged_at' => now()]);
        }
    }
}
