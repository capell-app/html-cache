<?php

declare(strict_types=1);

namespace Capell\HtmlCache\Actions;

use Capell\Core\Contracts\Pageable;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\SiteDomain;
use Capell\HtmlCache\Models\CachedModelUrl;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Collection;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use UnexpectedValueException;

/**
 * @method static Collection<int, string> run(Model|string $model, int|string|null $modelKey = null, bool $includePageUrls = true)
 */
final class ResolveCachedUrlsForModelAction
{
    use AsFake;
    use AsObject;

    /**
     * Resolve tracked URLs without changing cache state. The addresses of a
     * page, or of any other model that serves its own address (a blog
     * article), also cover uncaptured entries, including cached 404 responses
     * stored while the model was a draft or scheduled.
     *
     * @return Collection<int, string>
     */
    public function handle(Model|string $model, int|string|null $modelKey = null, bool $includePageUrls = true): Collection
    {
        $morphClass = $model instanceof Model ? $model->getMorphClass() : $model;
        $key = $model instanceof Model ? $model->getKey() : $modelKey;

        if ($key !== null && ! is_int($key) && ! is_string($key)) {
            throw new UnexpectedValueException('Cacheable model keys must be integers or strings.');
        }

        $key = (int) $key;

        $urls = CachedModelUrl::query()
            ->where('cacheable_type', $morphClass)
            ->where('cacheable_id', $key)
            ->pluck('url')
            ->filter(static fn (mixed $url): bool => is_string($url))
            ->unique()
            ->values();

        if ($includePageUrls && is_a(Relation::getMorphedModel($morphClass) ?? $morphClass, Pageable::class, true)) {
            $pageUrls = PageUrl::query()
                ->where('pageable_type', $morphClass)
                ->where('pageable_id', $key)
                ->with('siteDomain')
                ->get()
                // A URL in a language with no site domain is not served, so it has no cached page to clear.
                ->filter(static fn (PageUrl $pageUrl): bool => $pageUrl->getRelation('siteDomain') instanceof SiteDomain)
                ->map(fn (PageUrl $pageUrl): string => $pageUrl->fullUrl());

            $urls = $urls
                ->merge($pageUrls)
                ->unique()
                ->values();
        }

        return $urls;
    }
}
