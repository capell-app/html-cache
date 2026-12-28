<?php

declare(strict_types=1);

namespace Capell\HtmlCache\Actions;

use Capell\Core\Contracts\PackageLifecycleAction;
use Capell\Core\Contracts\ProgressReporter;
use Capell\Core\Data\PackageData;
use Capell\HtmlCache\Support\Cache\HtmlCacheStore;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Runs before the extension counts as on. A copy stored before it was turned
 * off has missed every change since, so it must be gone before anything is
 * served from the store again; if it cannot be removed the install stops.
 */
final class InstallHtmlCachePackageAction implements PackageLifecycleAction
{
    use AsFake;
    use AsObject;

    public function handle(PackageData $package, array $arguments = [], ?ProgressReporter $reporter = null): void
    {
        if (resolve(HtmlCacheStore::class)->hasStoredCopies()) {
            RemoveStoredCopiesAction::run();
        }
    }
}
