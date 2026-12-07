<?php

declare(strict_types=1);

namespace Capell\HtmlCache\Filament\Extenders;

use Capell\Admin\Contracts\Extenders\PageTableExtender;
use Capell\HtmlCache\Filament\Components\Tables\Columns\PageCachedIconColumn;
use Capell\HtmlCache\Support\Admin\PageCacheScope;
use Capell\HtmlCache\Support\HtmlCacheAuthorization;
use Filament\Actions\BulkAction;
use Filament\Tables\Columns\Column;
use Filament\Tables\Filters\BaseFilter;
use Filament\Tables\Filters\TernaryFilter;
use Illuminate\Database\Eloquent\Builder;

final class PageCachePageTableExtender implements PageTableExtender
{
    /**
     * @return array<int, Column>
     */
    public function getColumns(): array
    {
        return [
            PageCachedIconColumn::make('cached')
                ->toggleable(isToggledHiddenByDefault: true),
        ];
    }

    /**
     * @return array<int, BulkAction>
     */
    public function getBulkActions(): array
    {
        return [];
    }

    /**
     * @return array<int, BaseFilter>
     */
    public function getFilters(): array
    {
        return [
            TernaryFilter::make('html_cached')
                ->label(__('capell-html-cache::admin.filter_html_cached'))
                ->visible(fn (): bool => HtmlCacheAuthorization::canView(auth()->user()))
                ->queries(
                    true: fn (Builder $query): Builder => PageCacheScope::apply($query, cached: true),
                    false: fn (Builder $query): Builder => PageCacheScope::apply($query, cached: false),
                    blank: fn (Builder $query): Builder => $query,
                ),
        ];
    }

    public function modifyQuery(Builder $query): Builder
    {
        return $query;
    }
}
