<?php

declare(strict_types=1);

namespace Capell\HtmlCache\Actions;

use Capell\HtmlCache\Data\EdgeCachePurgeData;
use Capell\HtmlCache\Models\CachedModelUrl;
use Capell\HtmlCache\Support\Cache\HtmlCachePathResolver;
use Capell\HtmlCache\Support\Cache\PageCache;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Queues the edge purge for a path cleared from the origin cache, so the CDN
 * refetches a fresh render instead of serving its copy until the TTL ends.
 *
 * It purges whether or not an origin copy was found: an earlier clear, the
 * maximum-age expiry or another server may have removed the origin copy while
 * the edge still holds one. A repeated purge is harmless, and a duplicate of one
 * still queued is dropped.
 *
 * @method static list<string> run(string $slug, bool $recursive = false)
 */
final class QueueEdgePurgeForClearedCachePathAction
{
    use AsFake;
    use AsObject;

    /** @return list<string> The URLs queued for purging. */
    public function handle(string $slug, bool $recursive = false): array
    {
        $urls = $recursive ? $this->trackedUrlsUnder($slug) : $this->urlFor($slug);

        if ($urls === []) {
            return [];
        }

        // The URL tag also covers the URL's ?page=2 copies, which the clear removed as well.
        PurgeEdgeCacheAction::dispatchAfterCommit(new EdgeCachePurgeData(
            tags: array_map(ResolveEdgeCacheTagsAction::urlTag(...), $urls),
            urls: $urls,
        ), urlScopedTags: true);

        return $urls;
    }

    /** @return list<string> */
    private function urlFor(string $slug): array
    {
        $url = resolve(PageCache::class)->requestForSlug($slug)->fullUrl();

        return filter_var($url, FILTER_VALIDATE_URL) === false ? [] : [$url];
    }

    /**
     * A recursive clear deletes a cache directory, which may hold many URLs. The
     * tracked URLs whose cache file lives under that directory are purged; an
     * untracked file there has no known URL.
     *
     * @return list<string>
     */
    private function trackedUrlsUnder(string $slug): array
    {
        if (! Schema::hasTable((new CachedModelUrl)->getTable())) {
            return [];
        }

        $paths = resolve(HtmlCachePathResolver::class);

        try {
            $directory = $paths->directoryForPath($slug);
        } catch (InvalidArgumentException) {
            return [];
        }

        $urls = [];

        foreach (CachedModelUrl::query()->with('siteDomain')->orderBy('id')->lazy() as $row) {
            try {
                $path = $paths->pathForRequestUrl($row->url, $row->siteDomain);
            } catch (InvalidArgumentException) {
                continue;
            }

            if ($directory === '' || str_starts_with($path, $directory . '/')) {
                $urls[$row->url] = true;
            }
        }

        return array_keys($urls);
    }
}
