<?php

declare(strict_types=1);

namespace Capell\HtmlCache\Tests\Fixtures;

use RuntimeException;

final class ControllerFailingToBuild
{
    public function __construct()
    {
        throw new RuntimeException('Unavailable while the middleware is read.');
    }

    public function show(): string
    {
        return 'orders';
    }
}
