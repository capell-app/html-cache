<?php

declare(strict_types=1);

namespace Capell\HtmlCache\Support\Warm;

use Capell\Core\Contracts\RuntimeRefreshWarmer;
use Capell\Core\Models\SiteDomain;
use Capell\HtmlCache\Jobs\WarmPageUrlBatchJob;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Artisan;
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

        // A worker that already runs holds the code from before the deploy and would store pages drawn with it. Core
        // restarts the workers too, but only after this.
        rescue(static fn (): int => Artisan::call('queue:restart'));

        SiteDomain::query()
            ->enabled()
            ->whereHas('site', fn (Builder $query): Builder => $query->enabled())
            ->orderBy('id')
            ->select('id')
            ->each(function (SiteDomain $siteDomain): void {
                // Noted before it is queued: with no worker at all, nothing else would ever tell.
                StoredPagesRebuild::begins($siteDomain->id);
                dispatch(new WarmPageUrlBatchJob($siteDomain->id));
            });
    }
}
