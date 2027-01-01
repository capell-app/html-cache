<?php

declare(strict_types=1);

namespace Capell\HtmlCache\Support\Cache;

use Capell\Core\Support\Cache\AfterSave;
use Capell\Core\Support\Cache\AfterSaveStep;
use Capell\HtmlCache\Actions\ClearAllHtmlCacheAction;
use Capell\HtmlCache\Actions\ClearCachedUrlAction;
use Capell\HtmlCache\Actions\ClearCachedUrlsForModelAction;
use Capell\HtmlCache\Actions\ClearCachedUrlsForSurrogateKeysAction;
use Capell\HtmlCache\Actions\MarkCachedUrlsForModelStaleAction;
use Capell\HtmlCache\Actions\PurgeEdgeCacheAction;
use Capell\HtmlCache\Actions\WithdrawCachedUrlsForModelAction;
use Capell\HtmlCache\Exceptions\StoredPagesClearOverdueException;
use Capell\HtmlCache\Models\CachedModelUrl;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Throwable;
use WeakMap;

/**
 * Takes stored pages away as part of the save that made them outdated, before the person who saved gets an
 * answer. A web server hands a stored file out without asking PHP, so nothing but its absence stops an old page,
 * and a queue may have no worker. Only making pages again may wait for one.
 *
 * Page by page keeps every other stored page. When that takes too long, or fails, all stored pages are set aside
 * together: a few renames, however many pages there are. When it is the clear of one site that takes too long, only
 * the pages of that site are.
 */
final class OutdatedStoredPages
{
    /**
     * How long all page by page clears of a request may take together. Nobody is to wait longer than two seconds,
     * and setting the pages aside has to fit in as well.
     */
    private const float SECONDS_IN_A_REQUEST = 1.0;

    /** A command or a queued job keeps nobody waiting, and must still end before a worker stops it. */
    private const int SECONDS_IN_THE_BACKGROUND = ClearCachedUrlsForSurrogateKeysAction::SECONDS_PER_JOB;

    private const string KEY = 'capell-html-cache.outdated';

    private const string EVERYTHING = 'everything';

    /**
     * Records whose save, outside a transaction, cleared pages while other listeners to it still had caches to
     * forget, with what to clear once more when it is over.
     *
     * @var WeakMap<Model, array<string, Closure(CarbonImmutable): mixed>>
     */
    private WeakMap $clearAgainFor;

    private float $secondsUsed = 0.0;

    public function __construct(private readonly AfterSave $afterSave)
    {
        $this->clearAgainFor = new WeakMap;
    }

    /** @param  Model|null  $beingSaved  the record whose save asks for this, while its listeners are still being told */
    public function clearAll(?Model $beingSaved = null): void
    {
        $clear = static fn (): mixed => ClearAllHtmlCacheAction::run();

        $this->clearAgainAfter($beingSaved, self::EVERYTHING, $clear);
        $this->collect(self::EVERYTHING, $clear);
    }

    /** Call when a save has told all its listeners: a visit during the save may have stored a page made from their old caches. */
    public function saveIsOver(Model $saved): void
    {
        // Of that record only: any other save, such as the note that a page was stored, must leave the new pages alone.
        $clears = $this->clearAgainFor[$saved] ?? [];
        unset($this->clearAgainFor[$saved]);

        foreach (isset($clears[self::EVERYTHING]) ? [self::EVERYTHING => $clears[self::EVERYTHING]] : $clears as $name => $clear) {
            $this->collect($name, $clear);
        }
    }

    /**
     * Every page that shows this record follows its change: it goes now, or in scheduled mode at the next run of the scheduler.
     *
     * @param  Model|null  $beingSaved  see clearAll()
     */
    public function modelChanged(string $morphClass, int $modelKey, ?Model $beingSaved = null): void
    {
        if (config('capell-html-cache.invalidation.mode', 'instant') === 'scheduled') {
            $this->note('model:' . $morphClass . ':' . $modelKey, static fn (): int => MarkCachedUrlsForModelStaleAction::run($morphClass, $modelKey));

            return;
        }

        $this->clearModel($morphClass, $modelKey, $beingSaved);
    }

    /**
     * Every page that shows this record.
     *
     * @param  Model|null  $beingSaved  see clearAll()
     */
    public function clearModel(string $morphClass, int $modelKey, ?Model $beingSaved = null): void
    {
        $this->clearModelAgainAfter($beingSaved, $morphClass, $modelKey);
        $this->collect('model:' . $morphClass . ':' . $modelKey, static function (CarbonImmutable $deadline) use ($morphClass, $modelKey): void {
            $guard = resolve(HtmlCachePublicationGuard::class);

            // A page being made right now from the old record is not in the index yet; this refuses it.
            if ($guard->withdrawalsInstalled()) {
                $guard->fence([], [HtmlCachePublicationGuard::modelKey($morphClass, $modelKey)]);
            }

            ClearCachedUrlsForModelAction::run($morphClass, $modelKey, deadline: $deadline);
        });
    }

    /**
     * Every page that shows this record, which the public may no longer see.
     *
     * @param  bool  $failLoudly  the caller tries again when this fails, so it has to know
     * @param  Model|null  $beingSaved  see clearAll()
     */
    public function withdrawModel(string $morphClass, int $modelKey, bool $failLoudly = false, ?Model $beingSaved = null): void
    {
        $this->clearModelAgainAfter($beingSaved, $morphClass, $modelKey);
        $this->collect('withdraw:' . $morphClass . ':' . $modelKey, static fn (CarbonImmutable $deadline): mixed => WithdrawCachedUrlsForModelAction::run($morphClass, $modelKey, $deadline), $failLoudly);
    }

    /** @param  Model|null  $beingSaved  see clearAll() */
    public function clearUrl(string $url, ?Model $beingSaved = null): void
    {
        $clear = static fn (): mixed => ClearCachedUrlAction::run($url);

        $this->clearAgainAfter($beingSaved, 'url:' . $url, $clear);
        $this->collect('url:' . $url, $clear);
    }

    /**
     * @param  array<int, string>  $surrogateKeys
     * @param  bool  $failLoudly  the caller tries again when this fails, so it has to know
     */
    public function clearSurrogateKeys(array $surrogateKeys, bool $failLoudly = false): void
    {
        // The pages that were named go first: one of them may no longer be public.
        usort($surrogateKeys, static fn (string $left, string $right): int => (int) str_starts_with($left, 'site-') <=> (int) str_starts_with($right, 'site-'));

        foreach (array_unique($surrogateKeys) as $surrogateKey) {
            $this->collect('key:' . $surrogateKey, static fn (CarbonImmutable $deadline): mixed => preg_match('/^site-(\d+)$/', $surrogateKey, $matches) === 1
                ? self::clearSite((int) $matches[1], $deadline)
                : ClearCachedUrlsForSurrogateKeysAction::before($deadline, [$surrogateKey]), $failLoudly);
        }
    }

    /** Work of another kind that must not wait for a worker either, such as noting which pages the scheduler makes again. */
    public function note(string $name, Closure $work): void
    {
        try {
            $this->afterSave->once(self::KEY . '.note.' . $name, $work, AfterSaveStep::Finish);
        } catch (Throwable $throwable) {
            report($throwable);
        }
    }

    /** A site with very many pages must not cost the other sites theirs, so it gets half of the time and then goes as a whole. */
    private static function clearSite(int $siteId, CarbonImmutable $deadline): void
    {
        $now = CarbonImmutable::now();

        try {
            ClearCachedUrlsForSurrogateKeysAction::before($now->addMilliseconds((int) max(0, $now->diffInMilliseconds($deadline) / 2)), ['site-' . $siteId]);
        } catch (StoredPagesClearOverdueException) {
            ClearAllHtmlCacheAction::run(onlySiteId: $siteId);
        }
    }

    /** Only a page stored during the save is left to find then: one that is noted already, or that the fence refuses when it is. */
    private function clearModelAgainAfter(?Model $beingSaved, string $morphClass, int $modelKey): void
    {
        $this->clearAgainAfter($beingSaved, 'model:' . $morphClass . ':' . $modelKey, static function (CarbonImmutable $deadline) use ($morphClass, $modelKey): void {
            $guard = resolve(HtmlCachePublicationGuard::class);

            if ($guard->withdrawalsInstalled()) {
                $guard->fence([], [HtmlCachePublicationGuard::modelKey($morphClass, $modelKey)]);
            }

            if (CachedModelUrl::query()->where('cacheable_type', $morphClass)->where('cacheable_id', $modelKey)->exists()) {
                ClearCachedUrlsForModelAction::run($morphClass, $modelKey, deadline: $deadline);
            }
        });
    }

    /** @param  Closure(CarbonImmutable): mixed  $clear */
    private function clearAgainAfter(?Model $beingSaved, string $name, Closure $clear): void
    {
        // Inside a transaction the clear waits for the commit, and every listener has been told by then.
        if ($beingSaved instanceof Model && ! $this->afterSave->isWaiting()) {
            $this->clearAgainFor[$beingSaved] = [...($this->clearAgainFor[$beingSaved] ?? []), $name => $clear];
        }
    }

    /**
     * Each piece of work is done once for a save, however many records it touched, and after the caches that
     * pages are made from have been forgotten.
     *
     * @param  Closure(CarbonImmutable): mixed  $work
     */
    private function collect(string $name, Closure $work, bool $failLoudly = false): void
    {
        try {
            $this->afterSave->collect(self::KEY, [$name => $work], $this->clear(...), AfterSaveStep::Finish);
        } catch (Throwable $throwable) {
            throw_if($failLoudly, $throwable);

            // The save itself is done, so its own answer must not say that it failed.
            report($throwable);
        }
    }

    /** @param  array<string, mixed>  $work */
    private function clear(array $work): void
    {
        /** @var array<string, Closure(CarbonImmutable): mixed> $work */
        $startedAt = CarbonImmutable::now();
        $seconds = app()->runningInConsole() ? self::SECONDS_IN_THE_BACKGROUND : max(0.0, self::SECONDS_IN_A_REQUEST - $this->secondsUsed);

        // Sites first: what is left of their records' pages after that takes no time.
        uksort($work, static fn (string $left, string $right): int => (int) str_starts_with($right, 'key:site-') <=> (int) str_starts_with($left, 'key:site-'));

        try {
            if (! isset($work[self::EVERYTHING]) && $this->clearedEach($work, $startedAt->addMilliseconds((int) ($seconds * 1000)))) {
                return;
            }
        } finally {
            $this->secondsUsed += max(0.0, $startedAt->diffInMilliseconds(CarbonImmutable::now()) / 1000);
        }

        try {
            ClearAllHtmlCacheAction::run();
        } catch (Throwable $throwable) {
            // The files may belong to the account a worker runs under, so a worker may still succeed.
            ClearAllHtmlCacheAction::dispatch();

            throw $throwable;
        }
    }

    /** @param  array<string, Closure(CarbonImmutable): mixed>  $clears */
    private function clearedEach(array $clears, CarbonImmutable $deadline): bool
    {
        try {
            PurgeEdgeCacheAction::batch(static function () use ($clears, $deadline): void {
                foreach ($clears as $clear) {
                    // Before each one, not after: when the last one ends late, nothing is left to clear.
                    throw_if(CarbonImmutable::now()->greaterThan($deadline), StoredPagesClearOverdueException::class);

                    $clear($deadline);
                }
            });
        } catch (StoredPagesClearOverdueException) {
            return false;
        } catch (Throwable $throwable) {
            report($throwable);

            return false;
        }

        return true;
    }
}
