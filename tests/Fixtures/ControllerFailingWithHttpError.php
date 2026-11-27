<?php

declare(strict_types=1);

namespace Capell\HtmlCache\Tests\Fixtures;

use Symfony\Component\HttpKernel\Exception\HttpException;

final class ControllerFailingWithHttpError
{
    public function __construct()
    {
        throw new HttpException(503, 'Unavailable while the middleware is read.');
    }

    public function show(): string
    {
        return 'orders';
    }
}
