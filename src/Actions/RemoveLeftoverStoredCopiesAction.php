<?php

declare(strict_types=1);

namespace Capell\HtmlCache\Actions;

use Capell\HtmlCache\Support\Cache\HtmlCacheStore;
use Capell\HtmlCache\Support\StoredPagesSwitch;
use Illuminate\Support\Facades\Cache;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

/**
 * Runs after the response of every request. It finds stored copies on a site
 * that no longer uses them, however that came about: the extension disabled or
 * failed, caching switched off in the configuration, a removal that failed, a
 * render that finished after the removal, or Core putting stored pages back
 * when a lockdown ends. Without such copies it costs one directory look-up
 * while the extension is off, and nothing while it is on.
 *
 * @method static void run(bool $enabledAtBoot = true)
 */
final class RemoveLeftoverStoredCopiesAction
{
    use AsFake;
    use AsObject;

    public const string RETRY_KEY = 'capell-html-cache:remove-leftover-copies';

    private const int RETRY_SECONDS = 60;

    /** @param  bool  $enabledAtBoot  the setting this application started with: the diagnose command switches it off for one render */
    public function handle(bool $enabledAtBoot = true): void
    {
        $extensionIsOff = StoredPagesSwitch::extensionIsOff();

        if (! $extensionIsOff && ($enabledAtBoot || config('capell-html-cache.enabled', true) === true)) {
            return;
        }

        try {
            if (! resolve(HtmlCacheStore::class)->hasStoredCopies(withMaintenancePages: $extensionIsOff)) {
                return;
            }

            // One request at a time, and a removal that fails is not tried again on every request.
            if (! Cache::add(self::RETRY_KEY, true, self::RETRY_SECONDS)) {
                return;
            }

            RemoveStoredCopiesAction::run(awaitEdgePurge: false, withMaintenancePages: $extensionIsOff);
        } catch (Throwable $throwable) {
            report($throwable);
        }
    }
}
