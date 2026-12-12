<?php

declare(strict_types=1);

namespace Capell\HtmlCache\Support\Warm;

use Capell\Core\Contracts\RuntimeRefreshWarmer;
use Capell\Core\Models\SiteDomain;
use Capell\HtmlCache\Jobs\WarmPageUrlBatchJob;
use Illuminate\Database\Eloquent\Builder;
use Override;

/**
 * Runs after Core's homepage warmer and queues every other public page in batches,
 * so the deploy finishes at once and the rest of the site warms on the queue.
 */
final class WarmEveryPublicPage implements RuntimeRefreshWarmer
{
    #[Override]
    public function label(): string
    {
        return 'Capell public pages (queued)';
    }

    #[Override]
    public function warm(): void
    {
        if (config('capell-html-cache.deploy_warm.enabled', true) !== true) {
            return;
        }

        SiteDomain::query()
            ->enabled()
            ->whereHas('site', fn (Builder $query): Builder => $query->enabled())
            ->orderBy('id')
            ->select('id')
            ->each(function (SiteDomain $siteDomain): void {
                WarmPageUrlBatchJob::dispatch($siteDomain->id);
            });
    }
}
