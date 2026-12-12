<?php

declare(strict_types=1);

namespace Capell\HtmlCache\Jobs;

use Capell\Core\Models\SiteDomain;
use Capell\HtmlCache\Support\StaticSite\StaticSiteGenerator;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Warms one batch of a domain's page URLs, then queues the next batch. Only one batch per
 * domain is ever queued, so a large site warms steadily without flooding the workers.
 */
final class WarmPageUrlBatchJob implements ShouldQueue
{
    use Queueable;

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
        $siteDomain = SiteDomain::query()->with('site')->find($this->siteDomainId);

        if (! $siteDomain instanceof SiteDomain || $siteDomain->site === null) {
            return;
        }

        $lastPageUrlId = new StaticSiteGenerator($siteDomain->site)
            ->warmPageUrlBatch($siteDomain, $this->afterPageUrlId, self::batchSize());

        if ($lastPageUrlId !== null) {
            self::dispatch($this->siteDomainId, $lastPageUrlId);
        }
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [10, 60];
    }

    /**
     * The chain stops here: the rest of this domain's pages stay cold until the next deploy warm, and each is
     * rendered on its first visit meanwhile.
     */
    public function failed(?Throwable $exception): void
    {
        Log::warning('html-cache: the deploy warm stopped for a domain after its batch kept failing.', [
            'site_domain_id' => $this->siteDomainId,
            'after_page_url_id' => $this->afterPageUrlId,
            'exception' => $exception === null ? null : $exception::class,
        ]);
    }
}
