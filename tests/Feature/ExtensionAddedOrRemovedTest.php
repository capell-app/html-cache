<?php

declare(strict_types=1);

use Capell\Core\Data\PackageData;
use Capell\Core\Enums\ExtensionStatusEnum;
use Capell\Core\Enums\PackageTypeEnum;
use Capell\Core\Events\PackageInstalled;
use Capell\Core\Events\PackageUninstalled;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\CapellExtension;
use Capell\Core\Models\SiteDomain;
use Capell\Frontend\Contracts\FrontendOutputCacheInvalidator;
use Capell\HtmlCache\Support\Cache\HtmlCachePathResolver;
use Capell\HtmlCache\Tests\HtmlCacheTestCase;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

uses(HtmlCacheTestCase::class);

it('refreshes the stored pages once when an extension that shows something to visitors is added or removed', function (string $event, string $name, int $refreshes): void {
    $this->mock(FrontendOutputCacheInvalidator::class)->shouldReceive('invalidateAll')->times($refreshes);

    Event::dispatch(new $event(new PackageData(name: $name, type: PackageTypeEnum::Package)));
})->with([PackageInstalled::class, PackageUninstalled::class])->with([
    'shown to visitors' => ['capell-app/search', 1],
    'admin only' => ['capell-app/mail-log', 0],
    // Composer took its files away first, so nothing says what it showed.
    'no longer on disk' => ['capell-app/taken-away', 1],
]);

it('refreshes the stored pages when an extension that shows something to visitors is turned off or on', function (string $name, int $refreshes): void {
    CapellExtension::query()->create(['composer_name' => $name, 'name' => 'Extension', 'status' => ExtensionStatusEnum::Enabled]);
    $refreshed = 0;
    $this->mock(FrontendOutputCacheInvalidator::class)->shouldReceive('invalidateAll')->andReturnUsing(static function () use (&$refreshed): void {
        $refreshed++;
    });
    $deferred = resolve(DeferredCallbackCollection::class);
    $deferred->invoke();

    CapellCore::markPackageDisabled($name);
    // Not before the work is done: a visitor could still store a page with the extension on.
    expect($refreshed)->toBe(0);
    $deferred->invoke();
    expect($refreshed)->toBe($refreshes);

    CapellCore::markPackageInstalled($name);
    $deferred->invoke();
    expect($refreshed)->toBe($refreshes * 2);

    CapellExtension::query()->where('composer_name', $name)->sole()->update(['description' => 'Other words']);
    $deferred->invoke();
    expect($refreshed)->toBe($refreshes * 2);
})->with([
    'shown to visitors' => ['capell-app/search', 1],
    'admin only' => ['capell-app/mail-log', 0],
]);

it('refreshes the stored pages when an extension that failed to start is turned on again, and leaves an installation to its own event', function (): void {
    $extension = CapellExtension::query()->create(['composer_name' => 'capell-app/search', 'name' => 'Extension', 'status' => ExtensionStatusEnum::Failed]);
    $refreshed = 0;
    $this->mock(FrontendOutputCacheInvalidator::class)->shouldReceive('invalidateAll')->andReturnUsing(static function () use (&$refreshed): void {
        $refreshed++;
    });
    $deferred = resolve(DeferredCallbackCollection::class);
    $deferred->invoke();

    CapellCore::markPackageInstalled('capell-app/search');
    $deferred->invoke();
    expect($refreshed)->toBe(1);

    $extension->refresh()->updateQuietly(['status' => ExtensionStatusEnum::Disabled]);
    CapellCore::markPackageInstalling('capell-app/search');
    CapellCore::markPackageInstalled('capell-app/search');
    $deferred->invoke();
    expect($refreshed)->toBe(1);
});

it('removes the stored pages at once when the extension that closes pages is turned on again', function (): void {
    Storage::fake('page_cache');
    Queue::fake();
    CapellExtension::query()->create(['composer_name' => 'capell-app/access-gate', 'name' => 'Access Gate', 'status' => ExtensionStatusEnum::Disabled]);
    CapellExtension::query()->create(['composer_name' => 'capell-app/search', 'name' => 'Search', 'status' => ExtensionStatusEnum::Disabled]);
    // The ordinary way may keep an old copy until it is made again.
    $this->mock(FrontendOutputCacheInvalidator::class)->shouldReceive('invalidateAll')->once();
    $deferred = resolve(DeferredCallbackCollection::class);
    $deferred->invoke();
    $domain = SiteDomain::factory()->create(['scheme' => 'https', 'domain' => 'example.test', 'path' => null]);
    $path = resolve(HtmlCachePathResolver::class)->pathForUrl('/members', $domain);
    Storage::disk('page_cache')->put($path, 'Stored while everybody could read it');

    CapellCore::markPackageInstalled('capell-app/access-gate');
    CapellCore::markPackageInstalled('capell-app/search');
    $deferred->invoke();

    expect(Storage::disk('page_cache')->exists($path))->toBeFalse();
});
