<?php

declare(strict_types=1);

namespace Capell\HtmlCache\Tests;

use Aimeos\Nestedset\NestedSetServiceProvider;
use BladeUI\Heroicons\BladeHeroiconsServiceProvider;
use BladeUI\Icons\BladeIconsServiceProvider;
use Capell\Admin\Providers\AdminServiceProvider as CapellAdminServiceProvider;
use Capell\Admin\Providers\Filament\AdminPanelProvider;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Macros\BlueprintMacros;
use Capell\Core\Models\Media;
use Capell\DiscoveryFoundation\Providers\DiscoveryFoundationServiceProvider;
use Capell\Frontend\Providers\FrontendServiceProvider;
use Capell\HtmlCache\Providers\HtmlCacheServiceProvider;
use Capell\HtmlCache\Support\Cache\HtmlCachePublicationGuard;
use Capell\Tests\AbstractTestCase;
use Filament\Actions\ActionsServiceProvider;
use Filament\FilamentServiceProvider;
use Filament\Forms\FormsServiceProvider;
use Filament\Schemas\SchemasServiceProvider;
use Filament\Support\SupportServiceProvider;
use Filament\Tables\TablesServiceProvider;
use Filament\Widgets\WidgetsServiceProvider;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Livewire\LivewireServiceProvider;
use MichalOravec\PaginateRoute\PaginateRouteServiceProvider;
use Override;

abstract class HtmlCacheTestCase extends AbstractTestCase
{
    protected function beginCacheRender(Request $request): Request
    {
        resolve(HtmlCachePublicationGuard::class)->capture($request);

        return $request;
    }

    protected function getPackageServiceName(): string
    {
        return 'capell-html-cache';
    }

    /**
     * @return array<int, class-string>
     */
    #[Override]
    protected function getPackageProviders(mixed $app): array
    {
        return [
            ...parent::getPackageProviders($app),
            BladeIconsServiceProvider::class,
            BladeHeroiconsServiceProvider::class,
            CapellAdminServiceProvider::class,
            ActionsServiceProvider::class,
            FilamentServiceProvider::class,
            FormsServiceProvider::class,
            SchemasServiceProvider::class,
            SupportServiceProvider::class,
            TablesServiceProvider::class,
            WidgetsServiceProvider::class,
            AdminPanelProvider::class,
            FrontendServiceProvider::class,
            DiscoveryFoundationServiceProvider::class,
            PaginateRouteServiceProvider::class,
            LivewireServiceProvider::class,
            HtmlCacheServiceProvider::class,
        ];
    }

    #[Override]
    protected function getEnvironmentSetUp(mixed $app): void
    {
        parent::getEnvironmentSetUp($app);

        Blueprint::mixin(new BlueprintMacros);
        new NestedSetServiceProvider($app)->register();
        config(['activitylog.enabled' => false]);
        // The shared phpunit.xml switches caching off for every package. This one starts as a site does, with it
        // on, because a site that starts with it off stores no pages and has the stored ones removed.
        config(['capell-html-cache.enabled' => true]);
        config(['media-library.media_model' => Media::class]);

        CapellCore::registerPackage(
            HtmlCacheServiceProvider::$packageName,
            path: realpath(__DIR__ . '/../') ?: null,
        );
        CapellCore::forcePackageInstalled(CapellAdminServiceProvider::$packageName);
        CapellCore::forcePackageInstalled(FrontendServiceProvider::$packageName);
        CapellCore::forcePackageInstalled(DiscoveryFoundationServiceProvider::$packageName);
        CapellCore::forcePackageInstalled(HtmlCacheServiceProvider::$packageName);
    }
}
