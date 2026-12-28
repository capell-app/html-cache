<?php

declare(strict_types=1);

namespace Capell\HtmlCache\Filament\Resources\CachedModelUrls;

use BackedEnum;
use Capell\Admin\Support\SiteScope;
use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\HtmlCache\Enums\HtmlCachePermission;
use Capell\HtmlCache\Filament\Resources\CachedModelUrls\Pages\ListCachedModelUrls;
use Capell\HtmlCache\Filament\Resources\CachedModelUrls\Tables\CachedModelUrlsTable;
use Capell\HtmlCache\Models\CachedModelUrl;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Override;
use Spatie\Permission\Exceptions\PermissionDoesNotExist;

final class CachedModelUrlResource extends Resource
{
    protected static ?string $slug = 'html-cache/cached-model-urls';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentMagnifyingGlass;

    protected static string|BackedEnum|null $activeNavigationIcon = Heroicon::DocumentMagnifyingGlass;

    protected static ?int $navigationSort = 11;

    protected static ?string $recordTitleAttribute = 'url';

    /** Cache records repeat page addresses and would bury the page itself in the admin-wide search. */
    protected static bool $isGloballySearchable = false;

    #[Override]
    public static function form(Schema $schema): Schema
    {
        return $schema;
    }

    #[Override]
    public static function table(Table $table): Table
    {
        return CachedModelUrlsTable::configure($table);
    }

    #[Override]
    public static function getModel(): string
    {
        return CachedModelUrl::class;
    }

    #[Override]
    public static function getEloquentQuery(): Builder
    {
        return SiteScope::applyForCurrentActor(parent::getEloquentQuery(), denyWhenMissingActor: true);
    }

    #[Override]
    public static function canAccess(): bool
    {
        return self::canViewCacheMap();
    }

    #[Override]
    public static function canViewAny(): bool
    {
        return self::canViewCacheMap();
    }

    #[Override]
    public static function getNavigationLabel(): string
    {
        return (string) __('capell-html-cache::admin.cached_model_urls');
    }

    #[Override]
    public static function getModelLabel(): string
    {
        return (string) __('capell-html-cache::admin.cached_page');
    }

    #[Override]
    public static function getPluralModelLabel(): string
    {
        return (string) __('capell-html-cache::admin.cached_model_urls');
    }

    /**
     * Reached from the Pages list stats, not the sidebar.
     */
    #[Override]
    public static function shouldRegisterNavigation(): bool
    {
        return false;
    }

    #[Override]
    public static function getPages(): array
    {
        return [
            'index' => ListCachedModelUrls::route('/'),
        ];
    }

    private static function canViewCacheMap(): bool
    {
        $actor = auth()->user();

        if (! $actor instanceof Authenticatable) {
            return false;
        }

        if (SiteScope::isGlobalActor($actor)) {
            return true;
        }

        try {
            return resolve(UserAccess::class)->hasPermission($actor, HtmlCachePermission::ViewCachedModelUrls->value);
        } catch (PermissionDoesNotExist) {
            return false;
        }
    }
}
