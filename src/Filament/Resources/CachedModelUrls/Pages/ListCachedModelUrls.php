<?php

declare(strict_types=1);

namespace Capell\HtmlCache\Filament\Resources\CachedModelUrls\Pages;

use Capell\HtmlCache\Filament\Resources\CachedModelUrls\CachedModelUrlResource;
use Filament\Resources\Pages\ListRecords;
use Override;

final class ListCachedModelUrls extends ListRecords
{
    protected static string $resource = CachedModelUrlResource::class;

    #[Override]
    public function getSubheading(): string
    {
        return (string) __('capell-html-cache::admin.cached_pages_description');
    }
}
