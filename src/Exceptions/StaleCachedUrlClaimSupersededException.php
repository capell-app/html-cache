<?php

declare(strict_types=1);

namespace Capell\HtmlCache\Exceptions;

use RuntimeException;

/**
 * The stale row this refresh claimed was marked stale again (or claimed by another
 * worker) while it rendered. The row is pending under the newer mark and the normal
 * stale paths refresh it, so this is a deferral, not a failure of the render.
 */
final class StaleCachedUrlClaimSupersededException extends RuntimeException {}
