<?php

declare(strict_types=1);

namespace Capell\HtmlCache\Listeners;

use Capell\HtmlCache\Actions\ClearAllHtmlCacheAction;
use Capell\HtmlCache\Models\StaleCachedUrl;
use Throwable;

/**
 * Stored pages could not be made again while the site was down. `php artisan up` takes the
 * old copies away, so no visitor gets one. Their rows stay pending and the scheduler makes
 * the pages again; a visitor who is earlier gets a new page too.
 */
final class RemoveCopiesLeftByMaintenance
{
    public function handle(): void
    {
        try {
            if (StaleCachedUrl::waitForMaintenanceToEnd()) {
                ClearAllHtmlCacheAction::run();
            }
        } catch (Throwable $throwable) {
            // The site is up already. The pages are still marked as old for the scheduler.
            report($throwable);
        }
    }
}
