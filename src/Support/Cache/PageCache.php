<?php

declare(strict_types=1);

namespace Capell\HtmlCache\Support\Cache;

use Capell\Core\Support\PublicRead\PublicArtefactPermit;
use Capell\Frontend\Actions\AssertPublicHtmlContainsNoAuthoringSurfaceAction;
use Capell\Frontend\Contracts\CacheBypassResolver;
use Capell\Frontend\Contracts\HtmlMinifier;
use Capell\Frontend\Data\RenderHookFragmentCacheData;
use Capell\Frontend\Support\Security\PublicHtmlSafetyInspector;
use Capell\HtmlCache\Actions\ForgetCachedUrlAction;
use Capell\HtmlCache\Enums\HtmlCacheEligibilityReason;
use Capell\HtmlCache\Http\Middleware\HtmlCacheMiddleware;
use Capell\HtmlCache\Models\StaleCachedUrl;
use Illuminate\Contracts\Container\Container;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Finder\SplFileInfo;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Throwable;

final class PageCache
{
    public const string ERROR_EXTENSION = '.404.html';

    public const string ERROR_PAGE = '404-error.html';

    public const string FRAGMENT_METADATA_EXTENSION = '.fragments.json';

    /**
     * Set, alongside the publication-guard rejection, only when the guard's generation matched
     * and the write itself was refused (the 404 error page cap or the paginated variant cap
     * refused its slot) or threw (I/O error, fragment metadata failure), for any status.
     * A moved generation or a lost stale claim never sets it. Whether repeating the render
     * can still help depends on the status: see RefreshCachedUrlAtomicallyAction.
     */
    public const string WRITE_DECLINED_ATTRIBUTE = 'capell.html_cache.write_declined';

    private ?Container $container = null;

    private ?string $cachePath = null;

    private ?string $filesystemRoot = null;

    public function __construct(
        private readonly Filesystem $files,
    ) {}

    public function setContainer(Container $container): self
    {
        $this->container = $container;

        return $this;
    }

    public function setCachePath(string $path, ?string $filesystemRoot = null): self
    {
        $this->cachePath = rtrim($path, '\/');
        $this->filesystemRoot = $filesystemRoot;

        return $this;
    }

    public function getCachePath(?string ...$paths): string
    {
        $base = $this->cachePath ?? $this->getDefaultCachePath();

        throw_if($base === null, RuntimeException::class, 'HTML cache path not set.');

        $segments = array_values(array_filter(
            $paths,
            static fn (?string $path): bool => $path !== null && $path !== '',
        ));

        return $this->join([$base, ...$segments]);
    }

    public function cache(SymfonyRequest $request, SymfonyResponse $response): bool
    {
        /** @var Request $laravelRequest */
        $laravelRequest = $request;

        /** @var Response $laravelResponse */
        $laravelResponse = $response;

        if ($laravelRequest->isMethod('HEAD')) {
            return false;
        }

        if (! in_array($laravelResponse->getStatusCode(), [
            SymfonyResponse::HTTP_OK,
            SymfonyResponse::HTTP_NOT_FOUND,
        ], true)) {
            return false;
        }

        if (resolve(ConfiguredHtmlCacheBypassRules::class)->shouldBypass($laravelRequest)) {
            return false;
        }

        $cacheLocation = $this->getDirectoryAndFileNames($laravelRequest, $laravelResponse);

        if ($cacheLocation === null) {
            return false;
        }

        [$path, $filename, $extension] = $cacheLocation;
        $content = (string) $response->getContent();
        $fragmentCache = $extension === 'html'
            ? $laravelRequest->attributes->get(HtmlCacheMiddleware::FRAGMENT_CACHE_DATA_ATTRIBUTE)
            : null;
        $fragmentCache = $fragmentCache instanceof RenderHookFragmentCacheData ? $fragmentCache : null;

        if ($fragmentCache instanceof RenderHookFragmentCacheData) {
            $content = $fragmentCache->shell;
        }

        if ($extension === 'html' && $this->containsUnsafeSharedHtml($laravelRequest, $content)) {
            return false;
        }

        $publication = resolve(HtmlCachePublicationGuard::class);
        $token = $publication->token($laravelRequest);
        $servesMinifiedContent = false;

        if ($response->getStatusCode() !== SymfonyResponse::HTTP_NOT_FOUND && $extension === 'html' && ! $fragmentCache instanceof RenderHookFragmentCacheData && config('capell-html-cache.minify_html', true) === true) {
            $content = resolve(HtmlMinifier::class)->minify($content);
            $servesMinifiedContent = true;
        }

        $write = function (PublicArtefactPermit $permit) use ($laravelRequest, $response, $path, $filename, $extension, $content, $fragmentCache): bool {
            $this->assertContainedPath($path);
            if ($response->getStatusCode() === SymfonyResponse::HTTP_NOT_FOUND) {
                $errorPath = $this->join([$path, $filename . self::ERROR_EXTENSION]);

                if (! $this->reserveErrorPageSlot($errorPath)) {
                    $laravelRequest->attributes->set(self::WRITE_DECLINED_ATTRIBUTE, true);

                    return false;
                }

                $this->files->makeDirectory($path, 0775, true, true);
                if (! $this->writeCacheFile(
                    $permit,
                    $laravelRequest,
                    $errorPath,
                    $content,
                )) {
                    return false;
                }

                $fragmentMetadataPath = $errorPath . self::FRAGMENT_METADATA_EXTENSION;
                $this->assertContainedPath($fragmentMetadataPath);

                if ($fragmentCache instanceof RenderHookFragmentCacheData) {
                    $metadata = json_encode($fragmentCache->metadata(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

                    if (! $this->writeCacheFile($permit, $laravelRequest, $fragmentMetadataPath, $metadata)) {
                        throw new RuntimeException('Unable to publish render hook fragment metadata for the cached 404 page.');
                    }

                    return true;
                }

                $this->files->delete($fragmentMetadataPath);

                return true;
            }

            $this->files->makeDirectory($path, 0775, true, true);

            $targetPath = $this->join([$path, $filename . '.' . $extension]);

            if (! $this->reserveVariantSlot($targetPath, StatelessPaginationRequest::cacheKeySuffix($laravelRequest))) {
                $laravelRequest->attributes->set(self::WRITE_DECLINED_ATTRIBUTE, true);

                return false;
            }

            if (! $this->writeCacheFile(
                $permit,
                $laravelRequest,
                $targetPath,
                $content,
            )) {
                return false;
            }

            $fragmentMetadataPath = $targetPath . self::FRAGMENT_METADATA_EXTENSION;
            $this->assertContainedPath($fragmentMetadataPath);

            if ($fragmentCache instanceof RenderHookFragmentCacheData) {
                $metadata = json_encode($fragmentCache->metadata(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

                if (! $this->writeCacheFile($permit, $laravelRequest, $fragmentMetadataPath, $metadata)) {
                    throw new RuntimeException('Unable to publish render hook fragment metadata for the cached page.');
                }

                return true;
            }

            $this->files->delete($fragmentMetadataPath);

            return true;
        };
        $published = $publication->publish($token, function (PublicArtefactPermit $permit) use ($write, $laravelRequest): bool {
            try {
                return $write($permit);
            } catch (Throwable $throwable) {
                // The guard reports and swallows this; remember it was the write, not the generation.
                $laravelRequest->attributes->set(self::WRITE_DECLINED_ATTRIBUTE, true);

                throw $throwable;
            }
        }, HtmlCachePublicationGuard::renderedModelKeys($laravelRequest));

        if (! $published) {
            $laravelRequest->attributes->set(HtmlCachePublicationGuard::REJECTED_ATTRIBUTE, true);
        }

        if ($published && $servesMinifiedContent) {
            // Serve the bytes that were stored, so the first (MISS) response is
            // identical to every later hit and an edge cache keeps the small copy.
            $response->setContent($content);
        }

        return $published;
    }

    public function getCachePage(Request $request): bool|string
    {
        $path = $this->getFileFromRequest($request);

        if ($path === null) {
            return false;
        }

        return $this->readCacheFile($path, $this->allowsCacheMutation($request));
    }

    public function getCacheErrorPage(Request $request): bool|string
    {
        $path = $this->getFileFromRequest($request, self::ERROR_EXTENSION);

        if ($path === null) {
            return false;
        }

        return $this->readCacheFile($path, $this->allowsCacheMutation($request));
    }

    /** Whether a page or error page is stored for the request, without reading it. It may have expired. */
    public function hasStoredCopy(Request $request): bool
    {
        return array_any(['.html', self::ERROR_EXTENSION], function (string $extension) use ($request): bool {
            $path = $this->getFileFromRequest($request, $extension);

            return $path !== null && $this->files->exists($path);
        });
    }

    public function hasCacheFragmentData(Request $request, string $extension = '.html'): bool
    {
        $path = $this->getFileFromRequest($request, $extension);

        if ($path === null) {
            return false;
        }

        $metadataPath = $path . self::FRAGMENT_METADATA_EXTENSION;
        $this->assertContainedPath($metadataPath);

        return $this->files->exists($path) && $this->files->exists($metadataPath);
    }

    public function getCacheFragmentData(Request $request, string $extension = '.html'): ?RenderHookFragmentCacheData
    {
        $path = $this->getFileFromRequest($request, $extension);

        if ($path === null) {
            return null;
        }

        $allowMutation = $this->allowsCacheMutation($request);
        $shell = $this->readCacheFile($path, $allowMutation);
        $metadataPath = $path . self::FRAGMENT_METADATA_EXTENSION;
        $this->assertContainedPath($metadataPath);

        if (! is_string($shell)) {
            if ($allowMutation) {
                $this->files->delete($metadataPath);
            }

            return null;
        }

        if (! $this->files->exists($metadataPath)) {
            return null;
        }

        try {
            return RenderHookFragmentCacheData::fromMetadata($shell, $this->decodeFragmentMetadata($metadataPath));
        } catch (Throwable $throwable) {
            report($throwable);
            if ($allowMutation) {
                $this->files->delete($metadataPath);
            }

            return null;
        }
    }

    public function shouldCachePage(Request $request, SymfonyResponse $response): bool
    {
        return ! $this->rejectionReason($request, $response) instanceof HtmlCacheEligibilityReason;
    }

    /** Return the actual first blocker so diagnostics cannot invent a response directive. */
    public function rejectionReason(Request $request, SymfonyResponse $response): ?HtmlCacheEligibilityReason
    {
        if (resolve(CacheBypassResolver::class)->shouldBypass()) {
            return HtmlCacheEligibilityReason::CacheBypassResolver;
        }

        if (config('capell-html-cache.enabled', true) !== true) {
            return HtmlCacheEligibilityReason::CacheDisabled;
        }

        if ($request->has('without_html_cache')) {
            return HtmlCacheEligibilityReason::ExplicitCacheBypass;
        }

        if ($request->query->count() > 0 && ! StatelessPaginationRequest::isCacheableVariant($request)) {
            return HtmlCacheEligibilityReason::QueryStringPresent;
        }

        if (resolve(ConfiguredHtmlCacheBypassRules::class)->shouldBypass($request)) {
            return HtmlCacheEligibilityReason::ConfiguredBypassRule;
        }

        if ($this->isInertiaRequest($request)) {
            return HtmlCacheEligibilityReason::InertiaRequest;
        }

        if (! $request->isMethod('GET') && ! $request->isMethod('HEAD')) {
            return HtmlCacheEligibilityReason::NonGetRequest;
        }

        if (resolve(HtmlCachePathResolver::class)->publishablePathForRequest($request) === null) {
            return HtmlCacheEligibilityReason::UnsafeRequestPath;
        }

        if ($this->sessionHasUserState($request)) {
            return HtmlCacheEligibilityReason::SessionUserState;
        }

        if (! in_array($response->getStatusCode(), [200, 404], true)) {
            return HtmlCacheEligibilityReason::UncacheableResponseStatus;
        }

        $responseReason = resolve(PublicResponseCachePolicy::class)->reasons($response)[0] ?? null;

        if ($responseReason instanceof HtmlCacheEligibilityReason) {
            return $responseReason;
        }

        if (! str_contains((string) $response->headers->get('Content-Type'), 'text/html')) {
            return HtmlCacheEligibilityReason::NonHtmlResponse;
        }

        $fragmentCache = $request->attributes->get(HtmlCacheMiddleware::FRAGMENT_CACHE_DATA_ATTRIBUTE);
        $content = $fragmentCache instanceof RenderHookFragmentCacheData
            ? $fragmentCache->shell
            : (string) $response->getContent();
        $htmlReason = $this->unsafeSharedHtmlReason($request, $content);

        if ($htmlReason instanceof HtmlCacheEligibilityReason) {
            return $htmlReason;
        }

        if ($request->headers->has('x-livewire')) {
            return HtmlCacheEligibilityReason::LivewireRequest;
        }

        return PublicReadDiskCopyPolicy::rejectionReason(PublicReadDiskCopyPolicy::stamp());
    }

    public function forget(string $slug): bool
    {
        return ForgetCachedUrlAction::run(
            $this->requestForSlug($slug),
            resolve(HtmlCacheStore::class)->usingPageFilesystem($this->files, $this->getCachePath()),
        );
    }

    /**
     * The URL a slug names on the current host. On the command line Laravel builds the
     * request from `app.url`, so a CLI clear addresses the application's own domain.
     */
    public function requestForSlug(string $slug): Request
    {
        return Request::create(request()->getSchemeAndHttpHost() . '/' . ltrim($slug, '/'));
    }

    public function clear(?string $path = null): bool
    {
        $directory = $this->getCachePath($path === null ? null : resolve(HtmlCachePathResolver::class)->directoryForPath($path));

        return resolve(HtmlCachePublicationGuard::class)->invalidate(function () use ($directory, $path): bool {
            $this->assertContainedPath($directory);

            if (! HtmlCacheFilesystem::directoryExists($directory)) {
                return false;
            }

            if ($path === null) {
                return $this->clearRootKeepingStaticArtefacts($directory);
            }

            if (! $this->files->deleteDirectory($directory, preserve: true)
                || $this->files->allFiles($directory, hidden: true) !== []
                || $this->files->directories($directory) !== []) {
                throw new RuntimeException(sprintf('Unable to delete HTML cache directory "%s".', $directory));
            }

            return true;
        });
    }

    /** Whether the session holds a flashed message, validation error, old form input or form status. */
    public function sessionHasUserState(Request $request): bool
    {
        if (! $request->hasSession()) {
            return false;
        }

        $session = $request->session();
        if (filled($session->get('_flash.old', []))) {
            return true;
        }

        if (filled($session->get('_flash.new', []))) {
            return true;
        }

        if ($session->has('errors')) {
            return true;
        }

        if ($session->has('_old_input')) {
            return true;
        }

        if ($session->has('status')) {
            return true;
        }

        if ($session->has('enquiry_status')) {
            return true;
        }

        return $session->has('roadmap-status');
    }

    /**
     * Empty the cache root except the Frontend-owned static error and
     * maintenance trees; see HtmlCacheStore::STATIC_ARTEFACT_DIRECTORIES.
     */
    private function clearRootKeepingStaticArtefacts(string $root): bool
    {
        foreach ($this->files->directories($root) as $child) {
            if (HtmlCacheStore::isStaticArtefactDirectory(basename($child))) {
                continue;
            }

            $this->assertContainedPath($child);

            if (! $this->files->deleteDirectory($child)) {
                throw new RuntimeException(sprintf('Unable to delete HTML cache directory "%s".', $child));
            }
        }

        foreach ($this->files->files($root, hidden: true) as $file) {
            $this->assertContainedPath($file->getPathname());

            if (! $this->files->delete($file->getPathname())) {
                throw new RuntimeException(sprintf('Unable to delete HTML cache file "%s".', $file->getPathname()));
            }
        }

        return true;
    }

    /** @return array<string, mixed> */
    private function decodeFragmentMetadata(string $path): array
    {
        $decoded = json_decode($this->files->get($path), true, 512, JSON_THROW_ON_ERROR);

        if (! is_array($decoded) || array_is_list($decoded)) {
            throw new RuntimeException('Fragment metadata root must be an object.');
        }

        $metadata = [];

        foreach ($decoded as $key => $value) {
            if (! is_string($key)) {
                throw new RuntimeException('Fragment metadata object keys must be strings.');
            }

            $metadata[$key] = $value;
        }

        return $metadata;
    }

    private function readCacheFile(string $path, bool $allowMutation): bool|string
    {
        $this->assertContainedPath($path);
        if (! $this->files->exists($path)) {
            return false;
        }

        $configuredTimeToLive = config(
            'capell-html-cache.filesystem_ttl_seconds',
            config('capell-html-cache.cache_ttl', 3600),
        );
        $timeToLive = is_numeric($configuredTimeToLive) ? max(0, (int) $configuredTimeToLive) : 3600;

        if ($timeToLive > 0 && $this->files->lastModified($path) <= now()->subSeconds($timeToLive)->timestamp) {
            if ($allowMutation) {
                $this->deleteStoredCopy($path);
            }

            return false;
        }

        try {
            $content = $this->files->get($path);

            // Stored by an earlier release without the script its components need: this visit makes it again.
            if (LivewireRuntimeInspector::isMissingFrom($content)) {
                if ($allowMutation) {
                    $this->deleteStoredCopy($path);
                }

                return false;
            }

            return $content;
        } catch (Throwable $throwable) {
            clearstatcache(true, $path);

            if (! is_file($path)) {
                return false;
            }

            throw $throwable;
        }
    }

    private function deleteStoredCopy(string $path): void
    {
        $this->files->delete($path);

        if (str_ends_with($path, '.html')) {
            $this->assertContainedPath($path . self::FRAGMENT_METADATA_EXTENSION);
            $this->files->delete($path . self::FRAGMENT_METADATA_EXTENSION);
        }
    }

    private function allowsCacheMutation(Request $request): bool
    {
        return ! $request->isMethod('HEAD');
    }

    private function reserveErrorPageSlot(string $targetPath): bool
    {
        if ($this->files->exists($targetPath)) {
            return true;
        }

        $configuredMaximum = config('capell-html-cache.error_pages.max_files_per_host', 500);
        $maximum = is_numeric($configuredMaximum) ? max(0, (int) $configuredMaximum) : 500;

        if ($maximum === 0) {
            return false;
        }

        $root = $this->getCachePath();

        if (! $this->files->isDirectory($root)) {
            return true;
        }

        $errorPages = array_values(array_filter(
            $this->files->allFiles($root),
            static fn (SplFileInfo $file): bool => str_ends_with($file->getFilename(), self::ERROR_EXTENSION),
        ));

        if (count($errorPages) < $maximum) {
            return true;
        }

        usort(
            $errorPages,
            static fn (SplFileInfo $first, SplFileInfo $second): int => $first->getMTime() <=> $second->getMTime(),
        );

        $configuredRetained = config('capell-html-cache.error_pages.retain_after_prune', 450);
        $retained = is_numeric($configuredRetained) ? max(0, (int) $configuredRetained) : 450;
        $retained = min($retained, max(0, $maximum - 1));

        $deleteCount = max(1, count($errorPages) - $retained);
        $deleted = 0;

        foreach (array_slice($errorPages, 0, $deleteCount) as $errorPage) {
            $this->assertContainedPath($errorPage->getPathname());
            if ($this->files->delete($errorPage->getPathname())) {
                $deleted++;
            }
        }

        return count($errorPages) - $deleted < $maximum;
    }

    private function reserveVariantSlot(string $targetPath, string $suffix): bool
    {
        if ($suffix === '' || $this->files->exists($targetPath)) {
            return true;
        }

        $configuredMaximum = config('capell-html-cache.stateless_pagination.max_variants_per_path', 100);
        $maximum = is_numeric($configuredMaximum) ? max(0, (int) $configuredMaximum) : 100;

        if ($maximum === 0) {
            return false;
        }

        $directory = dirname($targetPath);
        $filename = basename($targetPath);
        $markerPosition = strpos($filename, '~');

        if ($markerPosition === false) {
            return true;
        }

        $prefix = substr($filename, 0, $markerPosition) . '~';
        $extension = pathinfo($filename, PATHINFO_EXTENSION);
        $variants = array_values(array_filter(
            $this->files->files($directory),
            static fn (SplFileInfo $file): bool => str_starts_with($file->getFilename(), $prefix)
                && $file->getExtension() === $extension,
        ));

        if (count($variants) < $maximum) {
            return true;
        }

        usort($variants, static fn (SplFileInfo $first, SplFileInfo $second): int => $first->getMTime() <=> $second->getMTime());

        $this->assertContainedPath($variants[0]->getPathname());
        $deleted = $this->files->delete($variants[0]->getPathname());

        if ($deleted && $extension === 'html') {
            $this->assertContainedPath($variants[0]->getPathname() . self::FRAGMENT_METADATA_EXTENSION);
            $this->files->delete($variants[0]->getPathname() . self::FRAGMENT_METADATA_EXTENSION);
        }

        return $deleted;
    }

    /** @return array{string, string, string}|null */
    private function getDirectoryAndFileNames(SymfonyRequest $request, SymfonyResponse $response): ?array
    {
        /** @var Request $laravelRequest */
        $laravelRequest = $request;
        /** @var Response $laravelResponse */
        $laravelResponse = $response;

        $extension = $this->guessFileExtension($laravelResponse);
        $file = $this->getFileFromRequest($laravelRequest, '.' . $extension);

        if ($file === null) {
            return null;
        }

        return [dirname($file), pathinfo($file, PATHINFO_FILENAME), $extension];
    }

    private function guessFileExtension(SymfonyResponse $response): string
    {
        $contentType = $response->headers->get('Content-Type');

        if ($response instanceof JsonResponse || $contentType === 'application/json') {
            return 'json';
        }

        if (in_array($contentType, ['text/xml', 'application/xml'], true)) {
            return 'xml';
        }

        return 'html';
    }

    /**
     * @param  list<string>  $paths
     */
    private function join(array $paths): string
    {
        $trimmed = array_map(
            static fn (string $path): string => trim($path, '/'),
            $paths,
        );

        $target = implode('/', array_filter($trimmed, static fn (string $path): bool => $path !== ''));
        $source = $paths[0] ?? '';

        return str_starts_with($source, '/') ? '/' . $target : $target;
    }

    private function getDefaultCachePath(): ?string
    {
        if ($this->container?->bound('path.public') === true) {
            $publicPath = $this->container->make('path.public');

            return is_string($publicPath) ? $publicPath . '/page-cache' : null;
        }

        return null;
    }

    private function getFileFromRequest(Request $request, string $extension = '.html'): ?string
    {
        $path = resolve(HtmlCachePathResolver::class)->publishablePathForRequest($request, $extension);

        return $path === null ? null : $this->getCachePath($path);
    }

    private function isInertiaRequest(Request $request): bool
    {
        if ($request->headers->has('X-Inertia')) {
            return true;
        }

        if ($request->headers->has('X-Inertia-Version')) {
            return true;
        }

        if ($request->headers->has('X-Inertia-Partial-Component')) {
            return true;
        }

        if ($request->headers->has('X-Inertia-Partial-Data')) {
            return true;
        }

        return $request->headers->has('X-Inertia-Reset');
    }

    private function containsUnsafeSharedHtml(Request $request, string $content): bool
    {
        return $this->unsafeSharedHtmlReason($request, $content) instanceof HtmlCacheEligibilityReason;
    }

    private function unsafeSharedHtmlReason(Request $request, string $content): ?HtmlCacheEligibilityReason
    {
        try {
            $inspector = resolve(PublicHtmlSafetyInspector::class);

            if (! $this->hasMatchingSafeInspection($request, $content)
                && $inspector->containsAuthoringSurface($content)) {
                return HtmlCacheEligibilityReason::UnsafePublicOutput;
            }

            if (! method_exists($inspector, 'containsBakedCsrfToken')) {
                return HtmlCacheEligibilityReason::BakedSessionTokenInspectorUnavailable;
            }

            if ($inspector->containsBakedCsrfToken($content)) {
                return HtmlCacheEligibilityReason::BakedSessionToken;
            }
        } catch (Throwable) {
            return HtmlCacheEligibilityReason::PublicHtmlInspectionFailed;
        }

        return LivewireRuntimeInspector::isMissingFrom($content) ? HtmlCacheEligibilityReason::LivewireRuntimeMissing : null;
    }

    private function hasMatchingSafeInspection(Request $request, string $content): bool
    {
        return $request->attributes->get(AssertPublicHtmlContainsNoAuthoringSurfaceAction::SAFE_INSPECTION_PASSED_ATTRIBUTE) === true
            && $request->attributes->get(AssertPublicHtmlContainsNoAuthoringSurfaceAction::SAFE_INSPECTION_HASH_ATTRIBUTE) === hash('xxh128', $content);
    }

    /**
     * Disk copies are served without Laravel, so a write needs the permit
     * Core's PublishPublicArtefactAction issues under the publication guard.
     */
    private function writeCacheFile(PublicArtefactPermit $permit, Request $request, string $path, string $content): bool
    {
        $permit->assertActiveFor(resolve(HtmlCachePublicationGuard::class));
        $this->assertContainedPath($path);
        $staleCachedUrlId = $request->attributes->get(HtmlCacheMiddleware::STALE_CACHE_ID_ATTRIBUTE);
        $claimToken = $request->attributes->get(HtmlCacheMiddleware::STALE_CACHE_CLAIM_TOKEN_ATTRIBUTE);

        if ($staleCachedUrlId === null && $claimToken === null) {
            $this->files->replace($path, $content);

            return true;
        }

        return $this->replaceCacheFileForCurrentStaleClaim($permit, $staleCachedUrlId, $claimToken, $path, $content);
    }

    private function replaceCacheFileForCurrentStaleClaim(PublicArtefactPermit $permit, mixed $staleCachedUrlId, mixed $claimToken, string $path, string $content): bool
    {
        $permit->assertActiveFor(resolve(HtmlCachePublicationGuard::class));
        if (! is_numeric($staleCachedUrlId) || ! is_string($claimToken) || $claimToken === '') {
            return false;
        }

        $temporaryPath = $this->temporaryPathForAtomicReplace($path);
        $bytesWritten = $this->files->put($temporaryPath, $content);

        if ($bytesWritten === false || $bytesWritten !== strlen($content)) {
            throw new RuntimeException(sprintf('Unable to write temporary cache file for "%s".', $path));
        }

        $replaced = false;

        try {
            DB::transaction(function () use ($staleCachedUrlId, $claimToken, $path, $temporaryPath, &$replaced): void {
                $staleCachedUrl = StaleCachedUrl::query()
                    ->whereKey((int) $staleCachedUrlId)
                    ->lockForUpdate()
                    ->first();

                if (
                    ! $staleCachedUrl instanceof StaleCachedUrl
                    || $staleCachedUrl->status !== StaleCachedUrl::STATUS_PROCESSING
                    || $staleCachedUrl->claim_token !== $claimToken
                ) {
                    return;
                }

                if (! $this->files->move($temporaryPath, $path)) {
                    throw new RuntimeException(sprintf('Unable to replace cache file for "%s".', $path));
                }

                $replaced = true;
            });
        } finally {
            if ($this->files->exists($temporaryPath)) {
                $this->files->delete($temporaryPath);
            }
        }

        return $replaced;
    }

    private function temporaryPathForAtomicReplace(string $path): string
    {
        return dirname($path) . DIRECTORY_SEPARATOR . basename($path) . '.tmp.' . Str::uuid()->toString();
    }

    private function assertContainedPath(string $path): void
    {
        HtmlCacheFilesystem::assertContainedPath($path, $this->filesystemRoot ?? $this->getCachePath());
    }
}
