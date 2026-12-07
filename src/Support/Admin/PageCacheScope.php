<?php

declare(strict_types=1);

namespace Capell\HtmlCache\Support\Admin;

use Capell\HtmlCache\Models\CachedModelUrl;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Narrows a page query to pages that do, or do not, have a cached HTML copy.
 */
final class PageCacheScope
{
    /**
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public static function apply(Builder $query, bool $cached): Builder
    {
        $cachedCopy = self::cachedCopy($query);

        return $cached ? $query->whereExists($cachedCopy) : $query->whereNotExists($cachedCopy);
    }

    /**
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @return Closure(QueryBuilder): void
     */
    public static function cachedCopy(Builder $query): Closure
    {
        $model = $query->getModel();
        $cachedTable = (new CachedModelUrl)->getTable();

        return static function (QueryBuilder $subQuery) use ($model, $cachedTable): void {
            $subQuery->selectRaw('1')
                ->from($cachedTable)
                ->where($cachedTable . '.cacheable_type', $model->getMorphClass())
                ->whereColumn($cachedTable . '.cacheable_id', $model->getQualifiedKeyName());
        };
    }
}
