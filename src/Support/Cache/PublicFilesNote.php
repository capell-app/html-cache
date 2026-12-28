<?php

declare(strict_types=1);

namespace Capell\HtmlCache\Support\Cache;

use Illuminate\Support\Facades\File;

/**
 * Tells Core which directories the web server reads by itself. After `composer remove` none of this package's code is
 * left to delete them, so Core does it from this note. A Core that does not know the note yet ignores it.
 */
final class PublicFilesNote
{
    /** Below the storage directory; Core reads every JSON file in this folder. */
    public const string PATH = 'framework/capell-public-files/html-cache.json';

    /** Names inside the page cache; see HtmlCacheStore::STORED_COPY_DIRECTORY. */
    private const array DIRECTORIES = ['http.*', 'https.*', '~port-*', 'error', 'maintenance'];

    public static function write(string $root): void
    {
        $path = storage_path(self::PATH);
        $note = json_encode(['package' => 'capell-app/html-cache', 'root' => $root, 'directories' => self::DIRECTORIES], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

        // Written once, and again when a deployment moves the page cache.
        if (is_file($path) && file_get_contents($path) === $note) {
            return;
        }

        File::ensureDirectoryExists(dirname($path));
        File::replace($path, $note);
    }
}
