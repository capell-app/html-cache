<?php

declare(strict_types=1);

namespace Capell\HtmlCache\Data;

use Spatie\LaravelData\Data;

/** Some of the pages without a stored copy, and how many there are in all. */
final class UncachedPagesData extends Data
{
    /** @var list<UncachedPageData> */
    public readonly array $pages;

    public readonly int $total;

    /** @param list<UncachedPageData> $pages */
    public function __construct(array $pages, ?int $total = null, public readonly int $page = 1, public readonly int $perPage = 50)
    {
        usort($pages, static fn (UncachedPageData $left, UncachedPageData $right): int => self::slowestFirst(
            $left->lastRenderMilliseconds,
            $left->url,
            $right->lastRenderMilliseconds,
            $right->url,
        ));

        $this->pages = $pages;
        $this->total = $total ?? count($pages);
    }

    /** Pages that were never measured come last. */
    public static function slowestFirst(?float $leftMilliseconds, string $leftUrl, ?float $rightMilliseconds, string $rightUrl): int
    {
        return [$rightMilliseconds ?? -1.0, $leftUrl] <=> [$leftMilliseconds ?? -1.0, $rightUrl];
    }
}
