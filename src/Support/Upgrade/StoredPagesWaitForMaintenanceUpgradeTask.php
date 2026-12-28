<?php

declare(strict_types=1);

namespace Capell\HtmlCache\Support\Upgrade;

use Capell\Core\Contracts\UpgradeTaskContract;
use Capell\Core\Data\UpgradeContext;
use Capell\HtmlCache\Models\StaleCachedUrl;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Override;
use RuntimeException;

/**
 * Every upgrade marks the stored pages as old, whatever way it was started, so a page that an earlier
 * release drew is made again by this one.
 *
 * An upgrade during `php artisan down` cannot make the stored pages again, because every page
 * answers with the maintenance page. The person who runs it is told what happens to them.
 */
final class StoredPagesWaitForMaintenanceUpgradeTask implements UpgradeTaskContract
{
    /** The container tag Core's upgrade runner collects tasks from; Core owns the name and reads it as a literal. */
    public const string TAG = 'capell.upgrade-tasks';

    #[Override]
    public function label(): string
    {
        return (string) __('capell-html-cache::cache.upgrade_stored_pages');
    }

    #[Override]
    public function run(UpgradeContext $context): bool
    {
        if ($context->dryRun) {
            return true;
        }

        if (Artisan::call('capell:html-cache:clear') !== Command::SUCCESS) {
            throw new RuntimeException(trim(Artisan::output()));
        }

        if (app()->isDownForMaintenance() && StaleCachedUrl::waitForMaintenanceToEnd()) {
            $context->addNote((string) __('capell-html-cache::cache.refresh_after_maintenance'));
        }

        return true;
    }
}
