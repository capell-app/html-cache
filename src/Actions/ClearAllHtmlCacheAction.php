<?php

declare(strict_types=1);

namespace Capell\HtmlCache\Actions;

use Capell\Core\Models\SiteDomain;
use Capell\HtmlCache\Data\EdgeCachePurgeData;
use Capell\HtmlCache\Data\HtmlCacheClearResult;
use Capell\HtmlCache\Models\CachedModelUrl;
use Capell\HtmlCache\Support\Cache\HtmlCacheDependencyTracking;
use Capell\HtmlCache\Support\Cache\HtmlCacheStore;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Schema;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsJob;
use Lorisleiva\Actions\Concerns\AsObject;
use RuntimeException;

/**
 * @method static HtmlCacheClearResult run(bool $awaitEdgePurge = false, ?int $onlySiteId = null)
 */
final class ClearAllHtmlCacheAction
{
    use AsFake;
    use AsJob;
    use AsObject;

    private const float SECONDS_WHILE_SOMEBODY_WAITS = 0.25;

    private const float SECONDS_AFTER_THE_ANSWER = 25.0;

    private const int ROWS_PER_QUERY = 5000;

    /** The index notes whole seconds, and two web servers may disagree by a few. */
    private const int CLOCK_TOLERANCE_SECONDS = 5;

    public bool $jobDeleteWhenMissingModels = true;

    public int $jobTries = 3;

    /** @var list<int> */
    public array $jobBackoff = [5, 30];

    /** @param  int|null  $onlySiteId  leaves the pages of every other site, except those that share a host with this one */
    public function handle(bool $awaitEdgePurge = false, ?int $onlySiteId = null): HtmlCacheClearResult
    {
        $isChosen = $onlySiteId === null ? null : $this->hostsOfSite($onlySiteId);
        // Its pages cannot be told from those of the others.
        $onlySiteId = $isChosen instanceof Closure ? $onlySiteId : null;
        $store = resolve(HtmlCacheStore::class);
        $indexInstalled = Schema::hasTable((new CachedModelUrl)->getTable());
        // Read first: a page stored from here on is new, and its index rows must stay.
        $clearedAt = CarbonImmutable::now();
        $newest = $indexInstalled ? CachedModelUrl::query()->max('id') : null;
        $newestRowId = is_numeric($newest) ? (int) $newest : 0;

        // While no new page can be stored, so that none loses the rows that a later change finds it by.
        $forgetRows = fn (): bool => $this->forgetRows($newestRowId, $clearedAt, self::SECONDS_WHILE_SOMEBODY_WAITS, $onlySiteId);
        $result = $isChosen instanceof Closure ? $store->deleteHosts($isChosen, $forgetRows) : $store->deleteAll($forgetRows);

        if (! $result->successful()) {
            throw new RuntimeException(sprintf(
                'Unable to clear every HTML cache artefact: %s',
                implode(', ', $result->failures()),
            ));
        }

        // The pages are gone already. Files and index rows of a very large site are deleted after the answer.
        // Visitors store new pages again by now: a row that may be of one of those stays.
        $surelyOld = $clearedAt->subSeconds(self::CLOCK_TOLERANCE_SECONDS);

        if (! $this->deletedLeftovers($store, $newestRowId, $surelyOld, 0.0, $onlySiteId) && $this->answerGoesFirst()) {
            defer(fn (): bool => $this->deletedLeftovers($store, $newestRowId, $surelyOld, self::SECONDS_AFTER_THE_ANSWER, $onlySiteId), always: true);
        }

        if ($onlySiteId === null) {
            // Every page cached from now on is written with current dependency tracking.
            HtmlCacheDependencyTracking::markCurrent();
        }

        $purge = $onlySiteId === null ? new EdgeCachePurgeData(purgeAll: true) : new EdgeCachePurgeData(tags: ['site-' . $onlySiteId]);

        if ($awaitEdgePurge) {
            PurgeEdgeCacheAction::run($purge);
        } else {
            PurgeEdgeCacheAction::dispatchAfterCommit($purge);
        }

        return $result;
    }

    /**
     * Says of a stored host whether its pages go with this site. One that no domain names any more goes too: it may
     * have been this site's. Null when that cannot be said: the site answers at any host, or it has pages at a domain
     * that is no longer its own.
     *
     * @return (Closure(string): bool)|null
     */
    private function hostsOfSite(int $siteId): ?Closure
    {
        $own = [];
        $ownIds = [];
        $others = [];

        foreach (SiteDomain::query()->withTrashed()->get() as $domain) {
            $host = mb_strtolower((string) $domain->domain);

            if ($domain->site_id !== $siteId) {
                $others[] = $host;
            } elseif ($host === '') {
                return null;
            } else {
                $own[] = $host;
                $ownIds[] = $domain->id;
            }
        }

        if (CachedModelUrl::query()->where('site_id', $siteId)->whereNotNull('site_domain_id')->whereNotIn('site_domain_id', $ownIds)->exists()) {
            return null;
        }

        $kept = array_diff($others, $own);

        return static fn (string $host): bool => ! in_array($host, $kept, true);
    }

    /** Some servers, such as artisan serve, hold the answer back until everything is done. The daily clean-up deletes the rest there. */
    private function answerGoesFirst(): bool
    {
        return app()->runningInConsole() || function_exists('fastcgi_finish_request') || function_exists('litespeed_finish_request');
    }

    /** Returns whether nothing is left. What is left does no harm: no visitor can reach those files, and the next clear goes on with them. */
    private function deletedLeftovers(HtmlCacheStore $store, int $newestRowId, CarbonImmutable $lastSeenBy, float $seconds, ?int $onlySiteId): bool
    {
        $deadline = microtime(true) + $seconds;

        return $this->forgetRows($newestRowId, $lastSeenBy, $seconds, $onlySiteId)
            && $store->deleteOutdated(max(0.0, $deadline - microtime(true)));
    }

    /** Returns whether none of these index rows is left. */
    private function forgetRows(int $newestRowId, CarbonImmutable $lastSeenBy, float $seconds, ?int $onlySiteId): bool
    {
        $deadline = microtime(true) + $seconds;

        while ($newestRowId > 0) {
            $deleted = CachedModelUrl::forgetRows(CachedModelUrl::query()
                ->where('id', '<=', $newestRowId)
                ->when($onlySiteId !== null, static fn (Builder $query): Builder => $query->where('site_id', $onlySiteId))
                ->where(static fn (Builder $query): Builder => $query->whereNull('last_seen_at')->orWhere('last_seen_at', '<=', $lastSeenBy))
                ->limit(self::ROWS_PER_QUERY));

            if ($deleted < self::ROWS_PER_QUERY) {
                break;
            }

            if (microtime(true) >= $deadline) {
                return false;
            }
        }

        return true;
    }
}
