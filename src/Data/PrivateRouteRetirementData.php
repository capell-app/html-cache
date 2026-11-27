<?php

declare(strict_types=1);

namespace Capell\HtmlCache\Data;

final readonly class PrivateRouteRetirementData
{
    public function __construct(
        /** whether the private route table had changed, so both cache roots were cleared */
        public bool $cleared,
        public int $purges,
        public bool $deliveryFailed,
        /** @var list<string> paths left in place, with the reason; the whole-site purge is still owed */
        public array $failures = [],
    ) {}
}
