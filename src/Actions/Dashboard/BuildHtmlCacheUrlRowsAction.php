<?php

declare(strict_types=1);

namespace Capell\HtmlCache\Actions\Dashboard;

use Capell\Admin\Support\SiteScope;
use Capell\Core\Actions\ResolvePublicPageableMorphTypesAction;
use Capell\Core\Models\PageUrl;
use Capell\Core\Support\TableName;
use Capell\HtmlCache\Models\CachedModelUrl;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Contracts\Database\Eloquent\Builder as BuilderContract;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Number;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * @method static Collection<int, array{id: string, state: string, url: string, site: string, hits: string, last_hit: string, cached_at: string, last_seen: string}> run(string $mode, int $limit = 5)
 */
final class BuildHtmlCacheUrlRowsAction
{
    use AsFake;
    use AsObject;

    /**
     * @return Collection<int, array{id: string, state: string, url: string, site: string, hits: string, last_hit: string, cached_at: string, last_seen: string}>
     */
    public function handle(string $mode, int $limit = 5): Collection
    {
        if ($mode === 'cached') {
            return $this->cachedRows($limit);
        }

        if ($mode === 'coverage') {
            return $this->uncachedRows(3)
                ->merge($this->cachedRows(3))
                ->values();
        }

        return $this->uncachedRows($limit);
    }

    /**
     * @return Collection<int, array{id: string, state: string, url: string, site: string, hits: string, last_hit: string, cached_at: string, last_seen: string}>
     */
    private function uncachedRows(int $limit): Collection
    {
        return $this->pageUrlQuery()
            ->whereNotExists($this->cachedUrlExists(...))
            ->with('site')
            ->orderByDesc('hit_count')
            ->orderByDesc('last_hit_at')
            ->limit($limit)
            ->get()
            ->map($this->uncachedRow(...))
            ->values();
    }

    /**
     * @return Collection<int, array{id: string, state: string, url: string, site: string, hits: string, last_hit: string, cached_at: string, last_seen: string}>
     */
    private function cachedRows(int $limit): Collection
    {
        return SiteScope::applyForCurrentActor(CachedModelUrl::query(), denyWhenMissingActor: true)
            ->with('site')
            ->select('url_hash', 'url', 'site_id', 'language_id')
            ->selectRaw('MAX(id) as id')
            ->selectRaw('MAX(cached_at) as cached_at')
            ->selectRaw('MAX(last_seen_at) as last_seen_at')
            ->selectRaw('MAX(hit_count) as hit_count')
            ->selectRaw('MAX(bytes_served) as bytes_served')
            ->selectRaw('MAX(last_hit_at) as last_hit_at')
            ->groupBy('url_hash', 'url', 'site_id', 'language_id')
            // An address nobody has asked for comes last. PostgreSQL puts an empty date first unless told otherwise.
            ->orderByRaw('MAX(last_hit_at) IS NULL')
            ->latest('last_hit_at')
            ->orderByRaw('MAX(last_seen_at) IS NULL')
            ->latest('last_seen_at')
            ->limit($limit)
            ->get()
            ->map($this->cachedRow(...))
            ->values();
    }

    /**
     * @return array{id: string, state: string, url: string, site: string, hits: string, last_hit: string, cached_at: string, last_seen: string}
     */
    private function uncachedRow(PageUrl $pageUrl): array
    {
        return [
            'id' => 'uncached-page-url-' . $pageUrl->id,
            'state' => (string) __('capell-html-cache::dashboard.uncached'),
            'url' => $pageUrl->url,
            'site' => $pageUrl->site->name ?? (string) __('capell-html-cache::dashboard.not_available'),
            'hits' => (string) Number::format($pageUrl->hit_count, precision: 0, locale: app()->getLocale()),
            'last_hit' => $pageUrl->last_hit_at?->diffForHumans() ?? (string) __('capell-html-cache::dashboard.never'),
            'cached_at' => (string) __('capell-html-cache::dashboard.not_cached'),
            'last_seen' => $pageUrl->last_hit_at?->diffForHumans() ?? (string) __('capell-html-cache::dashboard.never'),
        ];
    }

    /**
     * @return array{id: string, state: string, url: string, site: string, hits: string, last_hit: string, cached_at: string, last_seen: string}
     */
    private function cachedRow(CachedModelUrl $cachedUrl): array
    {
        return [
            'id' => 'cached-url-' . $cachedUrl->id,
            'state' => (string) __('capell-html-cache::dashboard.cached'),
            'url' => $cachedUrl->url,
            'site' => (string) ($cachedUrl->site->name ?? __('capell-html-cache::dashboard.not_available')),
            'hits' => (string) Number::format($this->integerValue($cachedUrl->getAttribute('hit_count')), precision: 0, locale: app()->getLocale()),
            'last_hit' => $this->dateForHumans($cachedUrl->getAttribute('last_hit_at')),
            'cached_at' => $this->dateForHumans($cachedUrl->getAttribute('cached_at')),
            'last_seen' => $this->dateForHumans($cachedUrl->getAttribute('last_seen_at')),
        ];
    }

    /**
     * @return Builder<PageUrl>
     */
    private function pageUrlQuery(): Builder
    {
        /** @var Builder<PageUrl> $query */
        $query = PageUrl::query()
            ->where('status', true)
            ->whereNull('target_url')
            // An uninstalled extension leaves its addresses behind. No visitor can open them, so nothing is stored for them.
            // Nor can they open a draft or a page whose date has not come.
            ->whereHasMorph('pageable', ResolvePublicPageableMorphTypesAction::run(), fn (BuilderContract $page): BuilderContract => $page->publishedDate());

        return SiteScope::applyForCurrentActor($query, denyWhenMissingActor: true);
    }

    private function cachedUrlExists(\Illuminate\Database\Query\Builder $query): void
    {
        $query->selectRaw('1')
            ->from(TableName::resolve('cached_model_urls'))
            ->whereColumn(TableName::resolve('cached_model_urls') . '.site_id', TableName::resolve('page_urls') . '.site_id')
            ->whereColumn(TableName::resolve('cached_model_urls') . '.language_id', TableName::resolve('page_urls') . '.language_id')
            ->whereColumn(TableName::resolve('cached_model_urls') . '.path', TableName::resolve('page_urls') . '.url');
    }

    private function dateForHumans(mixed $value): string
    {
        if ($value instanceof DateTimeInterface) {
            return CarbonImmutable::instance($value)->diffForHumans();
        }

        if (is_string($value) && $value !== '') {
            return CarbonImmutable::parse($value)->diffForHumans();
        }

        return __('capell-html-cache::dashboard.never');
    }

    private function integerValue(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }
}
