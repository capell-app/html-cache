<?php

declare(strict_types=1);

namespace Capell\HtmlCache\Support\Admin;

use Capell\Admin\Contracts\Extenders\PageResourceWidgetExtender;
use Capell\HtmlCache\Filament\Widgets\PageCacheStatsWidget;
use Override;

final class PageCachePageResourceWidgetExtender implements PageResourceWidgetExtender
{
    #[Override]
    public function getWidgets(): array
    {
        return [PageCacheStatsWidget::class];
    }
}
