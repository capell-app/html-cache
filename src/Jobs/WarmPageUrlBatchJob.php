<?php

declare(strict_types=1);

namespace Capell\HtmlCache\Jobs;

use Capell\Core\Models\PageUrl;
use Capell\Core\Models\SiteDomain;
use Capell\HtmlCache\Support\StaticSite\StaticSiteGenerator;
use Capell\HtmlCache\Support\Warm\StoredPagesRebuild;
use Capell\HtmlCache\Support\Warm\WorkerMemoryRoom;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Warms one batch of a domain's page URLs, then queues the next batch. Only one batch per
 * domain is ever queued, so a large site warms steadily without flooding the workers. A batch ends early when its
 * worker comes close to PHP's memory limit; the rest is then for a new worker.
 *
 * When a worker dies in the middle of a page, the next attempt draws that page alone. If it dies again, the page is
 * left out, Site health names it, and the rebuild goes on after it.
 */
final class WarmPageUrlBatchJob implements ShouldQueue
{
    use Queueable;

    /** When this many pages in a row end the worker, it is the worker that has too little memory and not a page. */
    private const int LEFT_OUT_IN_A_ROW = 3;

    /**
     * A retry repeats only GET visits to public pages, so warming a batch twice does no harm. A page that fails to
     * render is already skipped inside the batch, so what fails here is the batch itself (its query, say).
     */
    public int $tries = 3;

    public function __construct(
        public readonly int $siteDomainId,
        public readonly int $afterPageUrlId = 0,
    ) {}

    public static function batchSize(): int
    {
        $size = config('capell-html-cache.deploy_warm.batch_size', 25);

        return is_numeric($size) ? max(1, (int) $size) : 25;
    }

    public function handle(): void
    {
        // Asked again for each batch: a site can be switched off while its pages are made again.
        $siteDomain = SiteDomain::query()
            ->enabled()
            ->whereHas('site', fn (Builder $query): Builder => $query->enabled())
            ->with('site')
            ->find($this->siteDomainId);

        if (! $siteDomain instanceof SiteDomain || $siteDomain->site === null) {
            StoredPagesRebuild::finished($this->siteDomainId);

            return;
        }

        StoredPagesRebuild::moves($this->siteDomainId);

        // Without a worker the next batch runs inside this one, so ending early would give nothing back.
        $hasWorker = $this->job !== null && ! $this->job instanceof SyncJob;

        $jobId = $hasWorker ? $this->jobId() : null;
        $ended = $jobId === null ? null : StoredPagesRebuild::pageThatEndedTheWorker($jobId);

        if ($ended !== null && $ended['alone']) {
            $this->goOnWithout($ended['page']);

            return;
        }

        $pages = 0;

        $lastPageUrlId = new StaticSiteGenerator($siteDomain->site)->warmPageUrlBatch(
            $siteDomain,
            $ended === null ? $this->afterPageUrlId : $ended['page'] - 1,
            $ended === null ? self::batchSize() : 1,
            $hasWorker ? WorkerMemoryRoom::isLow(...) : null,
            $jobId === null ? null : function (PageUrl $pageUrl) use ($jobId, $ended, &$pages): void {
                StoredPagesRebuild::pageBegins($jobId, $pageUrl->id, alone: $ended !== null);

                // The second page begins, so the first one is there.
                if (++$pages === 2) {
                    StoredPagesRebuild::pageWasDrawn($this->siteDomainId);
                }
            },
        );

        if ($jobId !== null) {
            StoredPagesRebuild::pagesEnded($jobId);

            if ($pages === 1) {
                StoredPagesRebuild::pageWasDrawn($this->siteDomainId);
            }
        }

        if ($lastPageUrlId === null) {
            StoredPagesRebuild::finished($this->siteDomainId);

            return;
        }

        dispatch(new self($this->siteDomainId, $lastPageUrlId));

        if ($hasWorker && WorkerMemoryRoom::isLow()) {
            WorkerMemoryRoom::askForNewWorker();
        }
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [10, 60];
    }

    /**
     * A page that ended the worker does not hold up the pages after it. Otherwise the chain stops here: the rest of
     * this domain's pages stay cold until the next deploy warm, and each is rendered on its first visit meanwhile.
     * Site health says so.
     */
    public function failed(?Throwable $exception): void
    {
        $jobId = $this->jobId();
        $ended = $jobId === null ? null : StoredPagesRebuild::pageThatEndedTheWorker($jobId);

        if ($jobId !== null && $ended !== null) {
            if ($ended['alone']) {
                $this->goOnWithout($ended['page']);
            } else {
                dispatch(new self($this->siteDomainId, $ended['page'] - 1));
                StoredPagesRebuild::pagesEnded($jobId);
            }

            return;
        }

        StoredPagesRebuild::gaveUp($this->siteDomainId);

        Log::warning('html-cache: the deploy warm stopped for a domain after its batch kept failing.', [
            'site_domain_id' => $this->siteDomainId,
            'after_page_url_id' => $this->afterPageUrlId,
            'exception' => $exception instanceof Throwable ? $exception::class : null,
        ]);
    }

    private function goOnWithout(int $pageUrlId): void
    {
        $inARow = StoredPagesRebuild::leavesOut($this->siteDomainId, $pageUrlId);

        Log::warning('html-cache: the deploy warm left out a page that ended the queue worker twice.', [
            'site_domain_id' => $this->siteDomainId,
            'page_url_id' => $pageUrlId,
        ]);

        if ($inARow < self::LEFT_OUT_IN_A_ROW) {
            dispatch(new self($this->siteDomainId, $pageUrlId));
        } else {
            StoredPagesRebuild::gaveUp($this->siteDomainId);
        }

        $jobId = $this->jobId();

        if ($jobId !== null) {
            StoredPagesRebuild::pagesEnded($jobId);
        }
    }

    /** The same for every attempt of this job. */
    private function jobId(): ?string
    {
        $jobId = $this->job?->uuid();

        return is_string($jobId) && $jobId !== '' ? $jobId : null;
    }
}
