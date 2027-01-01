<?php

declare(strict_types=1);

namespace Capell\HtmlCache\Exceptions;

use RuntimeException;

/** Page by page took longer than the person who saved may be kept waiting. */
final class StoredPagesClearOverdueException extends RuntimeException {}
