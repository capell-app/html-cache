<?php

declare(strict_types=1);

namespace Capell\HtmlCache\Support;

use Capell\Core\Facades\CapellCore;
use Capell\Core\Support\Packages\InstalledRuntimeLifecycle;
use Capell\HtmlCache\Actions\RemoveLeftoverStoredCopiesAction;
use Capell\HtmlCache\Providers\HtmlCacheServiceProvider;
use Throwable;

/**
 * Whether the extension is off. Laravel's own package discovery loads the
 * service provider of every package on disk, so this package's code also runs
 * on a site where the extension was turned off or only downloaded. There, no
 * stored page may be read or written: nothing renews it any more.
 */
final class StoredPagesSwitch
{
    /**
     * True only when the site's extension records say so. A database that
     * cannot be read gives no answer, and stored pages are what keeps a site
     * readable while its database is down; an extension that is on but failed
     * to start in this process is not off either.
     */
    public static function extensionIsOff(): bool
    {
        if (CapellCore::isPackageInstalled(HtmlCacheServiceProvider::$packageName)) {
            return false;
        }

        if (resolve(InstalledRuntimeLifecycle::class)->packageFailed(HtmlCacheServiceProvider::$packageName)) {
            return false;
        }

        return ! CapellCore::getExtensionRecordsReadFailure() instanceof Throwable;
    }

    /**
     * Takes away what is still stored while the extension is off, once the request or command is done. Nothing can be
     * done when this very command removed the package from disk: its classes no longer load.
     */
    public static function tidyUpAfterwards(bool $enabledAtBoot, string $packageFile = __FILE__): void
    {
        clearstatcache(true, $packageFile);

        // The file is gone after a removal by Composer, and only the link to it when the package is developed on this machine.
        if (is_file($packageFile) && class_exists(RemoveLeftoverStoredCopiesAction::class)) {
            RemoveLeftoverStoredCopiesAction::run($enabledAtBoot);
        }
    }
}
