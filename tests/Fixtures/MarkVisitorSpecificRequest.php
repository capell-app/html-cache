<?php

declare(strict_types=1);

namespace Capell\HtmlCache\Tests\Fixtures;

use Capell\Frontend\Support\Cache\PrivateFrontendResponse;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class MarkVisitorSpecificRequest
{
    public function handle(Request $request, Closure $next): Response
    {
        PrivateFrontendResponse::mark($request);

        return $next($request);
    }
}
