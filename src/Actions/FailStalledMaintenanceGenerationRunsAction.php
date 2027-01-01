<?php

declare(strict_types=1);

namespace Capell\HtmlCache\Actions;

use Capell\HtmlCache\Jobs\GenerateMaintenancePagesJob;
use Capell\HtmlCache\Models\HtmlCacheGenerationRun;
use Illuminate\Support\Facades\Date;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * A run nobody picks up stays pending forever and blocks every new run, so
 * the page would say "Preparing" indefinitely. Fail such runs with a reason
 * the page can explain. A late worker skips them: the job only starts
 * pending runs.
 */
final class FailStalledMaintenanceGenerationRunsAction
{
    use AsFake;
    use AsObject;

    public const int PENDING_LIMIT_SECONDS = 600;

    /** Far longer than any site takes, so only a run without a worker reaches it. */
    public const int STATIC_RUN_LIMIT_SECONDS = 86400;

    public const string ERROR_NOT_PICKED_UP = 'not_picked_up';

    public const string ERROR_WORKER_STOPPED = 'worker_stopped';

    public function handle(): int
    {
        $now = Date::now();

        $notPickedUp = HtmlCacheGenerationRun::query()
            ->whereNotNull('site_ids')
            ->where('status', HtmlCacheGenerationRun::STATUS_PENDING)
            ->where('created_at', '<', $now->copy()->subSeconds(self::PENDING_LIMIT_SECONDS))
            ->update([
                'status' => HtmlCacheGenerationRun::STATUS_FAILED,
                'errors' => json_encode(['job' => self::ERROR_NOT_PICKED_UP]),
                'finished_at' => $now,
            ]);

        // Static-site runs share this table without site ids and have their own, longer limit below.
        // The job is killed at its timeout; a run still "running" well after that has no worker.
        $workerStopped = HtmlCacheGenerationRun::query()
            ->whereNotNull('site_ids')
            ->where('status', HtmlCacheGenerationRun::STATUS_RUNNING)
            ->whereNull('finished_at')
            ->where('updated_at', '<', $now->copy()->subSeconds(GenerateMaintenancePagesJob::TIMEOUT_SECONDS * 2))
            ->update([
                'status' => HtmlCacheGenerationRun::STATUS_FAILED,
                'errors' => json_encode(['job' => self::ERROR_WORKER_STOPPED]),
                'finished_at' => $now,
            ]);

        $staticRunStopped = HtmlCacheGenerationRun::query()
            ->whereNull('site_ids')
            ->where('status', HtmlCacheGenerationRun::STATUS_RUNNING)
            ->where('updated_at', '<', $now->copy()->subSeconds(self::STATIC_RUN_LIMIT_SECONDS))
            ->update([
                'status' => HtmlCacheGenerationRun::STATUS_FAILED,
                'errors' => json_encode(['job' => self::ERROR_WORKER_STOPPED]),
                'finished_at' => $now,
            ]);

        return $notPickedUp + $workerStopped + $staticRunStopped;
    }
}
