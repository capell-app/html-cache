<?php

declare(strict_types=1);

namespace Capell\HtmlCache\Support\Cache;

use Capell\Core\Models\SiteDomain;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Exception\BadRequestException;
use Symfony\Component\HttpFoundation\Exception\SuspiciousOperationException;

final class HtmlCachePathResolver
{
    private const int MAX_PATH_SEGMENT_LENGTH = 255;

    private const int MAX_RELATIVE_PATH_LENGTH = 2048;

    /**
     * The stored key is shared by publication, reads and every URL invalidation.
     * Laravel decodes path segments and aliases index; raw URL paths are not keys.
     */
    public function relativePathForRequest(Request $request, string $extension = '.html', bool $vary = true): ?string
    {
        if ($request->query->count() > 0 && ! StatelessPaginationRequest::hasStoredVariantKey($request)) {
            return null;
        }

        $segments = $this->safeRequestSegments($request);

        if ($segments === null) {
            return null;
        }

        $filename = array_pop($segments);
        $filename = in_array($filename, [null, '', 'index'], true) ? 'pc__index__pc' : $filename;

        $filename .= StatelessPaginationRequest::cacheKeySuffix($request) . ($vary ? $this->varySuffix($request) : '') . $extension;

        return strlen($filename) <= self::MAX_PATH_SEGMENT_LENGTH ? implode('/', [...$segments, $filename]) : null;
    }

    /**
     * The key a new cache entry may be written under. Laravel decodes
     * %EF%BB%BF to a raw byte order mark, and the page_cache disk refuses any
     * name with a control or format character, so such a page is served
     * uncached. Clears keep using relativePathForRequest(): entries written
     * before this rule must still be found and removed.
     */
    public function publishablePathForRequest(Request $request, string $extension = '.html', bool $vary = true): ?string
    {
        $path = $this->relativePathForRequest($request, $extension, $vary);

        return $path === null || HtmlCacheFilesystem::hasUnstorableCharacters($path) ? null : $path;
    }

    public function isPublishable(string|Request $url): bool
    {
        try {
            return $this->publishablePathForRequest($url instanceof Request ? $url : Request::create($url)) !== null;
        } catch (BadRequestException) {
            return false;
        }
    }

    public function pathForRequestUrl(string|Request $url, ?SiteDomain $siteDomain = null, bool $error = false, bool $vary = true): string
    {
        $request = $url instanceof Request ? $url : Request::create($url);

        // An unsupported query has no stored key; a missing suffix must never alias canonical files.
        if ($request->query->count() > 0 && ! StatelessPaginationRequest::hasStoredVariantKey($request)) {
            throw new InvalidArgumentException('Unsupported query parameters have no HTML cache path.');
        }

        $path = $this->relativePathForRequest($request, $error ? PageCache::ERROR_EXTENSION : '.html', $vary);

        if ($path === null) {
            throw new InvalidArgumentException('Unsafe URL for cache path.');
        }

        return $this->rootForRequest($request, $siteDomain) . '/' . $path;
    }

    public function hasSafeKey(string|Request $url): bool
    {
        try {
            return $this->relativePathForRequest($url instanceof Request ? $url : Request::create($url)) !== null;
        } catch (BadRequestException) {
            return false;
        }
    }

    /**
     * Whether the application answers at the address's host. It refuses one outside its trusted hosts, such as that
     * of a domain that was switched off, so no page can be stored there any more.
     */
    public function hasTrustedHost(string $url): bool
    {
        try {
            Request::create($url)->getHost();

            return true;
        } catch (SuspiciousOperationException) {
            return false;
        }
    }

    public function rootForRequest(Request $request, ?SiteDomain $siteDomain = null): string
    {
        // The model accessor falls back to the ambient request. Wildcard
        // mappings must use the request whose cache key we are resolving.
        $configuredScheme = $siteDomain?->getAttributes()['scheme'] ?? null;
        $scheme = is_string($configuredScheme) ? $configuredScheme : $request->getScheme();
        $domain = $siteDomain->domain ?? $request->getHost();
        $this->assertSafeSegment('scheme', $scheme);
        $this->assertSafeSegment('domain', $domain);

        $root = sprintf('%s.%s', $scheme, $domain);
        $port = $this->nonStandardPortForRequest($request);

        return $port === null ? $root : sprintf('~port-%d/%s', $port, $root);
    }

    public function nonStandardPortForRequest(Request $request): ?int
    {
        $effectivePort = $request->getPort();
        $port = (int) $effectivePort;

        // Both standard ports retain nginx's legacy roots, including proxy scheme
        // mismatches and string or absent SERVER_PORT values.
        return $effectivePort === null || $port === 80 || $port === 443 ? null : $port;
    }

    public function directoryForPath(string $path): string
    {
        $request = Request::create('/' . ltrim($path, '/'));
        $segments = $this->safeRequestSegments($request);

        if ($request->query->count() > 0 || $segments === null) {
            throw new InvalidArgumentException('Unsafe directory for cache path.');
        }

        return implode('/', $segments);
    }

    public function directoryForSiteDomain(SiteDomain $siteDomain): string
    {
        return rtrim($this->rootForRequest(Request::create($this->originForSiteDomain($siteDomain)), $siteDomain) . '/' . $this->directoryForPath($siteDomain->path ?? ''), '/');
    }

    public function pathForUrl(string $url, SiteDomain $siteDomain, bool $error = false): string
    {
        $this->assertSafeSegment('scheme', $siteDomain->scheme);
        $this->assertSafeSegment('domain', $siteDomain->domain);
        $this->assertSafePath('site domain path', $siteDomain->path ?? '/');
        $this->assertSafePath('URL', $url);

        $absoluteUrl = sprintf('%s%s/%s', $this->originForSiteDomain($siteDomain), rtrim($siteDomain->path ?? '', '/'), ltrim($url, '/'));

        return $this->pathForRequestUrl($absoluteUrl, $siteDomain, $error);
    }

    /** @return list<string> */
    public function historicalPathsForStoredPath(string $path, Request $request, ?SiteDomain $siteDomain = null): array
    {
        // Index paths predate decoded segments and the current index alias.
        $this->assertSafePath('stored URL', $path);
        $root = $this->rootForRequest($request, $siteDomain);
        $domainPath = rtrim($siteDomain->path ?? '', '/');
        $base = $root . $domainPath;
        if ($path !== '/') {
            $base .= '/' . ltrim($path, '/');
        } elseif ($domainPath === '') {
            $base .= '/pc__index__pc';
        }

        $base .= StatelessPaginationRequest::cacheKeySuffix($request);

        return [$base . '.html', $base . PageCache::ERROR_EXTENSION];
    }

    public function normalizePathFromUrl(string $url): string
    {
        $path = parse_url($url, PHP_URL_PATH);

        return is_string($path) && $path !== '' ? $path : '/';
    }

    private function varySuffix(Request $request): string
    {
        $configured = config('capell-html-cache.cache_vary_headers', []);
        $headers = is_array($configured) ? array_filter($configured, is_string(...)) : [];
        $names = array_values(array_unique(array_filter(array_map(static fn (string $name): string => strtolower(trim($name)), $headers))));
        sort($names);
        if ($names === []) {
            return '';
        }

        $values = [];
        foreach ($names as $name) {
            $values[$name] = $request->headers->all($name);
        }

        return '~v' . hash('sha256', json_encode($values, JSON_THROW_ON_ERROR));
    }

    private function originForSiteDomain(SiteDomain $siteDomain): string
    {
        $this->assertSafeSegment('scheme', $siteDomain->scheme);
        $this->assertSafeSegment('domain', $siteDomain->domain);

        return sprintf('%s://%s%s', $siteDomain->scheme, $siteDomain->domain, $siteDomain->port === null ? '' : ':' . $siteDomain->port);
    }

    /** @return list<string>|null */
    private function safeRequestSegments(Request $request): ?array
    {
        $segments = $request->segments();
        $safeSegments = [];
        $relativePathLength = 0;

        foreach ($segments as $segment) {
            if (! is_string($segment)) {
                return null;
            }

            $decodedSegment = $this->fullyDecodedSegment($segment);
            $relativePathLength += strlen($segment) + 1;

            if (strlen($segment) > self::MAX_PATH_SEGMENT_LENGTH
                || $relativePathLength > self::MAX_RELATIVE_PATH_LENGTH
                || str_contains($decodedSegment, '..')
                || $decodedSegment === '.'
                || preg_match('/[\x00-\x1F\x7F\/\\\\]/', $decodedSegment) === 1) {
                return null;
            }

            $safeSegments[] = $segment;
        }

        return $safeSegments;
    }

    private function assertSafeSegment(string $label, ?string $value): void
    {
        $decodedValue = $this->fullyDecodedSegment($value ?? '');

        if ($value === null || $value === '' || preg_match('/[\x00-\x1F\x7F\/\\\\]/', $decodedValue) === 1 || str_contains($decodedValue, '..')) {
            throw new InvalidArgumentException(sprintf('Unsafe %s for cache path.', $label));
        }
    }

    private function assertSafePath(string $label, string $value): void
    {
        $decodedValue = $this->fullyDecodedSegment($value);

        if (preg_match('/[\x00-\x1F\x7F\\\\]/', $decodedValue) === 1) {
            throw new InvalidArgumentException(sprintf('Unsafe %s for cache path.', $label));
        }

        if (str_starts_with($decodedValue, '//')) {
            throw new InvalidArgumentException(sprintf('Unsafe %s for cache path.', $label));
        }

        foreach (explode('/', $decodedValue) as $segment) {
            if ($segment === '.' || $segment === '..' || str_contains($segment, '..')) {
                throw new InvalidArgumentException(sprintf('Unsafe %s for cache path.', $label));
            }
        }
    }

    private function fullyDecodedSegment(string $value): string
    {
        $decodedValue = $value;

        for ($attempt = 0; $attempt < 3; $attempt++) {
            $nextValue = rawurldecode($decodedValue);

            if ($nextValue === $decodedValue) {
                return $decodedValue;
            }

            $decodedValue = $nextValue;
        }

        return $decodedValue;
    }
}
