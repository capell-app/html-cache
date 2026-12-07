<?php

declare(strict_types=1);

namespace Capell\HtmlCache\Filament\Widgets;

use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Admin\Support\AdminSurfaceLookup;
use Capell\Core\Models\Page;
use Capell\Core\Support\Permissions\SiteAccess;
use Capell\HtmlCache\Filament\Resources\CachedModelUrls\CachedModelUrlResource;
use Capell\HtmlCache\Support\Admin\PageCacheScope;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Contracts\Database\Eloquent\Builder as BuilderContract;
use Illuminate\Support\Facades\Cache;
use Override;

/**
 * Cache coverage for published pages, shown above the Pages list.
 */
final class PageCacheStatsWidget extends StatsOverviewWidget
{
    public const int CACHE_SECONDS = 300;

    /** The listing's resource, so Articles or Events count their own pages. */
    public ?string $resource = null;

    protected static bool $isLazy = true;

    protected ?string $pollingInterval = null;

    #[Override]
    public static function canView(): bool
    {
        return CachedModelUrlResource::canAccess();
    }

    /** @return array<int, Stat> */
    #[Override]
    protected function getStats(): array
    {
        ['cached' => $cached, 'awaiting' => $awaiting] = $this->counts();

        $pagesUrl = $this->pageResource()::getUrl('index');

        return [
            Stat::make(__('capell-html-cache::admin.stat_cached_pages'), number_format($cached))
                ->icon('heroicon-o-bolt')
                ->color('success')
                ->url(CachedModelUrlResource::getUrl('index')),
            Stat::make(__('capell-html-cache::admin.stat_awaiting_cache'), number_format($awaiting))
                ->description(__('capell-html-cache::admin.stat_awaiting_cache_hint'))
                ->icon('heroicon-o-clock')
                ->color($awaiting > 0 ? 'warning' : 'gray')
                ->url($pagesUrl . '?' . http_build_query([
                    'tableFilters' => [
                        'publish_status' => ['value' => 'published'],
                        'html_cached' => ['value' => '0'],
                    ],
                ])),
        ];
    }

    /** @return class-string<PageResource> */
    private function pageResource(): string
    {
        if (is_string($this->resource) && is_a($this->resource, PageResource::class, true)) {
            return $this->resource;
        }

        /** @var class-string<PageResource> */
        return AdminSurfaceLookup::resource(ResourceEnum::Page);
    }

    /**
     * One aggregate query over the actor's published pages, cached briefly per site scope.
     *
     * @return array{cached: int, awaiting: int}
     */
    private function counts(): array
    {
        $resource = $this->pageResource();
        $query = SiteAccess::current()->query(Page::class)
            ->published()
            ->whereHas('blueprint', static function (BuilderContract $query) use ($resource): void {
                $resource::applyTypeAdminResourceConstraint($query);
            });
        $key = $this->cacheKey($resource);

        /** @var array{cached: int, awaiting: int} */
        return Cache::remember($key, self::CACHE_SECONDS, static function () use ($query): array {
            $total = (clone $query)->count();
            $cached = PageCacheScope::apply(clone $query, cached: true)->count();

            return ['cached' => $cached, 'awaiting' => max(0, $total - $cached)];
        });
    }

    /**
     * Keyed on what scopes the counts (the actor's site scope and the resource's pages), never on the
     * query's SQL, which embeds the current time through published() and would change every second.
     *
     * @param  class-string<PageResource>  $resource
     */
    private function cacheKey(string $resource): string
    {
        $access = SiteAccess::current();
        $siteIds = $access->allowedSiteIds();

        if ($siteIds === null) {
            $scope = 'global';
        } elseif (! auth()->check()) {
            $scope = 'guest';
        } else {
            sort($siteIds);
            $scope = 'sites:' . implode(',', $siteIds);
        }

        return 'capell-html-cache:page-cache-stats:' . hash('xxh128', $scope . '|' . $resource);
    }
}
