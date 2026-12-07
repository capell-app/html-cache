<?php

declare(strict_types=1);

namespace Capell\HtmlCache\Actions;

use Capell\Frontend\Contracts\StaticMaintenancePageStore;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

/** Reads a generated maintenance page so admins can preview it before turning maintenance on. */
final class ReadMaintenancePagePreviewAction
{
    use AsFake;
    use AsObject;

    public function handle(string $file): ?string
    {
        if ($file === '' || ! app()->bound(StaticMaintenancePageStore::class)) {
            return null;
        }

        $path = resolve(StaticMaintenancePageStore::class)->path($file);

        if ($path === null || ! is_file($path)) {
            return null;
        }

        try {
            // capell-security-scan: local-stream the path comes from the maintenance page store, never from input
            $contents = file_get_contents($path);
        } catch (Throwable) {
            return null;
        }

        return is_string($contents) && $contents !== '' ? $contents : null;
    }
}
