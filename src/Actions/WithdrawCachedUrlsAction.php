<?php

declare(strict_types=1);

namespace Capell\HtmlCache\Actions;

use Capell\HtmlCache\Exceptions\StoredPagesClearOverdueException;
use Capell\HtmlCache\Models\CachedModelUrl;
use Capell\HtmlCache\Support\Cache\HtmlCachePathResolver;
use Capell\HtmlCache\Support\Cache\HtmlCachePublicationGuard;
use Carbon\CarbonImmutable;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * @method static int run(list<CachedModelUrl|string> $urls, ?CarbonImmutable $deadline = null)
 */
final class WithdrawCachedUrlsAction
{
    use AsFake;
    use AsObject;

    /**
     * Hard-withdraw these URLs only: fence their in-flight renders, delete
     * their origin artefacts and purge their edge copies in one batch. The
     * site-wide publication generation is left alone, so renders of every
     * other URL still publish.
     *
     * @param  list<CachedModelUrl|string>  $urls
     * @param  CarbonImmutable|null  $deadline  gives up with a StoredPagesClearOverdueException once this has passed
     */
    public function handle(array $urls, ?CarbonImmutable $deadline = null): int
    {
        $paths = resolve(HtmlCachePathResolver::class);
        $urlKeys = [];

        foreach ($urls as $url) {
            $urlString = $url instanceof CachedModelUrl ? $url->url : $url;

            if ($paths->hasSafeKey($urlString) && $paths->hasTrustedHost($urlString)) {
                $urlKeys[] = HtmlCachePublicationGuard::urlKeyForUrl($urlString);
            }
        }

        // Fence before deleting: a render holding an older token for one of
        // these URLs is refused whether it publishes before or after deletion.
        resolve(HtmlCachePublicationGuard::class)->fence($urlKeys);

        return PurgeEdgeCacheAction::batch(static function () use ($urls, $deadline): int {
            $withdrawn = 0;

            foreach ($urls as $url) {
                throw_if($deadline?->isPast() ?? false, StoredPagesClearOverdueException::class);

                if (ClearCachedUrlAction::run($url, allPorts: true, prefenced: true)) {
                    $withdrawn++;
                }
            }

            return $withdrawn;
        });
    }
}
