<?php

declare(strict_types=1);

namespace Capell\HtmlCache\Support\Warm;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Remembers for each domain that its stored pages are being made again, until the last one is there. A worker that
 * runs out of memory cannot report anything itself, so a rebuild that no longer moves counts as stopped too.
 */
final class StoredPagesRebuild
{
    /** Longer than three attempts of one batch with their waiting times take. */
    public const int STOPPED_AFTER_MINUTES = 15;

    private const string KEY_PREFIX = 'capell-html-cache:stored-pages-rebuild:';

    private const string GAVE_UP = 'gave-up';

    private const string PAGE_KEY_PREFIX = 'capell-html-cache:stored-pages-rebuild-page:';

    private const string LEFT_OUT_KEY_PREFIX = 'capell-html-cache:stored-pages-rebuild-left-out:';

    private const string LEFT_OUT_IN_A_ROW_KEY_PREFIX = 'capell-html-cache:stored-pages-rebuild-left-out-in-a-row:';

    /** A new rebuild tries every page again, also those that the last one left out. */
    public static function begins(int $siteDomainId): void
    {
        self::forget(self::LEFT_OUT_KEY_PREFIX . $siteDomainId);
        self::forget(self::LEFT_OUT_IN_A_ROW_KEY_PREFIX . $siteDomainId);
        self::moves($siteDomainId);
    }

    public static function moves(int $siteDomainId): void
    {
        self::note($siteDomainId, CarbonImmutable::now()->toIso8601String());
    }

    public static function gaveUp(int $siteDomainId): void
    {
        self::note($siteDomainId, self::GAVE_UP);
    }

    public static function finished(int $siteDomainId): void
    {
        self::forget(self::KEY_PREFIX . $siteDomainId);
    }

    /**
     * Written down before each page, because a process that runs out of memory or time in the middle of one cannot say
     * so. The next attempt of the same job then finds the page here.
     */
    public static function pageBegins(string $jobId, int $pageUrlId, bool $alone): void
    {
        try {
            Cache::put(self::PAGE_KEY_PREFIX . $jobId, ['page' => $pageUrlId, 'alone' => $alone], CarbonImmutable::now()->addDay());
        } catch (Throwable $throwable) {
            report($throwable);
        }
    }

    public static function pagesEnded(string $jobId): void
    {
        self::forget(self::PAGE_KEY_PREFIX . $jobId);
    }

    /** @return array{page: int, alone: bool}|null the page during which an earlier attempt of this job ended, and whether it was drawn alone */
    public static function pageThatEndedTheWorker(string $jobId): ?array
    {
        try {
            $note = Cache::get(self::PAGE_KEY_PREFIX . $jobId);
        } catch (Throwable) {
            return null;
        }

        return is_array($note) && is_int($note['page'] ?? null)
            ? ['page' => $note['page'], 'alone' => ($note['alone'] ?? false) === true]
            : null;
    }

    public static function pageWasDrawn(int $siteDomainId): void
    {
        self::forget(self::LEFT_OUT_IN_A_ROW_KEY_PREFIX . $siteDomainId);
    }

    /** @return int how many pages in a row were left out, this one included */
    public static function leavesOut(int $siteDomainId, int $pageUrlId): int
    {
        try {
            Cache::forever(self::LEFT_OUT_KEY_PREFIX . $siteDomainId, array_values(array_unique([...self::leftOut($siteDomainId), $pageUrlId])));
            $before = Cache::get(self::LEFT_OUT_IN_A_ROW_KEY_PREFIX . $siteDomainId);
            $inARow = (is_numeric($before) ? (int) $before : 0) + 1;
            Cache::forever(self::LEFT_OUT_IN_A_ROW_KEY_PREFIX . $siteDomainId, $inARow);

            return $inARow;
        } catch (Throwable $throwable) {
            report($throwable);

            return 1;
        }
    }

    /** @return list<int> the page URLs that the last rebuild left out */
    public static function leftOut(int $siteDomainId): array
    {
        try {
            $pageUrlIds = Cache::get(self::LEFT_OUT_KEY_PREFIX . $siteDomainId);
        } catch (Throwable) {
            return [];
        }

        return is_array($pageUrlIds) ? array_values(array_filter($pageUrlIds, is_int(...))) : [];
    }

    public static function hasStopped(int $siteDomainId): bool
    {
        try {
            $note = Cache::get(self::KEY_PREFIX . $siteDomainId);

            return is_string($note) && ($note === self::GAVE_UP
                || CarbonImmutable::parse($note)->addMinutes(self::STOPPED_AFTER_MINUTES)->isPast());
        } catch (Throwable) {
            return false;
        }
    }

    private static function forget(string $key): void
    {
        try {
            Cache::forget($key);
        } catch (Throwable $throwable) {
            report($throwable);
        }
    }

    /** The note only informs, so a cache that cannot be written never stops the rebuild itself. */
    private static function note(int $siteDomainId, string $note): void
    {
        try {
            Cache::forever(self::KEY_PREFIX . $siteDomainId, $note);
        } catch (Throwable $throwable) {
            report($throwable);
        }
    }
}
