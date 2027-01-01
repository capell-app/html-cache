<?php

declare(strict_types=1);

namespace Capell\HtmlCache\Support\Admin;

use Capell\Admin\Contracts\Cache\StaticSiteGenerationDispatcher;
use Capell\Core\Models\Site;
use Capell\HtmlCache\Actions\GenerateStaticSitesAction;
use Capell\HtmlCache\Exceptions\StaticSiteGenerationRunningException;
use Filament\Notifications\Notification;
use Filament\Support\Exceptions\Halt;

final class HtmlCacheStaticSiteGenerationDispatcher implements StaticSiteGenerationDispatcher
{
    public function dispatch(Site $site): void
    {
        try {
            GenerateStaticSitesAction::run(collect([$site]));
        } catch (StaticSiteGenerationRunningException) {
            Notification::make()->warning()->title(__('capell-html-cache::admin.refused.already_running'))->send();

            // Ends the button's action here, so that it does not say the site was queued.
            throw new Halt;
        }
    }
}
