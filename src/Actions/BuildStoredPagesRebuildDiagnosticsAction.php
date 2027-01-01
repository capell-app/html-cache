<?php

declare(strict_types=1);

namespace Capell\HtmlCache\Actions;

use Capell\Admin\Data\Diagnostics\DiagnosticCheckData;
use Capell\Admin\Support\SiteScope;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\SiteDomain;
use Capell\HtmlCache\Support\Warm\StoredPagesRebuild;
use Illuminate\Database\Eloquent\Builder;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Says for each domain that its pages were not all stored again after a deploy or an upgrade. Nothing is said while
 * that goes well.
 *
 * @method static list<DiagnosticCheckData> run(?int $siteId = null)
 */
final class BuildStoredPagesRebuildDiagnosticsAction
{
    use AsFake;
    use AsObject;

    /** More addresses than this make the notice unreadable. */
    private const int NAMED_PAGES = 10;

    /** @return list<DiagnosticCheckData> */
    public function handle(?int $siteId = null): array
    {
        if (config('capell-html-cache.deploy_warm.enabled', true) !== true) {
            return [];
        }

        /** @var Builder<SiteDomain> $query */
        $query = SiteDomain::query()
            ->enabled()
            ->whereHas('site', fn (Builder $query): Builder => $query->enabled());
        $query = SiteScope::applyForCurrentActor($query, denyWhenMissingActor: true);

        if ($siteId !== null) {
            $query->where('site_id', $siteId);
        }

        $checks = [];

        foreach ($query->orderBy('id')->get() as $siteDomain) {
            if (StoredPagesRebuild::hasStopped($siteDomain->id)) {
                $checks[] = new DiagnosticCheckData(
                    status: 'amber',
                    label: (string) __('capell-html-cache::admin.stored_pages_rebuild'),
                    detail: (string) __('capell-html-cache::admin.stored_pages_rebuild_stopped', ['domain' => $siteDomain->domain . $siteDomain->path]),
                    remediation: (string) __('capell-html-cache::admin.stored_pages_rebuild_remedy'),
                );
            }

            $leftOut = $this->pagesLeftOut($siteDomain);

            if ($leftOut !== []) {
                $checks[] = new DiagnosticCheckData(
                    status: 'amber',
                    label: (string) __('capell-html-cache::admin.stored_pages_rebuild'),
                    detail: (string) __('capell-html-cache::admin.stored_pages_left_out', [
                        'pages' => implode(', ', array_slice($leftOut, 0, self::NAMED_PAGES)) . (count($leftOut) > self::NAMED_PAGES ? ', …' : ''),
                    ]),
                    remediation: (string) __('capell-html-cache::admin.stored_pages_left_out_remedy'),
                );
            }
        }

        return $checks;
    }

    /** @return list<string> the addresses, without those that are gone by now */
    private function pagesLeftOut(SiteDomain $siteDomain): array
    {
        $pageUrlIds = StoredPagesRebuild::leftOut($siteDomain->id);

        if ($pageUrlIds === []) {
            return [];
        }

        return array_values(PageUrl::query()
            ->whereKey($pageUrlIds)
            ->where('site_id', $siteDomain->site_id)
            ->enabled()
            ->orderBy('id')
            ->get()
            ->map(static fn (PageUrl $pageUrl): string => $pageUrl->setRelation('siteDomain', $siteDomain)->full_url)
            ->all());
    }
}
