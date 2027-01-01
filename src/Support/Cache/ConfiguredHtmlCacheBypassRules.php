<?php

declare(strict_types=1);

namespace Capell\HtmlCache\Support\Cache;

use Capell\HtmlCache\Http\Middleware\HtmlCacheMiddleware;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

final class ConfiguredHtmlCacheBypassRules
{
    public function shouldBypass(Request $request): bool
    {
        if ($request->attributes->get(HtmlCacheMiddleware::INTERNAL_BYPASS_ATTRIBUTE) === true || $this->pathMatches($request)) {
            return true;
        }

        if ($this->cookieMatches($request)) {
            return true;
        }

        if ($this->isUnderForwardedPrefix($request) || $this->carriesInput($request)) {
            return true;
        }

        return $this->headerMatches($request);
    }

    /**
     * A proxy can serve the site under a folder that the path it passes on does not hold. The page is the one of that
     * folder, while a copy is kept under the path alone, so these pages are made for each visit.
     */
    public function isUnderForwardedPrefix(Request $request): bool
    {
        if (! $request->headers->has('X-Forwarded-Prefix')) {
            return false;
        }

        // The framework decides whether the folder counts: the proxy must be trusted, and this header of it as well.
        $withoutPrefix = clone $request;
        $withoutPrefix->headers->remove('X-Forwarded-Prefix');

        return $withoutPrefix->getBaseUrl() !== $request->getBaseUrl();
    }

    public function shouldBypassUrl(string $url): bool
    {
        $path = parse_url($url, PHP_URL_PATH);

        if (! is_string($path) || $path === '') {
            return false;
        }

        return $this->pathMatches(Request::create($path));
    }

    /**
     * Laravel reads the JSON inside a request as input, for a visit to a page as well. A page list takes its page number
     * from there, while a copy is kept under the address alone.
     */
    private function carriesInput(Request $request): bool
    {
        return ($request->isMethod('GET') || $request->isMethod('HEAD')) && $request->request->count() > 0;
    }

    private function pathMatches(Request $request): bool
    {
        $path = $this->normalizedPath($request);

        return array_any($this->configuredPatterns('capell-html-cache.bypass.paths'), fn (string $pattern): bool => $this->matchesPathPattern($pattern, $path));
    }

    private function cookieMatches(Request $request): bool
    {
        $cookieNames = $this->cookieNames($request);

        foreach ($this->configuredPatterns('capell-html-cache.bypass.cookies') as $pattern) {
            foreach ($cookieNames as $cookieName) {
                if (Str::is($pattern, $cookieName)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function headerMatches(Request $request): bool
    {
        $headerNames = $this->headerNames($request);

        foreach ($this->configuredPatterns('capell-html-cache.bypass.headers') as $pattern) {
            $normalizedPattern = Str::lower($pattern);

            foreach ($headerNames as $headerName) {
                if (Str::is($normalizedPattern, $headerName)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function matchesPathPattern(string $pattern, string $path): bool
    {
        $normalizedPattern = $this->normalizePathPattern($pattern);
        if (Str::is($normalizedPattern, $path)) {
            return true;
        }

        return Str::is(ltrim($normalizedPattern, '/'), ltrim($path, '/'));
    }

    private function normalizedPath(Request $request): string
    {
        $path = '/' . trim($request->path(), '/');

        return $path === '/.' ? '/' : $path;
    }

    private function normalizePathPattern(string $pattern): string
    {
        if ($pattern === '/' || $pattern === '*') {
            return $pattern;
        }

        return '/' . ltrim($pattern, '/');
    }

    /**
     * @return list<string>
     */
    private function configuredPatterns(string $configKey): array
    {
        $patterns = config($configKey, []);

        if (! is_array($patterns)) {
            return [];
        }

        return array_values(array_filter(
            array_map(
                static fn (mixed $pattern): ?string => is_string($pattern) && trim($pattern) !== ''
                    ? trim($pattern)
                    : null,
                $patterns,
            ),
            static fn (?string $pattern): bool => $pattern !== null,
        ));
    }

    /**
     * @return list<string>
     */
    private function cookieNames(Request $request): array
    {
        $names = array_keys($request->cookies->all());
        $cookieHeader = $request->headers->get('Cookie');

        if (is_string($cookieHeader) && $cookieHeader !== '') {
            foreach (explode(';', $cookieHeader) as $cookiePair) {
                $cookieName = trim(explode('=', $cookiePair, 2)[0] ?? '');

                if ($cookieName !== '') {
                    $names[] = $cookieName;
                }
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * @return list<string>
     */
    private function headerNames(Request $request): array
    {
        return array_values(array_unique(array_map(
            Str::lower(...),
            $request->headers->keys(),
        )));
    }
}
