<?php

declare(strict_types=1);

namespace Capell\HtmlCache\Filament\Widgets;

use Capell\Admin\Contracts\CapellFilamentWidgetContract;
use Capell\Admin\Filament\Concerns\GatedByRoleAndSettings;
use Capell\HtmlCache\Actions\Dashboard\BuildHtmlCacheStaleQueueRowsAction;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget as BaseWidget;
use Illuminate\Support\Collection;
use Override;

final class HtmlCacheStaleQueueFilamentWidget extends BaseWidget implements CapellFilamentWidgetContract
{
    use GatedByRoleAndSettings;

    /** @var list<string> */
    protected static array $rolesConfigKeys = ['administrator', 'super_admin'];

    protected static string $settingsKey = 'html_cache_stale_queue';

    /** @var int|string|array<string, int|null> */
    protected int|string|array $columnSpan = ['xl' => 1];

    protected static ?int $sort = 53;

    #[Override]
    public function table(Table $table): Table
    {
        return $table
            ->records(fn (): Collection => BuildHtmlCacheStaleQueueRowsAction::run(5))
            ->queryStringIdentifier('html-cache-stale-queue')
            ->paginated(false)
            ->searchable(false)
            ->heading(__('capell-html-cache::dashboard.stale_queue'))
            ->emptyStateIcon(Heroicon::OutlinedCheckCircle)
            ->emptyStateHeading(__('capell-html-cache::dashboard.no_stale_queue'))
            ->emptyStateDescription(__('capell-html-cache::dashboard.no_stale_queue_description'))
            ->columns([
                TextColumn::make('url')
                    ->label(__('capell-html-cache::dashboard.url'))
                    ->limit(60)
                    ->tooltip(fn (mixed $state): ?string => is_string($state) && $state !== '' ? $state : null)
                    ->wrap(),
                TextColumn::make('status')
                    ->label(__('capell-html-cache::dashboard.status')),
                TextColumn::make('attempts')
                    ->label(__('capell-html-cache::dashboard.attempts'))
                    ->numeric(),
                TextColumn::make('reason')
                    ->label(__('capell-html-cache::dashboard.reason'))
                    ->limit(30)
                    ->tooltip(fn (mixed $state): ?string => is_string($state) && $state !== '' ? $state : null),
                TextColumn::make('updated')
                    ->label(__('capell-html-cache::dashboard.updated')),
            ]);
    }
}
