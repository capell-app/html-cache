<?php

declare(strict_types=1);

use Capell\Core\Data\PackageData;
use Capell\Core\Enums\PackageTypeEnum;
use Capell\Core\Events\PackageUninstalled;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Support\Security\LockdownStaticCacheSwitcher;
use Capell\HtmlCache\Actions\InstallHtmlCachePackageAction;
use Capell\HtmlCache\Actions\RemoveLeftoverStoredCopiesAction;
use Capell\HtmlCache\Contracts\CachePurger;
use Capell\HtmlCache\Data\EdgeCachePurgeData;
use Capell\HtmlCache\Http\Middleware\HtmlCacheMiddleware;
use Capell\HtmlCache\Models\CachedModelUrl;
use Capell\HtmlCache\Providers\HtmlCacheServiceProvider;
use Capell\HtmlCache\Support\StoredPagesSwitch;
use Capell\HtmlCache\Tests\HtmlCacheTestCase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

uses(HtmlCacheTestCase::class);

beforeEach(function (): void {
    Storage::fake('page_cache');
    Queue::fake();
    Cache::clear();
    config()->set('capell-html-cache.enabled', true);
    config()->set('capell-html-cache.write_enabled', true);
    config()->set('capell-html-cache.request_coalescing.enabled', false);
    SiteDomain::factory()->create(['scheme' => 'https', 'domain' => 'example.test', 'path' => null]);
});

afterEach(function (): void {
    foreach (File::glob(dirname(Storage::disk('page_cache')->path('')) . '/page_cache.capell-live-*') as $directory) {
        File::deleteDirectory($directory);
    }
});

function visitStoredPage(string $origin, string $url = 'https://example.test/offer'): Response
{
    $request = Request::create($url);
    app()->instance('request', $request);

    return resolve(HtmlCacheMiddleware::class)->handle(
        $request,
        static fn (): Response => response($origin, 200, ['Content-Type' => 'text/html', 'Cache-Control' => 'no-cache, private']),
    );
}

/** @return list<string> */
function putEveryKindOfStoredCopy(): array
{
    $files = [
        'https.example.test/offer.html',
        'https.example.test/offer.html.fragments.json',
        'https.example.test/missing.404.html',
        '~port-8443/https.example.test/offer.html',
        'error/https.example.test/404/index.html',
        'maintenance/https.example.test/index.html',
    ];

    foreach ($files as $file) {
        Storage::disk('page_cache')->put($file, 'old copy');
    }

    return $files;
}

function turnHtmlCacheOff(): void
{
    CapellCore::markPackageUninstalled(HtmlCacheServiceProvider::$packageName);
}

function edgePurgeThat(bool $succeeds): CachePurger
{
    $purger = Mockery::mock(CachePurger::class);
    $expectation = $purger->shouldReceive('purge')->once()->withArgs(static fn (EdgeCachePurgeData $purge): bool => $purge->purgeAll);
    $succeeds ? $expectation->andReturnTrue() : $expectation->andThrow(new RuntimeException('The CDN answered 500.'));
    app()->instance(CachePurger::class, $purger);

    return $purger;
}

it('neither serves nor stores a page once the extension is off', function (string $state): void {
    expect(visitStoredPage('<main>Before</main>')->headers->get('X-Frontend-Cache'))->toBe('MISS')
        ->and(visitStoredPage('<main>unused</main>')->getContent())->toBe('<main>Before</main>');

    match ($state) {
        'uninstalled' => turnHtmlCacheOff(),
        'disabled' => CapellCore::markPackageDisabled(HtmlCacheServiceProvider::$packageName),
        default => CapellCore::markPackageFailed(HtmlCacheServiceProvider::$packageName, 'broken'),
    };

    $changed = visitStoredPage('<main>After</main>');
    $other = visitStoredPage('<main>Other</main>', 'https://example.test/other');

    expect($changed->getContent())->toBe('<main>After</main>')
        ->and($changed->headers->has('X-Frontend-Cache'))->toBeFalse()
        // The response is the application's own, with nothing added that a CDN would store it by.
        ->and($changed->headers->get('Cache-Control'))->toContain('private')->not->toContain('s-maxage')
        ->and($other->getContent())->toBe('<main>Other</main>')
        ->and(Storage::disk('page_cache')->exists('https.example.test/other.html'))->toBeFalse();
})->with(['uninstalled', 'disabled', 'failed']);

it('still serves a stored page when the database cannot say whether the extension is on', function (): void {
    visitStoredPage('<main>Before</main>');
    CapellCore::forcePackageInstalled(HtmlCacheServiceProvider::$packageName, false);
    CapellCore::shouldReceive('isPackageInstalled')->andReturnFalse();
    CapellCore::shouldReceive('getExtensionRecordsReadFailure')->andReturn(new RuntimeException('Connection refused'));

    expect(visitStoredPage('<main>unused</main>')->getContent())->toBe('<main>Before</main>');

    RemoveLeftoverStoredCopiesAction::run();

    expect(Storage::disk('page_cache')->exists('https.example.test/offer.html'))->toBeTrue();
});

it('removes every stored copy and purges the CDN when Core says the extension was uninstalled', function (): void {
    $files = putEveryKindOfStoredCopy();
    Storage::disk('page_cache')->put('.gitignore', '*');
    Storage::disk('page_cache')->put('somebody-elses/file.html', 'not ours');
    $domain = SiteDomain::query()->firstOrFail();
    CachedModelUrl::query()->create([
        'url' => 'https://example.test/offer',
        'url_hash' => CachedModelUrl::hashUrl('https://example.test/offer'),
        'path' => '/offer',
        'site_id' => $domain->site_id,
        'site_domain_id' => $domain->getKey(),
        'language_id' => $domain->language_id,
        'cacheable_type' => 'site',
        'cacheable_id' => $domain->site_id,
        'cached_at' => now(),
        'last_seen_at' => now(),
    ]);
    edgePurgeThat(succeeds: true);

    turnHtmlCacheOff();
    Event::dispatch(new PackageUninstalled(CapellCore::getPackage(HtmlCacheServiceProvider::$packageName)));

    foreach ($files as $file) {
        expect(Storage::disk('page_cache')->exists($file))->toBeFalse($file . ' is still there');
    }

    expect(Storage::disk('page_cache')->allFiles())->toBe(['.gitignore', 'somebody-elses/file.html'])
        ->and(CachedModelUrl::query()->count())->toBe(0);
});

it('keeps the stored pages when an extension that shows visitors nothing is uninstalled', function (): void {
    putEveryKindOfStoredCopy();

    Event::dispatch(new PackageUninstalled(new PackageData(name: 'capell-app/mail-log', type: PackageTypeEnum::Package)));

    expect(Storage::disk('page_cache')->exists('https.example.test/offer.html'))->toBeTrue();
});

it('says plainly what is left when a removal fails, and still serves nothing from it', function (): void {
    visitStoredPage('<main>Before</main>');
    $folder = Storage::disk('page_cache')->path('https.example.test');
    edgePurgeThat(succeeds: false);
    turnHtmlCacheOff();
    chmod($folder, 0555);

    try {
        $said = '';

        try {
            Event::dispatch(new PackageUninstalled(CapellCore::getPackage(HtmlCacheServiceProvider::$packageName)));
        } catch (RuntimeException $exception) {
            $said = $exception->getMessage();
        }

        expect($said)
            ->toContain('may still show visitors an old page')
            ->toContain($folder)
            ->toContain('The CDN could not be purged: The CDN answered 500.')
            ->toContain('php artisan capell:html-cache:clear')
            ->and(visitStoredPage('<main>After</main>')->getContent())->toBe('<main>After</main>');
    } finally {
        chmod($folder, 0775);
    }

    edgePurgeThat(succeeds: true);
    $this->artisan('capell:html-cache:clear')->expectsOutputToContain('Its stored pages and error pages have been removed')->assertSuccessful();
    expect(Storage::disk('page_cache')->directories())->toBe([]);
});

it('removes copies it finds after a request, however the extension came to be off', function (): void {
    putEveryKindOfStoredCopy();
    CapellCore::markPackageDisabled(HtmlCacheServiceProvider::$packageName);

    app()->terminate();

    expect(Storage::disk('page_cache')->allFiles())->toBe([]);
});

it('leaves stored copies alone after a request while the extension is on', function (): void {
    $files = putEveryKindOfStoredCopy();

    RemoveLeftoverStoredCopiesAction::run(enabledAtBoot: true);

    expect(Storage::disk('page_cache')->allFiles())->toHaveCount(count($files));
});

it('removes pages and error pages when caching is switched off, but not the maintenance page the extension still renews', function (): void {
    putEveryKindOfStoredCopy();
    config()->set('capell-html-cache.enabled', false);

    RemoveLeftoverStoredCopiesAction::run(enabledAtBoot: false);

    expect(Storage::disk('page_cache')->allFiles())->toBe(['maintenance/https.example.test/index.html']);
});

it('leaves stored copies alone when the setting is off only for one render', function (bool $enabledAtBoot, bool $enabledNow): void {
    $files = putEveryKindOfStoredCopy();
    config()->set('capell-html-cache.enabled', $enabledNow);

    RemoveLeftoverStoredCopiesAction::run(enabledAtBoot: $enabledAtBoot);

    expect(Storage::disk('page_cache')->allFiles())->toHaveCount(count($files));
})->with(['the diagnose command switches it off' => [true, false], 'switched on since' => [false, true]]);

it('reports a removal that fails after a request once a minute, not on every request', function (): void {
    putEveryKindOfStoredCopy();
    turnHtmlCacheOff();
    $folder = Storage::disk('page_cache')->path('https.example.test');
    chmod($folder, 0555);
    Exceptions::fake();

    try {
        RemoveLeftoverStoredCopiesAction::run();
        RemoveLeftoverStoredCopiesAction::run();
        Exceptions::assertReportedCount(1);

        $this->travel(61)->seconds();
        RemoveLeftoverStoredCopiesAction::run();
        Exceptions::assertReportedCount(2);
    } finally {
        chmod($folder, 0775);
    }
});

it('does not wait out that minute once a removal has succeeded', function (): void {
    putEveryKindOfStoredCopy();
    turnHtmlCacheOff();
    $folder = Storage::disk('page_cache')->path('https.example.test');
    chmod($folder, 0555);
    Exceptions::fake();

    try {
        RemoveLeftoverStoredCopiesAction::run();
    } finally {
        chmod($folder, 0775);
    }

    $this->artisan('capell:html-cache:clear')->assertSuccessful();
    putEveryKindOfStoredCopy();
    RemoveLeftoverStoredCopiesAction::run();

    expect(Storage::disk('page_cache')->allFiles())->toBe([]);
});

it('removes the live copies a lockdown moved aside, and leaves the lockdown page alone', function (): void {
    putEveryKindOfStoredCopy();
    config()->set('filesystems.disks.page_cache.root', Storage::disk('page_cache')->path(''));
    $switcher = resolve(LockdownStaticCacheSwitcher::class);
    config()->set('filesystems.disks.page_cache.root', rtrim(Storage::disk('page_cache')->path(''), '/'));
    $state = $switcher->activate();
    expect($state['preserved_root'])->toBeDirectory();

    turnHtmlCacheOff();
    Event::dispatch(new PackageUninstalled(CapellCore::getPackage(HtmlCacheServiceProvider::$packageName)));

    expect($state['preserved_root'])->not->toBeDirectory()
        ->and(Storage::disk('page_cache')->get('https.example.test/offer.html'))->toContain('temporarily unavailable');

    $switcher->deactivate(['static_cache' => $state]);
    expect(Storage::disk('page_cache')->exists('https.example.test/offer.html'))->toBeFalse();
});

it('starts empty when it is turned on again', function (): void {
    putEveryKindOfStoredCopy();
    edgePurgeThat(succeeds: true);
    $package = CapellCore::getPackage(HtmlCacheServiceProvider::$packageName);

    expect($package->getInstallAction())->toBe(InstallHtmlCachePackageAction::class);
    InstallHtmlCachePackageAction::run($package);

    expect(Storage::disk('page_cache')->allFiles())->toBe([]);
});

it('notes the directories the web server reads, so Core can delete them when Composer removes the extension', function (): void {
    $note = storage_path('framework/capell-public-files/html-cache.json');
    File::delete($note);

    visitStoredPage('<main>Stored</main>');

    // Core reads this shape (DeletePublicFilesOfRemovedPackagesAction); change both together.
    expect(File::json($note))->toBe([
        'package' => 'capell-app/html-cache',
        'root' => realpath(Storage::disk('page_cache')->path('')),
        'directories' => ['http.*', 'https.*', '~port-*', 'error', 'maintenance'],
    ]);

    foreach (putEveryKindOfStoredCopy() as $file) {
        expect(array_any(File::json($note)['directories'], static fn (string $name): bool => fnmatch($name, explode('/', $file)[0])))->toBeTrue($file . ' is not in the note');
    }
});

it('refuses to store pages from the command line while the extension is off', function (): void {
    turnHtmlCacheOff();

    $this->artisan('capell:static-site')->expectsOutputToContain('HTML Cache is off, so it stores no pages')->assertFailed();
    $this->artisan('capell:html-cache:process-stale')->expectsOutputToContain('HTML Cache is off, so it stores no pages')->assertSuccessful();
    expect(Storage::disk('page_cache')->allFiles())->toBe([]);
});

it('ends a command quietly that removed the package from disk', function (): void {
    // Bug caught: removing Blog took this package along and ended in "Class RemoveLeftoverStoredCopiesAction not found".
    $files = putEveryKindOfStoredCopy();
    CapellCore::markPackageDisabled(HtmlCacheServiceProvider::$packageName);

    StoredPagesSwitch::tidyUpAfterwards(enabledAtBoot: true, packageFile: '/removed/by/composer/StoredPagesSwitch.php');

    expect(Storage::disk('page_cache')->allFiles())->toHaveCount(count($files));
});
