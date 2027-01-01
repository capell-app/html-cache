<?php

declare(strict_types=1);

namespace Capell\HtmlCache\Support\Warm;

use Illuminate\Queue\Worker;

/**
 * Tells a job that draws pages when its worker is close to PHP's memory limit. PHP keeps a little of every page for as
 * long as the process lives, so on a large site only a new process gives all of it back.
 */
final class WorkerMemoryRoom
{
    /** One sixteenth of the limit stays free for the next page: 8 MB of 128 MB. */
    private const int KEPT_FREE = 16;

    /** A new process has to give back at least this part of the limit: 1 MB of 128 MB. */
    private const int WORTH_A_NEW_PROCESS = 128;

    /** What this process held after its first page, with all code loaded. A new one starts there too. */
    private static ?int $afterFirstPage = null;

    /**
     * Asked after each page. A process that is nearly full from its first page goes on: a new one would be as full, and
     * would have to start again for every page.
     */
    public static function isLow(): bool
    {
        // PHP holds its limit against the memory it has reserved, which after many pages is more than what is in use.
        $held = memory_get_usage(true);
        self::$afterFirstPage ??= $held;
        $limit = ini_parse_quantity(ini_get('memory_limit'));

        return $limit > 0
            && $held > $limit - intdiv($limit, self::KEPT_FREE)
            && $held - self::$afterFirstPage > intdiv($limit, self::WORTH_A_NEW_PROCESS);
    }

    /** The worker stops after the job it is doing, as it does after `queue:restart`, and whatever runs it starts a new one. */
    public static function askForNewWorker(): void
    {
        $worker = app()->resolved('queue.worker') ? resolve('queue.worker') : null;

        if ($worker instanceof Worker) {
            $worker->shouldQuit = true;
        }
    }
}
