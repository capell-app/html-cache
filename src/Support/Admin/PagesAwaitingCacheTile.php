<?php

declare(strict_types=1);

namespace Capell\HtmlCache\Support\Admin;

use Capell\Admin\Contracts\Extenders\ListTileExtender;
use Capell\Admin\Filament\ListKit\ListKit;
use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Core\Models\Page;
use Capell\Core\Support\Permissions\SiteAccess;
use Capell\HtmlCache\Filament\Resources\CachedModelUrls\CachedModelUrlResource;
use Filament\Support\Icons\Heroicon;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Contracts\Database\Eloquent\Builder as BuilderContract;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;

/** One tile above a list of pages, there only while published pages wait for their stored copy. */
final readonly class PagesAwaitingCacheTile implements ListTileExtender
{
    public const int CACHE_SECONDS = 300;

    public function tiles(string $resource, ?int $siteId): array
    {
        if (! is_a($resource, PageResource::class, true) || ! CachedModelUrlResource::canAccess() || ! $this->storesPages()) {
            return [];
        }

        $awaiting = $this->awaiting($resource, $siteId);

        if ($awaiting === 0) {
            return [];
        }

        return [
            Stat::make(__('capell-html-cache::admin.stat_awaiting_cache'), number_format($awaiting))
                ->extraAttributes(['title' => __('capell-html-cache::admin.stat_awaiting_cache_hint')])
                ->icon(Heroicon::OutlinedClock)
                ->color('gray')
                ->url(ListKit::listUrl($resource, [
                    'publish_status' => ['value' => 'published'],
                    'html_cached' => ['value' => '0'],
                    ...ListKit::siteFilter($siteId),
                ])),
        ];
    }

    /** The Pages list has the filter already. */
    public function filters(string $resource): array
    {
        return [];
    }

    /** With the cache switched off nothing is waiting. */
    private function storesPages(): bool
    {
        return (bool) config('capell-html-cache.enabled', true) && (bool) config('capell-html-cache.write_enabled', true);
    }

    /**
     * Published pages this person may see that have no stored copy, remembered for a short time.
     *
     * @param  class-string<PageResource>  $resource
     */
    private function awaiting(string $resource, ?int $siteId): int
    {
        $query = SiteAccess::current()->query(Page::class)
            ->published()
            ->when($siteId !== null, static fn (Builder $pages): Builder => $pages->where('site_id', $siteId))
            ->whereHas('blueprint', static function (BuilderContract $query) use ($resource): void {
                $resource::applyTypeAdminResourceConstraint($query);
            });
        $key = $this->cacheKey($resource, $siteId);

        // In a list: Redis hands a plain number back as text.
        /** @var array{int} $stored */
        $stored = Cache::remember($key, self::CACHE_SECONDS, static fn (): array => [PageCacheScope::apply($query, cached: false)->count()]);

        return $stored[0];
    }

    /**
     * Keyed on what scopes the counts (the actor's site scope and the resource's pages), never on the
     * query's SQL, which embeds the current time through published() and would change every second.
     *
     * @param  class-string<PageResource>  $resource
     */
    private function cacheKey(string $resource, ?int $siteId): string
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

        return 'capell-html-cache:pages-awaiting-cache:' . hash('xxh128', $scope . '|' . $resource . '|' . $siteId);
    }
}
