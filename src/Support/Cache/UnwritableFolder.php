<?php

declare(strict_types=1);

namespace Capell\HtmlCache\Support\Cache;

use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Remembers for one request that a folder the cache needs cannot be written: wrong owner, full disk or no files left.
 * The visitor then gets the page built for them and nothing is stored. One line in the log says so, however many
 * writes fail.
 */
final class UnwritableFolder
{
    private const string FAILED_WRITE = '/Failed to open stream(?!: Is a directory)|Permission denied|Read-only file system|No space left on device|Disk quota exceeded|Unable to (?:write|create|open)|could not be (?:created|written)/i';

    private bool $isNoted = false;

    public static function isCauseOf(Throwable $throwable): bool
    {
        for ($cause = $throwable; $cause instanceof Throwable; $cause = $cause->getPrevious()) {
            if (preg_match(self::FAILED_WRITE, $cause->getMessage()) === 1) {
                return true;
            }
        }

        return false;
    }

    /** Takes the place of report() while a page is answered. Any other fault is still reported in full. */
    public static function report(Throwable $throwable): void
    {
        if (! self::isCauseOf($throwable)) {
            report($throwable);

            return;
        }

        $folder = resolve(self::class);

        if ($folder->isNoted) {
            return;
        }

        $folder->isNoted = true;
        Log::warning('A folder the page cache needs cannot be written, so pages are built for every visitor: ' . $throwable->getMessage());
    }

    /** For a step the page can do without: a folder that cannot be written is noted, any other fault goes on. */
    public static function noteOrThrow(Throwable $throwable): void
    {
        throw_unless(self::isCauseOf($throwable), $throwable);

        self::report($throwable);
    }

    public static function isNoted(): bool
    {
        return resolve(self::class)->isNoted;
    }
}
