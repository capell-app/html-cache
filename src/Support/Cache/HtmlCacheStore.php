<?php

declare(strict_types=1);

namespace Capell\HtmlCache\Support\Cache;

use Capell\Core\Support\PublicRead\PublicArtefactPermit;
use Capell\HtmlCache\Data\HtmlCacheClearResult;
use Carbon\CarbonImmutable;
use Closure;
use FilesystemIterator;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Filesystem\Filesystem as NativeFilesystem;
use Illuminate\Filesystem\FilesystemManager;
use Illuminate\Support\Facades\File;
use League\Flysystem\CorruptedPathDetected;
use League\Flysystem\PathTraversalDetected;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use Throwable;
use UnexpectedValueException;

final class HtmlCacheStore
{
    /**
     * Top-level trees owned by the Frontend static error and maintenance page
     * manifests. Those manifests live outside the page cache and are rebuilt
     * only when their pages change or a release generates them, so a full
     * page-cache clear must leave these files in place: deleting them leaves a
     * manifest that points at missing files, and every 404 then falls back to
     * a full CMS render.
     *
     * @var list<string>
     */
    public const array STATIC_ARTEFACT_DIRECTORIES = ['error', 'maintenance'];

    /** The top-level directories this package and the static page manifests write: one per origin, port and page kind. */
    private const string STORED_COPY_DIRECTORY = '/^(?:https?\..+|~port-\d+|~outdated-[0-9a-f]{32}|error|maintenance)$/D';

    /** Where pages go that nobody may be shown any more, until they are deleted. The name cannot be guessed, as the folder is public. */
    private const string OUTDATED_DIRECTORY = '/^~outdated-[0-9a-f]{32}$/D';

    /** How long a clear goes on deleting what it has set aside, while somebody waits for it. */
    private const float SECONDS_OF_DELETING = 0.25;

    /** What Core's lockdown leaves in the page cache it serves, and how it names the live one it moved aside. */
    private const string LOCKDOWN_MARKER = '.capell-lockdown-cache.json';

    private const string LOCKDOWN_PRESERVED_SUFFIX = '.capell-live-';

    private readonly Filesystem $disk;

    private ?NativeFilesystem $pageFilesystem = null;

    private ?string $pageDirectory = null;

    private ?string $resolvedRoot = null;

    public function __construct(FilesystemManager $storage)
    {
        $this->disk = $storage->disk('page_cache');
    }

    public static function isStaticArtefactDirectory(string $directory): bool
    {
        return in_array(trim(str_replace('\\', '/', $directory), '/'), self::STATIC_ARTEFACT_DIRECTORIES, true);
    }

    public function usingPageFilesystem(NativeFilesystem $files, string $directory): self
    {
        // PageCache supports a caller-selected directory and filesystem. Keep that
        // ownership when routing CLI invalidation through the common deletion path.
        $store = clone $this;
        $store->pageFilesystem = $files;
        $store->pageDirectory = rtrim($directory, '/');

        return $store;
    }

    public function exists(string $file): bool
    {
        try {
            return $this->disk->exists($file);
        } catch (PathTraversalDetected) {
            return false;
        } catch (CorruptedPathDetected) {
            $path = $this->containedNativePath($file);

            return $path !== null && file_exists($path);
        }
    }

    public function lastModified(string $file): ?int
    {
        if (! $this->exists($file)) {
            return null;
        }

        if (! HtmlCacheFilesystem::hasUnstorableCharacters($file)) {
            return $this->disk->lastModified($file);
        }

        // The file can vanish between exists() and here; that is a miss, not an error.
        $modified = @filemtime($this->diskPath($file));

        return $modified === false ? null : $modified;
    }

    public function path(string $file): ?string
    {
        return $this->exists($file) ? $this->diskPath($file) : null;
    }

    public function delete(string $file): bool
    {
        $file = str_replace(['../', '..\\'], '', $file);
        HtmlCacheFilesystem::assertContainedPath($this->diskPath($file), $this->root());

        return resolve(HtmlCachePublicationGuard::class)->invalidate(
            fn (): bool => $this->disk->delete($file),
        );
    }

    /** @param  bool  $prefenced  true when the caller already fenced the whole site; see HtmlCachePublicationGuard::withdrawFenced() */
    public function deletePage(string $file, ?string $domainDirectory = null, bool $prefenced = false): bool
    {
        $publication = resolve(HtmlCachePublicationGuard::class);
        $delete = fn (): bool => $this->deletePageFiles($file, $domainDirectory);

        return $prefenced ? $publication->withdrawFenced($delete) : $publication->invalidate($delete);
    }

    /**
     * @param  list<string>  $files
     * @param  list<string>  $variantBases
     * @param  list<string>  $unattributableLegacyBases
     * @param  list<string>  $recordedFiles
     * @param  list<string>  $preserve  pages just published under this lock scope, kept with their sidecars
     * @param  bool  $rotateWhenUnchanged  false for retirements that only observe origin policy; see HtmlCachePublicationGuard::withdraw()
     * @param  string|null  $fenceUrlKey  when not rotating, the URL whose in-flight renders a no-op withdrawal rejects
     * @param  Closure(Closure(): bool): bool|null  $guard  runs the deletion inside the publication lock so the caller can add its own precondition (a claim lock) in the same order as the publish path; it must call the closure it is given to delete
     * @param  bool  $prefenced  true when the caller already fenced this URL and the models it withdraws; see HtmlCachePublicationGuard::fence()
     */
    public function deletePagesInDomain(array $files, array $variantBases, string $domainDirectory, array $unattributableLegacyBases = [], array $recordedFiles = [], array $preserve = [], bool $rotateWhenUnchanged = true, ?string $fenceUrlKey = null, ?Closure $guard = null, bool $prefenced = false): bool
    {
        $publication = resolve(HtmlCachePublicationGuard::class);
        $delete = function () use ($files, $variantBases, $domainDirectory, $unattributableLegacyBases, $recordedFiles, $preserve): bool {
            // Independently keyed fragments retain exact query ownership.
            foreach (array_unique($variantBases) as $base) {
                if (! $this->isSafePagePath($base, $domainDirectory)) {
                    continue;
                }

                $stem = preg_replace('/\.html$/', '', $base);
                if (! is_string($stem)) {
                    continue;
                }

                $pattern = '/^' . preg_quote($stem, '/') . '(?:~f[a-f0-9]{16})?(?:~v[a-f0-9]{64})?(?:\.404)?\.(?:html|json|xml)(?:' . preg_quote(PageCache::FRAGMENT_METADATA_EXTENSION, '/') . ')?$/';
                foreach ($this->pageFilesInDomain(dirname($base), $domainDirectory) as $file) {
                    if (preg_match($pattern, $file) === 1) {
                        $files[] = $file;
                    }
                }
            }

            $recordedStems = [];
            foreach ($recordedFiles as $file) {
                if ($this->isSafePagePath($file, $domainDirectory)) {
                    $recordedStems[preg_replace('/(?:\.404)?\.(?:html|json|xml)$/', '', $file) ?? $file] = true;
                }
            }

            foreach (array_unique($unattributableLegacyBases) as $base) {
                if (! $this->isSafePagePath($base, $domainDirectory)) {
                    continue;
                }

                $stem = preg_replace('/\.html$/', '', $base);
                if (! is_string($stem)) {
                    continue;
                }

                // Conservative eviction exception: legacy fragments and untracked
                // full query responses share opaque ~<16-hex> names. Evict only
                // unattributable artefacts on this page path in this domain;
                // regeneration is safer than retaining stale bytes. The required
                // hash excludes the canonical no-query entry from this sweep.
                $pattern = '/^(' . preg_quote($stem, '/') . '~[a-f0-9]{16})(?:~v[a-f0-9]{64})?(?:\.404)?\.html(?:' . preg_quote(PageCache::FRAGMENT_METADATA_EXTENSION, '/') . ')?$/';
                foreach ($this->pageFilesInDomain(dirname($base), $domainDirectory) as $file) {
                    if (preg_match($pattern, $file, $matches) === 1 && ! isset($recordedStems[$matches[1]])) {
                        $files[] = $file;
                    }
                }
            }

            $kept = [];
            foreach ($preserve as $file) {
                $kept[$file] = true;
                $kept[$file . PageCache::FRAGMENT_METADATA_EXTENSION] = true;
            }

            $deleted = false;
            foreach (array_unique($files) as $file) {
                if (isset($kept[$file])) {
                    continue;
                }

                $deleted = $this->deletePageFiles($file, $domainDirectory) || $deleted;
            }

            return $deleted;
        };

        $operation = $guard instanceof Closure ? static fn (): bool => $guard($delete) : $delete;

        return match (true) {
            $prefenced => $publication->withdrawFenced($operation),
            $rotateWhenUnchanged => $publication->invalidate($operation),
            default => $publication->withdraw($fenceUrlKey, $operation),
        };
    }

    public function isSafePagePath(string $file, string $domainDirectory): bool
    {
        if (! str_starts_with($file, $domainDirectory . '/') || str_contains($file, '\\')) {
            return false;
        }

        $absolutePath = $this->pageDirectory ?? rtrim($this->root(), '/');
        if (is_link($absolutePath)) {
            return false;
        }

        if ($this->pageDirectory !== null && str_starts_with($absolutePath, rtrim($this->root(), '/') . '/')) {
            try {
                HtmlCacheFilesystem::assertContainedPath($absolutePath, $this->root());
            } catch (RuntimeException) {
                return false;
            }
        }

        $segments = explode('/', $this->pageDirectory === null ? $file : substr($file, strlen($domainDirectory) + 1));
        foreach ($segments as $segment) {
            $decoded = $segment;
            for ($attempt = 0; $attempt < 3; $attempt++) {
                $decoded = rawurldecode($decoded);
            }

            // Encoded separators in historical filenames are literal bytes on disk;
            // Flysystem normalises actual separators but does not URL-decode paths.
            if ($segment === '' || $decoded === '.' || str_contains($decoded, '..')
                || preg_match('/[\x00-\x1F\x7F]/', $decoded) === 1) {
                return false;
            }

            $absolutePath .= '/' . $segment;
            // Flysystem's lexical normalisation does not protect against symlinked ancestors.
            if (is_link($absolutePath)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Static error and maintenance pages are served without Laravel, so a
     * write needs the permit PublishPublicArtefactAction issues under the
     * publication guard.
     */
    public function put(PublicArtefactPermit $permit, string $file, string $contents): void
    {
        $permit->assertActiveFor(resolve(HtmlCachePublicationGuard::class));
        $file = str_replace(['../', '..\\'], '', $file);
        $this->assertStorable($file);
        HtmlCacheFilesystem::assertContainedPath($this->diskPath($file), $this->root());
        $this->disk->put($file, $contents);
    }

    public function replace(PublicArtefactPermit $permit, string $file, string $contents): void
    {
        $permit->assertActiveFor(resolve(HtmlCachePublicationGuard::class));
        $safeFile = str_replace(['../', '..\\'], '', $file);
        $this->assertStorable($safeFile);
        $path = $this->diskPath($safeFile);
        HtmlCacheFilesystem::assertContainedPath($path, $this->root());

        File::ensureDirectoryExists(dirname($path), 0775, true);
        File::replace($path, $contents);
    }

    public function root(): string
    {
        // The configured disk may be an alias. Trust that root once, then inspect
        // every descendant beneath its real location with the usual link guards.
        return $this->resolvedRoot ??= HtmlCacheFilesystem::resolvedPath($this->disk->path(''));
    }

    /** @return list<string> */
    public function portDirectories(string $domainDirectory): array
    {
        $domainDirectory = preg_replace('/^~port-\d+\//', '', $domainDirectory) ?? $domainDirectory;
        if (! HtmlCacheFilesystem::directoryExists($this->root())) {
            return [];
        }

        $directories = [];
        foreach (File::directories($this->root()) as $portDirectory) {
            $prefix = basename($portDirectory);
            if (preg_match('/^~port-([1-9]\d*)$/', $prefix, $matches) !== 1
                || (int) $matches[1] > 65535 || in_array((int) $matches[1], [80, 443], true)) {
                continue;
            }

            $directory = $prefix . '/' . $domainDirectory;
            if ($this->isSafePagePath($directory . '/scope.html', $directory)
                && HtmlCacheFilesystem::directoryExists($this->diskPath($directory))) {
                $directories[] = $directory;
            }
        }

        return $directories;
    }

    /** @return array<int, string> */
    public function directories(?string $path = null): array
    {
        try {
            if (! $this->directoryExists($path)) {
                return [];
            }

            return ($path !== null && $path !== '')
                ? $this->disk->directories($path)
                : $this->disk->directories();
        } catch (Throwable $throwable) {
            throw new RuntimeException(sprintf('HTML cache root missing or unreadable at "%s". Original error: %s', $this->safeRootPath(), $throwable->getMessage()), 0, $throwable);
        }
    }

    /** @return array<int, string> */
    public function allDirectories(string $path): array
    {
        try {
            if (! $this->directoryExists($path)) {
                return [];
            }

            return $this->disk->allDirectories($path);
        } catch (Throwable $throwable) {
            throw new RuntimeException(sprintf('Unable to list all HTML cache directories under "%s". Original error: %s', $path, $throwable->getMessage()), 0, $throwable);
        }
    }

    /** @return array<int, string> */
    public function files(?string $path = null): array
    {
        try {
            if (! $this->directoryExists($path)) {
                return [];
            }

            return ($path !== null && $path !== '')
                ? $this->disk->files($path)
                : $this->disk->files();
        } catch (Throwable $throwable) {
            throw new RuntimeException(sprintf('HTML cache root missing or unreadable at "%s". Original error: %s', $this->safeRootPath(), $throwable->getMessage()), 0, $throwable);
        }
    }

    /** @return array<int, string> */
    public function allFiles(string $path): array
    {
        try {
            if (! $this->directoryExists($path)) {
                return [];
            }

            return $this->disk->allFiles($path);
        } catch (Throwable $throwable) {
            throw new RuntimeException(sprintf('Unable to list all HTML cache files under "%s". Original error: %s', $path, $throwable->getMessage()), 0, $throwable);
        }
    }

    public function deleteDirectory(string $directory): bool
    {
        HtmlCacheFilesystem::assertContainedPath($this->diskPath($directory), $this->root());

        return resolve(HtmlCachePublicationGuard::class)->invalidate(fn (): bool => $this->disk->deleteDirectory($directory));
    }

    /**
     * No page is served any more once this returns, however many there were: each top-level directory is renamed,
     * which is one step. Deleting them comes after. What is left of that is done by deleteOutdated().
     *
     * @param  (Closure(): mixed)|null  $beforeNewPages  runs once all pages are gone and before a new one can be stored
     */
    public function deleteAll(?Closure $beforeNewPages = null): HtmlCacheClearResult
    {
        $result = resolve(HtmlCachePublicationGuard::class)->invalidate(function () use ($beforeNewPages): HtmlCacheClearResult {
            $result = $this->setAllAside();

            if ($beforeNewPages instanceof Closure && $result->successful()) {
                $beforeNewPages();
            }

            return $result;
        });

        $this->deleteOutdated(self::SECONDS_OF_DELETING);

        return $result;
    }

    /**
     * What deleteAll() does, for the pages of some hosts only. Nothing happens when none is stored for them.
     *
     * @param  Closure(string): bool  $isChosen  gets a host in lower case
     * @param  (Closure(): mixed)|null  $beforeNewPages  see deleteAll()
     */
    public function deleteHosts(Closure $isChosen, ?Closure $beforeNewPages = null): HtmlCacheClearResult
    {
        if (! $beforeNewPages instanceof Closure && $this->hostDirectories($isChosen) === []) {
            return new HtmlCacheClearResult;
        }

        $result = resolve(HtmlCachePublicationGuard::class)->invalidate(function () use ($isChosen, $beforeNewPages): HtmlCacheClearResult {
            $result = $this->setDirectoriesAside($this->hostDirectories($isChosen));

            if ($beforeNewPages instanceof Closure && $result->successful()) {
                $beforeNewPages();
            }

            return $result;
        });

        $this->deleteOutdated(self::SECONDS_OF_DELETING);

        return $result;
    }

    /**
     * Deletes pages that were set aside. Returns whether none is left.
     *
     * @param  float|null  $seconds  for this long at most, or until all are gone
     */
    public function deleteOutdated(?float $seconds = null): bool
    {
        $deadline = $seconds === null ? null : CarbonImmutable::now()->addMilliseconds((int) ($seconds * 1000));

        foreach ($this->outdatedDirectories() as $directory) {
            try {
                // Never through a link: only the link itself goes.
                $entries = new RecursiveIteratorIterator(
                    new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS | FilesystemIterator::CURRENT_AS_FILEINFO),
                    RecursiveIteratorIterator::CHILD_FIRST,
                    RecursiveIteratorIterator::CATCH_GET_CHILD,
                );
            } catch (UnexpectedValueException) {
                // Another clear has just deleted it, or this account may not read it. No visitor can reach it either way.
                continue;
            }

            foreach ($entries as $entry) {
                if ($deadline instanceof CarbonImmutable && CarbonImmutable::now()->greaterThanOrEqualTo($deadline)) {
                    return false;
                }

                if ($entry instanceof SplFileInfo) {
                    // Another process may be deleting the same pages.
                    $entry->isDir() && ! $entry->isLink() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
                }
            }

            @rmdir($directory);
        }

        return $this->outdatedDirectories() === [];
    }

    /** Whether anything this package stored is still where a web server can read it. */
    public function hasStoredCopies(bool $withMaintenancePages = true): bool
    {
        return $this->storedCopyDirectories($withMaintenancePages) !== [];
    }

    /**
     * Removes what deleteAll() removes and the stored error and maintenance
     * pages it keeps, together with the live copies a lockdown moved aside and
     * would put back. Only directories this package writes are touched, because
     * a site that never used it may keep something else in the same folder.
     */
    public function deleteStoredCopies(bool $withMaintenancePages = true): HtmlCacheClearResult
    {
        return resolve(HtmlCachePublicationGuard::class)->invalidate(function () use ($withMaintenancePages): HtmlCacheClearResult {
            $deleted = [];
            $failed = [];

            foreach ($this->storedCopyDirectories($withMaintenancePages) as $directory) {
                try {
                    HtmlCacheFilesystem::assertContainedPath($this->diskPath($directory), $this->root());
                    $this->disk->deleteDirectory($directory) ? $deleted[] = $directory : $failed[] = $this->diskPath($directory);
                } catch (Throwable $throwable) {
                    $failed[] = sprintf('%s (%s)', $this->diskPath($directory), $throwable->getMessage());
                }
            }

            foreach ($this->lockdownPreservedDirectories() as $directory) {
                File::deleteDirectory($directory, preserve: is_link($directory));
                $left = is_link($directory) ? ! File::isEmptyDirectory($directory) : is_dir($directory);
                $left ? $failed[] = $directory : $deleted[] = basename($directory);
            }

            return new HtmlCacheClearResult(deletedDirectories: $deleted, failedDirectories: $failed);
        });
    }

    /**
     * Read natively and one level deep: this runs after every request while
     * the extension is off.
     *
     * @return list<string>
     */
    private function storedCopyDirectories(bool $withMaintenancePages): array
    {
        $root = $this->root();
        $entries = is_dir($root) ? scandir($root) : false;

        // During a lockdown the folder holds the lockdown page at every address, not stored copies.
        if ($entries === false || in_array(self::LOCKDOWN_MARKER, $entries, true)) {
            return [];
        }

        return array_values(array_filter(
            $entries,
            static fn (string $entry): bool => preg_match(self::STORED_COPY_DIRECTORY, $entry) === 1
                && ($withMaintenancePages || $entry !== 'maintenance')
                && is_dir($root . '/' . $entry),
        ));
    }

    /** @return list<string> */
    private function lockdownPreservedDirectories(): array
    {
        // Core moves the configured path, which may be a link to the resolved root.
        $root = rtrim($this->disk->path(''), '/');
        $entries = is_dir(dirname($root)) ? scandir(dirname($root)) : false;

        return array_values(array_filter(
            array_map(static fn (string $entry): string => dirname($root) . '/' . $entry, $entries === false ? [] : $entries),
            static fn (string $path): bool => str_starts_with($path, $root . self::LOCKDOWN_PRESERVED_SUFFIX) && is_dir($path),
        ));
    }

    private function deletePageFiles(string $file, ?string $domainDirectory): bool
    {
        if ($domainDirectory !== null && ! $this->isSafePagePath($file, $domainDirectory)) {
            return false;
        }

        $safeFile = str_replace(['../', '..\\'], '', $file);
        $files = [$safeFile];

        if (str_ends_with($safeFile, '.html')) {
            $files[] = $safeFile . PageCache::FRAGMENT_METADATA_EXTENSION;
        }

        $deleted = false;

        foreach ($files as $artifact) {
            if ($domainDirectory !== null && ! $this->isSafePagePath($artifact, $domainDirectory)) {
                continue;
            }

            $nativePath = $domainDirectory === null ? null : $this->pagePath($artifact, $domainDirectory);
            if ($domainDirectory === null) {
                HtmlCacheFilesystem::assertContainedPath($this->diskPath($artifact), $this->root());
            } elseif ($nativePath === null && HtmlCacheFilesystem::hasUnstorableCharacters($artifact)) {
                // A probe cached before such names were refused (for example a 404
                // for /%EF%BB%BF/credentials). Flysystem cannot address it, so a
                // clear removes it natively after isSafePagePath() has checked every
                // segment and ancestor link; leaving it would keep it served.
                $nativePath = $this->diskPath($artifact);
                HtmlCacheFilesystem::assertContainedPath($nativePath, $this->root());
            }

            HtmlCacheFilesystem::directoryExists(dirname($nativePath ?? $this->diskPath($artifact)));

            if ($nativePath !== null) {
                $nativeFiles = $this->pageFilesystem ?? new NativeFilesystem;
                if (! $nativeFiles->exists($nativePath)) {
                    continue;
                }

                $removed = $nativeFiles->delete($nativePath);
            } elseif ($this->disk->exists($artifact)) {
                $removed = $this->disk->delete($artifact);
            } else {
                continue;
            }

            if (! $removed) {
                throw new RuntimeException(sprintf('Unable to delete HTML cache artefact "%s".', $artifact));
            }

            $deleted = true;
        }

        return $deleted;
    }

    /** @return list<string> */
    private function pageFilesInDomain(string $directory, string $domainDirectory): array
    {
        $absoluteDirectory = $this->pagePath($directory, $domainDirectory) ?? $this->diskPath($directory);
        if (! $this->isSafePagePath($directory . '/scope.html', $domainDirectory)
            || ! HtmlCacheFilesystem::directoryExists($absoluteDirectory)) {
            return [];
        }

        // A shallow native listing does not traverse links; Flysystem rejects the
        // whole listing when even an unrelated symlink exists in the directory.
        $files = [];
        foreach (File::files($absoluteDirectory, hidden: true) as $file) {
            $relativePath = $directory . '/' . $file->getFilename();
            if ($this->isSafePagePath($relativePath, $domainDirectory)) {
                $files[] = $relativePath;
            }
        }

        return $files;
    }

    private function pagePath(string $file, string $domainDirectory): ?string
    {
        return $this->pageDirectory === null ? null : $this->pageDirectory . substr($file, strlen($domainDirectory));
    }

    /** @return list<string> */
    private function outdatedDirectories(): array
    {
        $root = $this->root();
        $entries = is_dir($root) ? scandir($root) : false;

        return array_values(array_map(
            static fn (string $entry): string => $root . '/' . $entry,
            array_filter(
                $entries === false ? [] : $entries,
                static fn (string $entry): bool => preg_match(self::OUTDATED_DIRECTORY, $entry) === 1 && is_dir($root . '/' . $entry) && ! is_link($root . '/' . $entry),
            ),
        ));
    }

    /** Renames a directory into the one for outdated pages. False when this disk cannot do that. */
    private function setAside(string $directory, string $outdatedDirectory): bool
    {
        $path = $this->diskPath($directory);

        if (is_link($path)) {
            return false;
        }

        // Where this cannot be done, the caller deletes the pages one by one instead.
        if (! is_dir($outdatedDirectory) && ! @mkdir($outdatedDirectory, 0775) && ! is_dir($outdatedDirectory)) {
            return false;
        }

        return @rename($path, $outdatedDirectory . '/' . str_replace('/', '~', $directory));
    }

    /**
     * The directories that hold the pages of these hosts, at any port.
     *
     * @param  Closure(string): bool  $isChosen
     * @return list<string>
     */
    private function hostDirectories(Closure $isChosen): array
    {
        $directories = [];

        foreach ($this->directories() as $directory) {
            $directories = [...$directories, ...(preg_match('/^~port-\d+$/', $directory) === 1 ? $this->directories($directory) : [$directory])];
        }

        return array_values(array_filter(
            $directories,
            static fn (string $directory): bool => preg_match('/^https?\.(.+)$/', basename($directory), $matches) === 1 && $isChosen(mb_strtolower($matches[1])),
        ));
    }

    private function setAllAside(): HtmlCacheClearResult
    {
        $directories = $this->setDirectoriesAside(array_values(array_filter(
            $this->directories(),
            static fn (string $directory): bool => ! self::isStaticArtefactDirectory($directory) && preg_match(self::OUTDATED_DIRECTORY, $directory) !== 1,
        )));
        $deletedFiles = [];
        $failedFiles = [];

        foreach ($this->files() as $file) {
            try {
                HtmlCacheFilesystem::assertContainedPath($this->diskPath($file), $this->root());
                if ($this->disk->delete($file)) {
                    $deletedFiles[] = $file;
                } else {
                    $failedFiles[] = $file;
                }
            } catch (Throwable $throwable) {
                $failedFiles[] = sprintf('%s (%s)', $file, $throwable->getMessage());
            }
        }

        return new HtmlCacheClearResult(
            deletedDirectories: $directories->deletedDirectories,
            deletedFiles: $deletedFiles,
            failedDirectories: $directories->failedDirectories,
            failedFiles: $failedFiles,
        );
    }

    /** @param  list<string>  $directories */
    private function setDirectoriesAside(array $directories): HtmlCacheClearResult
    {
        $outdatedDirectory = $this->root() . '/~outdated-' . bin2hex(random_bytes(16));
        $deletedDirectories = [];
        $failedDirectories = [];

        foreach ($directories as $directory) {
            try {
                HtmlCacheFilesystem::assertContainedPath($this->diskPath($directory), $this->root());
                if ($this->setAside($directory, $outdatedDirectory) || $this->disk->deleteDirectory($directory)) {
                    $deletedDirectories[] = $directory;
                } else {
                    $failedDirectories[] = $directory;
                }
            } catch (Throwable $throwable) {
                $failedDirectories[] = sprintf('%s (%s)', $directory, $throwable->getMessage());
            }
        }

        return new HtmlCacheClearResult(deletedDirectories: $deletedDirectories, failedDirectories: $failedDirectories);
    }

    private function safeRootPath(): string
    {
        try {
            return $this->root();
        } catch (Throwable) {
            return 'page_cache disk root (unresolved)';
        }
    }

    private function directoryExists(?string $path): bool
    {
        return HtmlCacheFilesystem::directoryExists($this->diskPath($path ?? ''));
    }

    private function diskPath(string $file): string
    {
        if (HtmlCacheFilesystem::hasUnstorableCharacters($file)) {
            return $this->nativePath($file);
        }

        $configuredRoot = rtrim($this->disk->path(''), '/');

        return $this->root() . substr($this->disk->path($file), strlen($configuredRoot));
    }

    /**
     * Flysystem refuses names holding control or format characters, but files
     * with such names can already be on disk. Resolve them lexically, refusing
     * traversal; callers that touch the file assert containment first.
     */
    private function nativePath(string $file): string
    {
        $segments = [];
        foreach (explode('/', str_replace('\\', '/', $file)) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }

            if ($segment === '..' || str_contains($segment, "\0")) {
                throw PathTraversalDetected::forPath($file);
            }

            $segments[] = $segment;
        }

        return rtrim($this->root(), '/') . ($segments === [] ? '' : '/' . implode('/', $segments));
    }

    private function containedNativePath(string $file): ?string
    {
        try {
            $path = $this->nativePath($file);
            HtmlCacheFilesystem::assertContainedPath($path, $this->root());

            return $path;
        } catch (RuntimeException) {
            return null;
        }
    }

    private function assertStorable(string $file): void
    {
        if (HtmlCacheFilesystem::hasUnstorableCharacters($file)) {
            throw new RuntimeException('HTML cache paths cannot contain control or format characters.');
        }
    }
}
