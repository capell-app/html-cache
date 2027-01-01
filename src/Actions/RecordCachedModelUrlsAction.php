<?php

declare(strict_types=1);

namespace Capell\HtmlCache\Actions;

use Capell\Core\Actions\LoadSiteDomainFromUrlAction;
use Capell\Core\Models\SiteDomain;
use Capell\HtmlCache\Models\CachedModelUrl;
use Capell\HtmlCache\Support\Cache\HtmlCachePathResolver;
use Capell\HtmlCache\Support\Cache\HtmlCachePublicationGuard;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * @method static void run(string $url, array<string, array<int, int|string>> $models, ?CarbonInterface $seenAt = null, ?int $withdrawalsBefore = null)
 *
 * @phpstan-type CachedModelUrlRecord array{
 *     url_hash: string,
 *     cacheable_type: string,
 *     cacheable_id: int,
 *     url: string,
 *     path: string,
 *     site_id: int|null,
 *     site_domain_id: int|string|null,
 *     language_id: int|null,
 *     cached_at: CarbonImmutable,
 *     last_seen_at: CarbonImmutable
 * }
 */
final class RecordCachedModelUrlsAction
{
    use AsFake;
    use AsObject;

    /**
     * Tolerance between the web host that rendered and the host that recorded
     * a withdrawal when both share one cache. Only for a render that did not
     * note which withdrawals it began after.
     */
    private const int WITHDRAWAL_CLOCK_SKEW_SECONDS = 5;

    private const int RECORDS_PER_QUERY = 500;

    /**
     * @param  array<string, array<int, int|string>>  $models
     * @param  int|null  $withdrawalsBefore  see HtmlCachePublicationGuard::withdrawalsBefore()
     */
    public function handle(string $url, array $models, ?CarbonInterface $seenAt = null, ?int $withdrawalsBefore = null): void
    {
        if ($url === '' || $models === []) {
            return;
        }

        $resolved = LoadSiteDomainFromUrlAction::run($url);
        $siteDomain = is_array($resolved) ? $resolved[0] : null;
        $path = is_array($resolved)
            ? $resolved[1]
            : resolve(HtmlCachePathResolver::class)->normalizePathFromUrl($url);
        $urlHash = CachedModelUrl::hashUrl($url);
        $now = $seenAt?->toImmutable() ?? CarbonImmutable::now();

        DB::transaction(function () use ($models, $url, $urlHash, $path, $siteDomain, $now): void {
            // A large page shows more records than one query may name.
            foreach (array_chunk($this->records($models, $url, $urlHash, $path, $siteDomain, $now), self::RECORDS_PER_QUERY) as $records) {
                $upserts = $this->withoutNewerSightings($urlHash, $records, $now);

                if ($upserts === []) {
                    continue;
                }

                CachedModelUrl::query()->upsert(
                    $upserts,
                    ['url_hash', 'cacheable_type', 'cacheable_id'],
                    [
                        'url' => $url,
                        'path' => $path,
                        'site_id' => $siteDomain?->site_id,
                        'site_domain_id' => $siteDomain?->id,
                        'language_id' => $siteDomain?->language_id,
                        'cached_at' => $now,
                        'last_seen_at' => $now,
                    ],
                );
            }

            // Merge, never replace. A render served from cached render data or a
            // cached model does not retrieve everything the page shows, so a
            // dependency missing from this render is not evidence it is gone.
            // Rows leave the index only when the URL itself is cleared.
        }, attempts: 5);

        $this->withdrawIfRenderedWithdrawnModels($url, $models, $now, $withdrawalsBefore);
    }

    /**
     * A page is published before its dependencies are recorded. When one of
     * its models was withdrawn after it rendered, that withdrawal could not
     * find this URL in the index, so withdraw it now that it is recorded.
     *
     * @param  array<string, array<int, int|string>>  $models
     */
    private function withdrawIfRenderedWithdrawnModels(string $url, array $models, CarbonImmutable $renderedAt, ?int $withdrawalsBefore): void
    {
        $modelKeys = [];
        foreach ($models as $modelType => $modelIds) {
            foreach ($modelIds as $modelId) {
                $modelKeys[] = HtmlCachePublicationGuard::modelKey($modelType, $modelId);
            }
        }

        $guard = resolve(HtmlCachePublicationGuard::class);

        if ($withdrawalsBefore === null
            ? $guard->anyWithdrawnSince($modelKeys, $renderedAt->subSeconds(self::WITHDRAWAL_CLOCK_SKEW_SECONDS))
            : $guard->anyWithdrawnAfter($modelKeys, $withdrawalsBefore)
        ) {
            WithdrawCachedUrlsAction::run([$url]);
        }
    }

    /**
     * @param  array<string, array<int, int|string>>  $models
     * @return list<CachedModelUrlRecord>
     */
    private function records(
        array $models,
        string $url,
        string $urlHash,
        string $path,
        ?SiteDomain $siteDomain,
        CarbonImmutable $seenAt,
    ): array {
        $records = [];

        foreach ($models as $cacheableType => $ids) {
            if ($cacheableType === '' || $ids === []) {
                continue;
            }

            foreach (array_unique(array_map(intval(...), $ids)) as $cacheableId) {
                if ($cacheableId <= 0) {
                    continue;
                }

                $records[] = [
                    'url_hash' => $urlHash,
                    'cacheable_type' => $cacheableType,
                    'cacheable_id' => $cacheableId,
                    'url' => $url,
                    'path' => $path,
                    'site_id' => $siteDomain?->site_id,
                    'site_domain_id' => $siteDomain?->id,
                    'language_id' => $siteDomain?->language_id,
                    'cached_at' => $seenAt,
                    'last_seen_at' => $seenAt,
                ];
            }
        }

        return $records;
    }

    /**
     * Leaves out every row that a later render has already noted.
     *
     * @param  list<CachedModelUrlRecord>  $records
     * @return list<CachedModelUrlRecord>
     */
    private function withoutNewerSightings(string $urlHash, array $records, CarbonImmutable $seenAt): array
    {
        $idsByType = [];
        foreach ($records as $record) {
            $idsByType[$record['cacheable_type']][] = $record['cacheable_id'];
        }

        // One condition per type, never one per record: SQLite refuses a query with 1,000 of them.
        $existing = CachedModelUrl::query()
            ->where('url_hash', $urlHash)
            ->where(static function (Builder $query) use ($idsByType): void {
                foreach ($idsByType as $type => $ids) {
                    $query->orWhere(static function (Builder $query) use ($type, $ids): void {
                        $query->where('cacheable_type', $type)->whereIn('cacheable_id', $ids);
                    });
                }
            })
            ->get(['cacheable_type', 'cacheable_id', 'last_seen_at'])
            ->keyBy(static fn (CachedModelUrl $row): string => $row->cacheable_type . ':' . $row->cacheable_id);

        return array_values(array_filter(
            $records,
            static function (array $record) use ($existing, $seenAt): bool {
                $lastSeenAt = $existing->get($record['cacheable_type'] . ':' . $record['cacheable_id'])?->last_seen_at;

                return ! $lastSeenAt instanceof CarbonInterface || ! $lastSeenAt->greaterThan($seenAt);
            },
        ));
    }
}
