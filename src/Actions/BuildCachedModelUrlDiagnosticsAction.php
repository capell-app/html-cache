<?php

declare(strict_types=1);

namespace Capell\HtmlCache\Actions;

use Capell\Admin\Data\Diagnostics\DiagnosticCheckData;
use Capell\Admin\Support\SiteScope;
use Capell\HtmlCache\Models\CachedModelUrl;
use Illuminate\Database\Eloquent\Builder;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * @method static list<DiagnosticCheckData> run(?int $siteId = null)
 */
final class BuildCachedModelUrlDiagnosticsAction
{
    use AsFake;
    use AsObject;

    /**
     * @return list<DiagnosticCheckData>
     */
    public function handle(?int $siteId = null): array
    {
        $configuredLimit = config('capell-html-cache.site_health_cached_url_limit');
        $limit = is_numeric($configuredLimit) ? max(1, (int) $configuredLimit) : 20;
        $query = $this->scopedCachedUrlsQuery($siteId);
        $total = (clone $query)->count();

        // How many pages are tracked is a count, not a fault: neither none nor many asks
        // anything of the owner. Site health lists 'note' in its closed part.
        if ($total === 0) {
            return [
                new DiagnosticCheckData(
                    status: 'note',
                    label: (string) __('capell-html-cache::admin.tracked_cached_urls'),
                    detail: (string) __('capell-html-cache::admin.no_cached_model_urls_tracked'),
                ),
            ];
        }

        return [
            new DiagnosticCheckData(
                status: 'green',
                label: (string) __('capell-html-cache::admin.tracked_cached_urls'),
                detail: (string) __('capell-html-cache::admin.cached_model_urls_summary', [
                    'shown' => min($total, $limit),
                    'total' => $total,
                ]),
            ),
        ];
    }

    /**
     * @return Builder<CachedModelUrl>
     */
    private function scopedCachedUrlsQuery(?int $siteId): Builder
    {
        /** @var Builder<CachedModelUrl> $query */
        $query = CachedModelUrl::query();

        $query = SiteScope::applyForCurrentActor($query, denyWhenMissingActor: true);

        if ($siteId !== null) {
            $query->where('site_id', $siteId);
        }

        return $query;
    }
}
