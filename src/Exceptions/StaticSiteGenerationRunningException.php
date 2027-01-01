<?php

declare(strict_types=1);

namespace Capell\HtmlCache\Exceptions;

use RuntimeException;

final class StaticSiteGenerationRunningException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('A static HTML generation run is already active.');
    }
}
