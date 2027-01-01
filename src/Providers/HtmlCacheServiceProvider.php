<?php

declare(strict_types=1);

namespace Capell\HtmlCache\Providers;

use Capell\Admin\Contracts\AdminTools\AdminToolItem;
use Capell\Admin\Contracts\Cache\AdminCacheCleaner;
use Capell\Admin\Contracts\Cache\StaticSiteGenerationDispatcher;
use Capell\Admin\Contracts\DashboardSettingsContributor;
use Capell\Admin\Contracts\Diagnostics\SiteHealthReportExtender;
use Capell\Admin\Contracts\Diagnostics\SiteHealthWidget;
use Capell\Admin\Contracts\EditorImpact\EditorImpactConsequencePlanner;
use Capell\Admin\Contracts\Extenders\ListTileExtender;
use Capell\Admin\Contracts\Extenders\PageTableExtender;
use Capell\Admin\Contracts\Extenders\SiteHeaderActionExtender;
use Capell\Admin\Enums\DashboardEnum;
use Capell\Admin\Facades\CapellAdmin;
use Capell\Core\Actions\Install\RegisterProviderCommandsInCurrentProcessAction;
use Capell\Core\Contracts\RuntimeRefreshWarmer;
use Capell\Core\Data\PublicModelWithdrawalData;
use Capell\Core\Enums\ExtensionStatusEnum;
use Capell\Core\Events\FrontendSurrogateKeysInvalidated;
use Capell\Core\Events\PackageInstalled;
use Capell\Core\Events\PackageUninstalled;
use Capell\Core\Events\SiteSpecPrivacyRepaired;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\CapellExtension;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Octane\Resettable;
use Capell\Core\Support\Database\RuntimeSchemaState;
use Capell\Core\Support\Extensions\ExtensionContributionReceiptRegistry;
use Capell\Core\Support\PackageRegistry\CapellPackageRegistry;
use Capell\Core\Support\Packages\AbstractPackageServiceProvider;
use Capell\Core\Support\PublicRead\PublicReadWithdrawalSteps;
use Capell\Frontend\Contracts\FrontendOutputCacheInvalidator;
use Capell\Frontend\Contracts\RenderedModelTracker;
use Capell\Frontend\Contracts\StaticErrorPageStore;
use Capell\Frontend\Contracts\StaticMaintenancePageStore;
use Capell\Frontend\Support\Routing\FrontendRouteMiddlewareRegistry;
use Capell\HtmlCache\Actions\AssertHtmlCacheInvalidationTopologyAction;
use Capell\HtmlCache\Actions\ClearAllHtmlCacheAction;
use Capell\HtmlCache\Actions\DeliverPrivateRoutePurgesAction;
use Capell\HtmlCache\Actions\EnsureHtmlCachePermissionsAction;
use Capell\HtmlCache\Actions\ExpireOverdueStaleCachedUrlsAction;
use Capell\HtmlCache\Actions\MarkAllCachedUrlsStaleAction;
use Capell\HtmlCache\Actions\MarkCachedUrlStaleAction;
use Capell\HtmlCache\Actions\PlanEditorHtmlCacheConsequencesAction;
use Capell\HtmlCache\Actions\PruneHtmlCacheLockFilesAction;
use Capell\HtmlCache\Actions\PruneHtmlCacheMetadataAction;
use Capell\HtmlCache\Actions\RemoveStoredCopiesAction;
use Capell\HtmlCache\Actions\WithdrawCachedHtmlForOpenedAccessAreasAction;
use Capell\HtmlCache\Bridges\HtmlCacheAdminBridge;
use Capell\HtmlCache\Bridges\SiteDiscovery\HtmlCacheGeneratedOutputCoverageSource;
use Capell\HtmlCache\Console\Commands\ClearHtmlCacheCommand;
use Capell\HtmlCache\Console\Commands\DiagnoseHtmlCacheCommand;
use Capell\HtmlCache\Console\Commands\ProcessStaleHtmlCacheCommand;
use Capell\HtmlCache\Console\Commands\RetirePrivateRoutesCommand;
use Capell\HtmlCache\Console\Commands\StaticSiteCommand;
use Capell\HtmlCache\Console\Commands\VerifyEdgeCachePurgeCommand;
use Capell\HtmlCache\Contracts\CachePurger;
use Capell\HtmlCache\Filament\Extenders\PageCachePageTableExtender;
use Capell\HtmlCache\Filament\Extenders\Site\MaintenanceSiteHeaderActionExtender;
use Capell\HtmlCache\Filament\Pages\MaintenanceCachePage;
use Capell\HtmlCache\Filament\Pages\UncachedPagesPage;
use Capell\HtmlCache\Filament\Settings\Contributors\HtmlCacheDashboardSettingsContributor;
use Capell\HtmlCache\Filament\Widgets\CacheCoverageUrlsFilamentWidget;
use Capell\HtmlCache\Filament\Widgets\HtmlCacheOverviewFilamentWidget;
use Capell\HtmlCache\Filament\Widgets\HtmlCacheStaleQueueFilamentWidget;
use Capell\HtmlCache\Http\Middleware\EnsureModelEventsRegistered;
use Capell\HtmlCache\Http\Middleware\HtmlCacheMiddleware;
use Capell\HtmlCache\Http\Middleware\PreventSessionCookieOnCacheableRequests;
use Capell\HtmlCache\Http\Middleware\StartModelEvents;
use Capell\HtmlCache\Listeners\RemediatePrivateSiteSpecHtmlCache;
use Capell\HtmlCache\Listeners\RemoveCopiesLeftByMaintenance;
use Capell\HtmlCache\Livewire\SiteHealthCacheMap;
use Capell\HtmlCache\Models\CachedModelUrl;
use Capell\HtmlCache\Observers\HtmlCacheModelInvalidationObserver;
use Capell\HtmlCache\Policies\CachedModelUrlPolicy;
use Capell\HtmlCache\PublicRead\HtmlCachePublicReadWithdrawalStep;
use Capell\HtmlCache\Support\AccessGate\ActiveAccessGateAreaResolver;
use Capell\HtmlCache\Support\Admin\HtmlCacheAdminCacheCleaner;
use Capell\HtmlCache\Support\Admin\HtmlCacheSiteHealthReportExtender;
use Capell\HtmlCache\Support\Admin\HtmlCacheSiteHealthWidget;
use Capell\HtmlCache\Support\Admin\HtmlCacheStaticSiteGenerationDispatcher;
use Capell\HtmlCache\Support\Admin\MaintenanceAdminTool;
use Capell\HtmlCache\Support\Admin\PagesAwaitingCacheTile;
use Capell\HtmlCache\Support\Cache\AnonymousSessionPages;
use Capell\HtmlCache\Support\Cache\HtmlCacheFilesystem;
use Capell\HtmlCache\Support\Cache\HtmlCachePathResolver;
use Capell\HtmlCache\Support\Cache\HtmlCachePublicationGuard;
use Capell\HtmlCache\Support\Cache\HtmlCacheStore;
use Capell\HtmlCache\Support\Cache\HtmlCacheWatchedModels;
use Capell\HtmlCache\Support\Cache\HtmlFrontendOutputCacheInvalidator;
use Capell\HtmlCache\Support\Cache\OutdatedStoredPages;
use Capell\HtmlCache\Support\Cache\PageCache;
use Capell\HtmlCache\Support\Cache\Purgers\CloudflareCachePurger;
use Capell\HtmlCache\Support\Cache\Purgers\HttpSurrogateKeyCachePurger;
use Capell\HtmlCache\Support\Cache\Purgers\NullCachePurger;
use Capell\HtmlCache\Support\Cache\RefreshWorkerHeartbeat;
use Capell\HtmlCache\Support\Cache\UnwritableFolder;
use Capell\HtmlCache\Support\Cache\UserSetDuringRequest;
use Capell\HtmlCache\Support\Error\HtmlCacheStaticErrorPageStore;
use Capell\HtmlCache\Support\Extensions\ExtensionCacheSafetyResolver;
use Capell\HtmlCache\Support\HtmlCacheAuthorizationMemo;
use Capell\HtmlCache\Support\Maintenance\HtmlCacheStaticMaintenancePageStore;
use Capell\HtmlCache\Support\ModelServing\ModelEventRegistrar;
use Capell\HtmlCache\Support\ModelServing\RetrievedModelStore;
use Capell\HtmlCache\Support\StaticSite\StaticSiteExtensionRegistry;
use Capell\HtmlCache\Support\StaticSite\StaticSiteRequestObserver;
use Capell\HtmlCache\Support\StoredPagesSwitch;
use Capell\HtmlCache\Support\Telemetry\HtmlCacheHitBuffer;
use Capell\HtmlCache\Support\Upgrade\StoredPagesWaitForMaintenanceUpgradeTask;
use Capell\HtmlCache\Support\Warm\WarmEveryPublicPage;
use Illuminate\Auth\Events\Authenticated;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Events\MaintenanceModeDisabled;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;
use Override;
use RuntimeException;
use Spatie\LaravelPackageTools\Package;

final class HtmlCacheServiceProvider extends AbstractPackageServiceProvider
{
    /**
     * Marks that {@see EnsureHtmlCachePermissionsAction} has already synced
     * this package's permissions, so packageBooted() does not re-run the
     * permission SELECT/firstOrCreate queries and forgetCachedPermissions()
     * cache bust on every single request. Bounded rather than forever so a
     * permission row deleted out-of-band is still self-healed periodically.
     */
    private const string PERMISSIONS_SYNCED_CACHE_KEY = 'capell-html-cache.permissions-synced';

    private const int PERMISSIONS_SYNCED_CACHE_TTL_SECONDS = 3600;

    /** The extension that closes pages to visitors. */
    private const string GATE_PACKAGE = 'capell-app/access-gate';

    public static string $name = 'capell-html-cache';

    public static string $packageName = 'capell-app/html-cache';

    private bool $frontendMiddlewareRegistered = false;

    #[Override]
    public function configurePackage(Package $package): void
    {
        $package
            ->name(self::$name)
            ->hasConfigFile('capell-html-cache')
            ->hasTranslations()
            ->hasViews('capell-html-cache')
            ->hasMigration('2026_05_10_190854_01_create_cached_model_urls_table')
            ->hasMigration('2026_05_14_000001_create_stale_cached_urls_table')
            ->hasMigration('2026_06_07_000001_add_telemetry_to_cached_model_urls_table')
            ->hasMigration('2026_07_18_000001_create_html_cache_generation_runs_table')
            ->hasMigration('2026_10_12_000001_create_html_cache_request_observations_table')
            ->hasMigration('2026_11_02_000001_create_html_cache_model_withdrawals_table')
            ->hasMigration('2026_11_02_000002_create_html_cache_dependency_tracking_epochs_table')
            ->hasMigration('2026_12_30_000010_index_the_columns_html_cache_looks_up');
    }

    #[Override]
    public function registeringPackage(): void
    {
        if (interface_exists(EditorImpactConsequencePlanner::class)) {
            $this->app->tag([PlanEditorHtmlCacheConsequencesAction::class], EditorImpactConsequencePlanner::TAG);
        }

        parent::registeringPackage();

        $this->registerPageCacheDisk();

        $this->app->singleton(HtmlCachePathResolver::class);
        $this->app->singleton(HtmlCacheStore::class);
        $this->app->singleton(HtmlCacheHitBuffer::class);
        $this->app->scoped(OutdatedStoredPages::class);
        $this->app->singleton(CachePurger::class, function (): CachePurger {
            return match (config('capell-html-cache.purge.driver')) {
                'cloudflare' => $this->app->make(CloudflareCachePurger::class),
                'http' => $this->app->make(HttpSurrogateKeyCachePurger::class),
                default => $this->app->make(NullCachePurger::class),
            };
        });
        $this->app->singleton(ActiveAccessGateAreaResolver::class);
        $this->app->scoped(UnwritableFolder::class);
        $this->app->singleton(ExtensionCacheSafetyResolver::class);
        $this->app->singleton(StaticSiteExtensionRegistry::class);
        $this->app->singleton(StaticSiteRequestObserver::class);
        $this->app->tag([StaticSiteRequestObserver::class], Resettable::TAG);
        $this->app->singleton(ModelEventRegistrar::class);
        $this->app->singleton(HtmlCacheModelInvalidationObserver::class);
        $this->app->singleton(HtmlCacheWatchedModels::class);
        $this->app->singleton(AnonymousSessionPages::class);
        $this->app->tag([HtmlCacheModelInvalidationObserver::class], Resettable::TAG);
        // Scoped so one request reuses the guard's table-installed check; the
        // lock bookkeeping that must span instances is static.
        $this->app->scoped(HtmlCachePublicationGuard::class);
        $this->app->scoped(RetrievedModelStore::class, fn (): RetrievedModelStore => new RetrievedModelStore);

        if (! $this->app->bound(FrontendRouteMiddlewareRegistry::class)) {
            $this->app->singleton(FrontendRouteMiddlewareRegistry::class);
        }

        $app = $this->app;

        $this->app->bind(PageCache::class, function () use ($app): PageCache {
            $instance = new PageCache(resolve(Filesystem::class));
            $store = resolve(HtmlCacheStore::class);

            $request = request();
            $domainPath = resolve(HtmlCachePathResolver::class)->rootForRequest($request);
            $cachePath = $store->path($domainPath)
                ?? rtrim($store->root(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $domainPath;
            HtmlCacheFilesystem::assertContainedPath($cachePath, $store->root());

            if (config('capell-html-cache.enabled', false) && ! is_dir($cachePath)) {
                $isMade = @mkdir($cachePath, 0775, true) || is_dir($cachePath);

                if (! $isMade) {
                    // Every page visit comes through here. The visitor still gets the page; only storing it is left out.
                    UnwritableFolder::report(new RuntimeException(sprintf('Unable to create HTML cache directory [%s].', $cachePath)));
                }

                if ($isMade && ! @chmod($cachePath, 0775)) {
                    throw new RuntimeException(sprintf('Unable to make HTML cache directory writable by the deployment group [%s].', $cachePath));
                }
            }

            $instance->setCachePath($cachePath, $store->root());
            $instance->setContainer($app);

            return $instance;
        });

        // Aliases only: a route a site gave one of these keeps resolving while the extension is off,
        // and the middleware then passes the request straight on.
        $this->registerMiddlewareAliases();
    }

    #[Override]
    public function packageBooted(): void
    {
        $this
            ->registerCommands()
            ->registerOptimization();

        // Fail closed at boot: a throw inside bootInstalledRuntime() is swallowed by the
        // installed-runtime lifecycle, which would leave pages cached with no invalidation hooks.
        if ($this->isPackageInstalled()) {
            AssertHtmlCacheInvalidationTopologyAction::run();
        }

        // Not left to bootInstalledRuntime(), which does not run while the database is down: the
        // stored pages are what a visitor still gets then.
        if (! StoredPagesSwitch::extensionIsOff()) {
            $this->registerFrontendMiddleware();
        }

        $enabledAtBoot = config('capell-html-cache.enabled', true) === true;
        $this->app->terminating(static function () use ($enabledAtBoot): void {
            StoredPagesSwitch::tidyUpAfterwards($enabledAtBoot);
        });
    }

    #[Override]
    protected function bootInstalledRuntime(): void
    {
        // registerPageCacheDisk() already ran during registeringPackage()
        // (the Laravel register phase, which always completes before any
        // provider's boot phase runs), so it is intentionally not repeated
        // here.
        $this
            ->registerFrontendMiddleware()
            ->registerCoreReplacements()
            ->registerCoreListeners()
            ->registerMaintenanceStorage()
            ->registerErrorPageStorage()
            ->registerAdminBridge()
            ->registerAdminExtenders()
            ->registerDashboardSettingsContributor()
            ->registerDashboardFilamentWidgets()
            ->registerGeneratedOutputCoverage()
            ->registerModelInvalidationHooks()
            ->registerScheduledInvalidation()
            ->ensurePermissions();

        Gate::policy(CachedModelUrl::class, CachedModelUrlPolicy::class);
    }

    #[Override]
    protected function isPackageInstalled(): bool
    {
        return CapellCore::isPackageInstalled(self::$packageName);
    }

    private static function isShownToVisitors(string $packageName): bool
    {
        $surfaces = resolve(CapellPackageRegistry::class)->get($packageName)->surfaces ?? ['frontend'];

        return $packageName !== self::$packageName && in_array('frontend', $surfaces, true);
    }

    /**
     * An old copy is shown until it is made again. A page that is closed once more must not wait for that: its copy
     * was stored while everybody could read it.
     */
    private static function renewStoredPages(string $packageName): void
    {
        if ($packageName === self::GATE_PACKAGE && CapellCore::isPackageInstalled($packageName)) {
            ClearAllHtmlCacheAction::run();

            return;
        }

        resolve(FrontendOutputCacheInvalidator::class)->invalidateAll();
    }

    private function registerMiddlewareAliases(): self
    {
        Route::aliasMiddleware('frontend.cache', HtmlCacheMiddleware::class);
        Route::aliasMiddleware('frontend.model_events_start', StartModelEvents::class);
        Route::aliasMiddleware('frontend.model_events', EnsureModelEventsRegistered::class);
        Route::aliasMiddleware('frontend.no_session_cookies_on_cache', PreventSessionCookieOnCacheableRequests::class);

        return $this;
    }

    private function registerMaintenanceStorage(): self
    {
        $this->app->singleton(HtmlCacheStaticMaintenancePageStore::class, fn (): HtmlCacheStaticMaintenancePageStore => new HtmlCacheStaticMaintenancePageStore(
            $this->app->make(HtmlCacheStore::class),
            $this->app->make(HtmlCachePublicationGuard::class),
        ));
        $this->app->singleton(
            StaticMaintenancePageStore::class,
            fn (): HtmlCacheStaticMaintenancePageStore => $this->app->make(HtmlCacheStaticMaintenancePageStore::class),
        );

        return $this;
    }

    /** What this package puts in place of Core's own, so it may only happen while the extension is on. */
    private function registerCoreReplacements(): self
    {
        $this->app->singleton(StaticSiteGenerationDispatcher::class, HtmlCacheStaticSiteGenerationDispatcher::class);
        $this->app->singleton(FrontendOutputCacheInvalidator::class, HtmlFrontendOutputCacheInvalidator::class);
        $this->app->scoped(RenderedModelTracker::class, fn (): RenderedModelTracker => $this->app->make(RetrievedModelStore::class));
        // Tagged after Core's homepage warmer, which the frontend provider registers first.
        $this->app->tag([WarmEveryPublicPage::class], RuntimeRefreshWarmer::TAG);
        $this->app->tag([StoredPagesWaitForMaintenanceUpgradeTask::class], StoredPagesWaitForMaintenanceUpgradeTask::TAG);

        return $this;
    }

    private function registerCoreListeners(): self
    {
        Event::listen(ResponseReceived::class, [StaticSiteRequestObserver::class, 'record']);

        if (class_exists(SiteSpecPrivacyRepaired::class)) {
            Event::listen(SiteSpecPrivacyRepaired::class, [RemediatePrivateSiteSpecHtmlCache::class, 'handle']);
        }

        $this->callAfterResolving(PublicReadWithdrawalSteps::class, static function (PublicReadWithdrawalSteps $steps): void {
            $steps->register(HtmlCachePublicReadWithdrawalStep::KEY, static fn () => resolve(HtmlCachePublicReadWithdrawalStep::class)());
        });

        Event::listen(MaintenanceModeDisabled::class, [RemoveCopiesLeftByMaintenance::class, 'handle']);

        // Core sends this once the extension counts as off, so nothing can be stored behind the removal.
        Event::listen(static function (PackageUninstalled $event): void {
            if ($event->package->name === self::$packageName) {
                RemoveStoredCopiesAction::run();
            }
        });

        // An extension can show something on every page, such as a box in the header. One that
        // Composer has already taken away has no manifest left to ask.
        Event::listen(static function (PackageInstalled|PackageUninstalled $event): void {
            if (self::isShownToVisitors($event->package->name)) {
                self::renewStoredPages($event->package->name);
            }
        });

        // Turning one off or on again sends no event of its own. The pages wait until the work is done: before that a
        // visitor or a queue worker could still store one with the extension as it was. One that failed to start is
        // off too. An installation has its own event above.
        Event::listen('eloquent.updated: ' . CapellExtension::class, static function (CapellExtension $extension): void {
            $off = [ExtensionStatusEnum::Disabled, ExtensionStatusEnum::Failed];
            $before = $extension->getOriginal('status');
            $turnedOn = $extension->status === ExtensionStatusEnum::Enabled && in_array($before, $off, true);
            $turnedOff = $before === ExtensionStatusEnum::Enabled && in_array($extension->status, $off, true);
            $name = $extension->composer_name;

            if (($turnedOn || $turnedOff) && self::isShownToVisitors($name)) {
                // The last of one name runs, so the gate has its own: another extension must not take its place.
                $task = $name === self::GATE_PACKAGE ? 'capell-html-cache.gate-switched' : 'capell-html-cache.extension-switched';
                defer(static fn () => self::renewStoredPages($name), $task, always: true);
            }
        });

        return $this;
    }

    private function registerErrorPageStorage(): self
    {
        // With caching switched off no stored page is served, and Core renders the error page instead.
        if (config('capell-html-cache.enabled', true) !== true) {
            return $this;
        }

        $this->app->singleton(HtmlCacheStaticErrorPageStore::class, fn (): HtmlCacheStaticErrorPageStore => new HtmlCacheStaticErrorPageStore(
            $this->app->make(HtmlCacheStore::class),
            $this->app->make(HtmlCachePublicationGuard::class),
        ));
        $this->app->singleton(
            StaticErrorPageStore::class,
            fn (): HtmlCacheStaticErrorPageStore => $this->app->make(HtmlCacheStaticErrorPageStore::class),
        );

        return $this;
    }

    private function registerFrontendMiddleware(): self
    {
        if ($this->frontendMiddlewareRegistered) {
            return $this;
        }

        $this->frontendMiddlewareRegistered = true;

        $this->callAfterResolving(
            FrontendRouteMiddlewareRegistry::class,
            function (FrontendRouteMiddlewareRegistry $registry): void {
                // Record under this provider's own context: whichever package resolves
                // the registry first must not be credited with these middleware.
                $receipts = $this->app->make(ExtensionContributionReceiptRegistry::class);
                $receipts->withContexts(
                    $receipts->providerContexts(self::class),
                    fn (): FrontendRouteMiddlewareRegistry => $this->configureFrontendMiddleware($registry),
                );
            },
        );

        return $this;
    }

    private function configureFrontendMiddleware(FrontendRouteMiddlewareRegistry $registry): FrontendRouteMiddlewareRegistry
    {
        return $registry
            ->insertBefore('web', [
                'frontend.no_session_cookies_on_cache',
            ])
            ->insertAfter('web', [
                'frontend.cache',
                'frontend.model_events_start',
            ])
            ->insertAfter('frontend.anonymous_cacheable_render', [
                'frontend.model_events',
            ]);
    }

    private function registerPageCacheDisk(): self
    {
        $pageCacheDisk = config('filesystems.disks.page_cache');

        if (! is_array($pageCacheDisk) || ! isset($pageCacheDisk['driver'])) {
            config(['filesystems.disks.page_cache' => [
                'driver' => 'local',
                'root' => public_path('page-cache'),
                'throw' => false,
            ]]);
        }

        return $this;
    }

    private function registerAdminBridge(): self
    {
        CapellAdmin::registerAdminBridge(self::$packageName, HtmlCacheAdminBridge::class);
        CapellAdmin::registerExtensionPage(self::$packageName, MaintenanceCachePage::class);
        CapellAdmin::registerExtensionPage(self::$packageName, UncachedPagesPage::class);
        CapellAdmin::bootAdminBridges(self::$packageName);

        return $this;
    }

    private function registerAdminExtenders(): self
    {
        $this->app->bind(PageCachePageTableExtender::class);
        $this->app->bind(HtmlCacheAdminCacheCleaner::class);
        $this->app->scoped(HtmlCacheAuthorizationMemo::class);
        $this->app->bind(HtmlCacheSiteHealthReportExtender::class);
        $this->app->bind(HtmlCacheSiteHealthWidget::class);
        $this->app->bind(MaintenanceAdminTool::class);
        $this->app->bind(MaintenanceSiteHeaderActionExtender::class);

        $this->app->tag(PageCachePageTableExtender::class, PageTableExtender::TAG);
        $this->app->tag(PagesAwaitingCacheTile::class, ListTileExtender::TAG);
        $this->app->tag(HtmlCacheAdminCacheCleaner::class, AdminCacheCleaner::TAG);
        $this->app->tag(HtmlCacheSiteHealthReportExtender::class, SiteHealthReportExtender::TAG);
        $this->app->tag(HtmlCacheSiteHealthWidget::class, SiteHealthWidget::TAG);
        $this->app->tag(MaintenanceAdminTool::class, AdminToolItem::TAG);
        $this->app->tag(MaintenanceSiteHeaderActionExtender::class, SiteHeaderActionExtender::TAG);
        Livewire::component('capell-html-cache.site-health-cache-map', SiteHealthCacheMap::class);

        return $this;
    }

    private function registerDashboardSettingsContributor(): self
    {
        $this->app->tag([HtmlCacheDashboardSettingsContributor::class], DashboardSettingsContributor::TAG);

        return $this;
    }

    private function registerDashboardFilamentWidgets(): self
    {
        CapellAdmin::registerDashboardFilamentWidget(HtmlCacheOverviewFilamentWidget::class, DashboardEnum::Main);
        CapellAdmin::registerDashboardFilamentWidget(CacheCoverageUrlsFilamentWidget::class, DashboardEnum::Main);
        CapellAdmin::registerDashboardFilamentWidget(HtmlCacheStaleQueueFilamentWidget::class, DashboardEnum::Main);

        return $this;
    }

    private function registerGeneratedOutputCoverage(): self
    {
        if (! CapellCore::isPackageAvailable('capell-app/site-discovery')) {
            return $this;
        }

        HtmlCacheGeneratedOutputCoverageSource::register($this->app);

        return $this;
    }

    private function registerModelInvalidationHooks(): self
    {
        $broadRouteModelClasses = [Page::class];

        foreach ($broadRouteModelClasses as $modelClass) {
            $modelClass::created(function (Model $model): mixed {
                $this->clearAllHtmlCache($model);

                return null;
            });
            $modelClass::restored(function (Model $model): mixed {
                // A restored page serves again at URLs whose cached 404 page
                // the model-recorded URL clear cannot reach, so it adds
                // content exactly as a created page does.
                $this->clearAllHtmlCache();

                return null;
            });
            $modelClass::deleted(function (Model $model): mixed {
                // Withdrawal: a stale-marked file stays readable by the web
                // server until the sweep runs, so deletion hard-withdraws the
                // page's URLs and every cached URL that renders it.
                if ($model instanceof Page && $model->isForceDeleting() && $model->getOriginal($model->getDeletedAtColumn()) !== null) {
                    // Its URLs were withdrawn when it was moved to the trash.
                    return null;
                }

                $modelKey = $model->getKey();

                if (! is_numeric($modelKey)) {
                    $this->clearAllHtmlCacheNow();

                    return null;
                }

                resolve(OutdatedStoredPages::class)->withdrawModel($model->getMorphClass(), (int) $modelKey);

                return null;
            });
        }

        PageUrl::created(function (PageUrl $pageUrl): mixed {
            $this->clearPageUrlCache($pageUrl, beingSaved: $pageUrl);

            return null;
        });
        PageUrl::updated(function (PageUrl $pageUrl): mixed {
            if ($this->isTimestampOnlyUpdate($pageUrl)) {
                return null;
            }

            $this->clearPageUrlCache($pageUrl, withdrawal: $pageUrl->wasChanged(['status', 'type', 'url', 'target_url', 'status_code']), beingSaved: $pageUrl);

            if ($pageUrl->wasChanged(['url', 'site_id', 'language_id'])) {
                // The previous address no longer serves this content; its
                // origin copy must go too, not only the new address.
                $this->clearPageUrlCache(
                    (new PageUrl)->newFromBuilder($pageUrl->getRawOriginal()),
                    withdrawal: true,
                    beingSaved: $pageUrl,
                );
            }

            return null;
        });
        PageUrl::deleted(function (PageUrl $pageUrl): mixed {
            $this->clearPageUrlCache($pageUrl, withdrawal: true);

            return null;
        });

        SiteDomain::saved(function (SiteDomain $siteDomain): mixed {
            if (! $siteDomain->wasRecentlyCreated && ! $siteDomain->wasChanged(['scheme', 'domain', 'path', 'site_id', 'language_id'])) {
                return null;
            }

            if ($siteDomain->wasChanged(['scheme', 'domain', 'path', 'site_id', 'language_id'])) {
                resolve(OutdatedStoredPages::class)->clearAll($siteDomain);

                return null;
            }

            $this->clearAllHtmlCache($siteDomain, $this->originalSiteDomainAttributes($siteDomain));

            return null;
        });
        SiteDomain::deleted(function (SiteDomain $siteDomain): mixed {
            $this->clearAllHtmlCacheNow();

            return null;
        });

        Event::listen(Looping::class, [RefreshWorkerHeartbeat::class, 'record']);
        Event::listen('eloquent.created: *', [HtmlCacheModelInvalidationObserver::class, 'createdFromEvent']);
        Event::listen('eloquent.updated: *', [HtmlCacheModelInvalidationObserver::class, 'updatedFromEvent']);
        Event::listen('eloquent.deleted: *', [HtmlCacheModelInvalidationObserver::class, 'deletedFromEvent']);
        // The last thing a save tells: by now every listener has forgotten what it kept of the record.
        Event::listen('eloquent.saved: *', static function (string $event, array $payload): void {
            if (($payload[0] ?? null) instanceof Model) {
                resolve(OutdatedStoredPages::class)->saveIsOver($payload[0]);
            }
        });
        Event::listen(FrontendSurrogateKeysInvalidated::class, function (FrontendSurrogateKeysInvalidated $event): void {
            // The scheduled sweep comes back to a page whose time is up only when it hears that clearing failed.
            $failLoudly = $this->app->runningInConsole();

            // A model leaving public view (a page whose scheduled expiry passed) withdraws
            // only the URLs that render it; its site key would clear every page on the site.
            if ($event->withdrawal instanceof PublicModelWithdrawalData) {
                resolve(OutdatedStoredPages::class)->withdrawModel($event->withdrawal->morphClass, $event->withdrawal->modelKey, $failLoudly);

                return;
            }

            $this->clearSurrogateKeyCache($event->surrogateKeys, $failLoudly);
        });

        return $this;
    }

    private function isTimestampOnlyUpdate(Model $model): bool
    {
        $changedAttributes = array_keys($model->getChanges());

        return $changedAttributes !== []
            && array_diff($changedAttributes, [$model->getUpdatedAtColumn()]) === [];
    }

    /**
     * @param  array<string, mixed>|null  $cachePathSiteDomainAttributes
     */
    private function clearAllHtmlCache(?Model $beingSaved = null, ?array $cachePathSiteDomainAttributes = null): void
    {
        if ($this->usesScheduledInvalidation()) {
            resolve(OutdatedStoredPages::class)->note('all', static fn (): int => MarkAllCachedUrlsStaleAction::run('all_changed', $cachePathSiteDomainAttributes));

            return;
        }

        resolve(OutdatedStoredPages::class)->clearAll($beingSaved);
    }

    private function clearAllHtmlCacheNow(): void
    {
        resolve(OutdatedStoredPages::class)->clearAll();
    }

    /**
     * Creating a URL only adds content, so scheduled mode may stale-mark it.
     * Deleting, disabling or redirecting a URL withdraws it: the origin copy
     * must be removed and in-flight renders fenced, never left to the sweep.
     *
     * @param  PageUrl|null  $beingSaved  the record whose save asks for this, while its listeners are still being told
     */
    private function clearPageUrlCache(PageUrl $pageUrl, bool $withdrawal = false, ?PageUrl $beingSaved = null): void
    {
        $outdated = resolve(OutdatedStoredPages::class);

        if ($withdrawal) {
            // Every stored page that read this address: its copies under another language, and pages that link to it.
            $outdated->clearModel($pageUrl->getMorphClass(), $pageUrl->id, $beingSaved);
        }

        foreach ($this->addressesOf($pageUrl) as $url) {
            if (! $withdrawal && $this->usesScheduledInvalidation()) {
                $outdated->note('url:' . $url, static fn (): int => MarkCachedUrlStaleAction::run($url, 'page_url_changed'));

                continue;
            }

            $outdated->clearUrl($url, $beingSaved);
        }
    }

    /**
     * @param  array<int, string>  $surrogateKeys
     */
    private function clearSurrogateKeyCache(array $surrogateKeys, bool $failLoudly = false): void
    {
        if ($surrogateKeys === []) {
            return;
        }

        resolve(OutdatedStoredPages::class)->clearSurrogateKeys($surrogateKeys, $failLoudly);
    }

    /**
     * Where visitors can open a page URL. A site can have several domains for one language, and a domain that is not
     * tied to http or https keeps a stored copy for each.
     *
     * @return list<string>
     */
    private function addressesOf(PageUrl $pageUrl): array
    {
        $addresses = [];
        $siteDomains = SiteDomain::query()
            ->where('site_id', $pageUrl->site_id)
            ->where('language_id', $pageUrl->language_id)
            ->get();

        foreach ($siteDomains as $siteDomain) {
            $address = (clone $pageUrl)->setRelation('siteDomain', $siteDomain)->fullUrl();
            $addresses[] = $address;

            if (($siteDomain->getAttributes()['scheme'] ?? null) === null) {
                $addresses[] = str_starts_with($address, 'https://')
                    ? 'http://' . substr($address, strlen('https://'))
                    : 'https://' . substr($address, strlen('http://'));
            }
        }

        return array_values(array_unique($addresses));
    }

    private function registerCommands(): self
    {
        if ($this->app->runningInConsole()) {
            RegisterProviderCommandsInCurrentProcessAction::run(function (): void {
                $this->commands([
                    ClearHtmlCacheCommand::class,
                    DiagnoseHtmlCacheCommand::class,
                    ProcessStaleHtmlCacheCommand::class,
                    RetirePrivateRoutesCommand::class,
                    StaticSiteCommand::class,
                    VerifyEdgeCachePurgeCommand::class,
                ]);
            });
        }

        return $this;
    }

    private function ensurePermissions(): self
    {
        // The permission rows are only read once someone is signed in, so the sync waits for
        // the first authenticated user instead of probing the schema while the app boots.
        Event::listen(Authenticated::class, function (): void {
            $this->syncPermissions();
        });

        // A user signed in during the request keeps that render out of the shared copy.
        Event::listen(Authenticated::class, UserSetDuringRequest::record(...));

        return $this;
    }

    private function syncPermissions(): void
    {
        if (Cache::get(self::PERMISSIONS_SYNCED_CACHE_KEY) === true) {
            return;
        }

        $table = config('permission.table_names.permissions', 'permissions');

        if (is_string($table) && resolve(RuntimeSchemaState::class)->hasTable($table)) {
            EnsureHtmlCachePermissionsAction::run();

            Cache::put(self::PERMISSIONS_SYNCED_CACHE_KEY, true, self::PERMISSIONS_SYNCED_CACHE_TTL_SECONDS);
        }
    }

    private function registerScheduledInvalidation(): self
    {
        $frequency = config('capell-html-cache.invalidation.schedule', 'everyFiveMinutes');

        if (! is_string($frequency) || $frequency === '') {
            $frequency = 'everyFiveMinutes';
        }

        $overlapExpiresAfterMinutes = $this->configuredSchedulerOverlapMinutes();

        // Every mode: instant mode stale-marks site-wide output changes too, and only a request
        // would otherwise refresh them, so a quiet page waited for expiry to clear it. Registered
        // before expiry so a run refreshes what it can before maximum-age enforcement clears the rest.
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) use ($frequency, $overlapExpiresAfterMinutes): void {
            $event = $schedule
                ->command('capell:html-cache:process-stale')
                ->withoutOverlapping($overlapExpiresAfterMinutes)
                ->onOneServer();

            match ($frequency) {
                'everyMinute' => $event->everyMinute(),
                'everyTwoMinutes' => $event->everyTwoMinutes(),
                'everyThreeMinutes' => $event->everyThreeMinutes(),
                'everyFourMinutes' => $event->everyFourMinutes(),
                'everyTenMinutes' => $event->everyTenMinutes(),
                'everyFifteenMinutes' => $event->everyFifteenMinutes(),
                'everyThirtyMinutes' => $event->everyThirtyMinutes(),
                'hourly' => $event->hourly(),
                default => $event->everyFiveMinutes(),
            };
        });

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule
                ->call(static fn (): int => ExpireOverdueStaleCachedUrlsAction::run())
                ->name('capell-html-cache:expire-overdue-stale')
                ->everyFiveMinutes()
                ->withoutOverlapping()
                ->onOneServer();

            $schedule
                ->call(static fn (): int => PruneHtmlCacheMetadataAction::run())
                ->name('capell-html-cache:prune-metadata')
                ->hourly()
                ->withoutOverlapping()
                ->onOneServer();

            // Lock files live on each server's own storage, so every server prunes its own.
            $schedule
                ->call(static fn (): int => PruneHtmlCacheLockFilesAction::run())
                ->name('capell-html-cache:prune-lock-files')
                ->daily()
                ->withoutOverlapping();
        });

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            // Purges owed for private application routes are retried here until the provider confirms them.
            $schedule
                ->call(static fn (): array => DeliverPrivateRoutePurgesAction::run())
                ->name('capell-html-cache:deliver-private-route-purges')
                ->everyFiveMinutes()
                ->withoutOverlapping()
                ->onOneServer();

            $schedule
                ->call(static fn (): int => WithdrawCachedHtmlForOpenedAccessAreasAction::run())
                ->name('capell-html-cache:withdraw-opened-access-areas')
                ->everyMinute()
                ->withoutOverlapping()
                ->onOneServer();
        });

        return $this;
    }

    private function configuredSchedulerOverlapMinutes(): int
    {
        $configuredTimeout = config('capell-html-cache.invalidation.processing_timeout_minutes', 15);
        $processingTimeout = is_int($configuredTimeout) ? $configuredTimeout : 15;

        return max(10, $processingTimeout + 5);
    }

    private function usesScheduledInvalidation(): bool
    {
        return config('capell-html-cache.invalidation.mode', 'instant') === 'scheduled';
    }

    /**
     * @return array<string, mixed>|null
     */
    private function originalSiteDomainAttributes(SiteDomain $siteDomain): ?array
    {
        if (! $siteDomain->wasChanged(['scheme', 'domain', 'path'])) {
            return null;
        }

        return [
            'id' => $siteDomain->getKey(),
            'site_id' => $siteDomain->getOriginal('site_id'),
            'language_id' => $siteDomain->getOriginal('language_id'),
            'scheme' => $siteDomain->getOriginal('scheme'),
            'domain' => $siteDomain->getOriginal('domain'),
            'path' => $siteDomain->getOriginal('path'),
            'status' => $siteDomain->getOriginal('status'),
        ];
    }

    private function registerOptimization(): self
    {
        $this->optimizes(clear: ClearHtmlCacheCommand::class, key: 'html-page-cache');

        return $this;
    }
}
