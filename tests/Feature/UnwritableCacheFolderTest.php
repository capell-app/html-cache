<?php

declare(strict_types=1);

use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\HtmlCache\Http\Middleware\HtmlCacheMiddleware;
use Capell\HtmlCache\Tests\HtmlCacheTestCase;
use Capell\Tests\Support\Concerns\UsesIsolatedMigrationDatabase;
use Illuminate\Contracts\Routing\ResponseFactory;
use Illuminate\Http\Response;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;

uses(HtmlCacheTestCase::class, UsesIsolatedMigrationDatabase::class);

beforeEach(function (): void {
    $this->folder = sys_get_temp_dir() . '/capell-unwritable-' . bin2hex(random_bytes(6));
    File::ensureDirectoryExists($this->folder . '/pages');
    File::ensureDirectoryExists($this->folder . '/locks');
    File::ensureDirectoryExists($this->folder . '/cache');

    config()->set([
        'capell-html-cache.enabled' => true,
        'capell-html-cache.write_enabled' => true,
        'capell-html-cache.deployment.publication_lock_path' => $this->folder . '/locks/publication.lock',
        'filesystems.disks.page_cache' => ['driver' => 'local', 'root' => $this->folder . '/pages', 'throw' => true],
        'cache.default' => 'file',
        'cache.stores.file' => ['driver' => 'file', 'path' => $this->folder . '/cache', 'lock_path' => $this->folder . '/cache'],
    ]);
    Storage::forgetDisk('page_cache');
    Cache::forgetDriver('file');
    SiteDomain::factory()->create(['scheme' => 'https', 'domain' => 'example.test', 'path' => null]);
    Route::get('/plain', static fn (): ResponseFactory|Response => response('<html><body>Plain page</body></html>'))->middleware(HtmlCacheMiddleware::class);

    $this->lines = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event): void {
        $this->lines[] = $event->level . ': ' . $event->message;
    });
});

afterEach(function (): void {
    foreach (['', '/pages', '/locks', '/cache'] as $folder) {
        chmod($this->folder . $folder, 0755);
    }

    File::deleteDirectory($this->folder);
});

it('stores the page while its folders can be written', function (): void {
    $this->get('https://example.test/plain')->assertOk()->assertHeader('X-Frontend-Cache', 'MISS');

    expect(File::allFiles($this->folder . '/pages'))->not->toBeEmpty()->and($this->lines)->toBe([]);
});

it('sends the page without storing it when a folder cannot be written', function (array $folders, int $status): void {
    Route::get('/plain', static fn (): ResponseFactory|Response => response('<html><body>Plain page</body></html>', $status, $status === 200 ? [] : ['Cache-Control' => 'no-store']))->middleware(HtmlCacheMiddleware::class);

    foreach ($folders as $folder) {
        chmod($this->folder . $folder, 0555);
    }

    if (is_writable($this->folder . $folders[0])) {
        $this->markTestSkipped('This user may write everywhere.');
    }

    $this->get('https://example.test/plain')->assertStatus($status)->assertSee('Plain page');

    expect(File::allFiles($this->folder . '/pages'))->toBe([])
        ->and(implode("\n", $this->lines))->toStartWith('warning: ')->toContain('cannot be written')
        ->and(count($this->lines))->toBe(1);
})->with([
    'stored pages' => [['/pages']],
    'locks' => [['/locks']],
    'the cache of the application' => [['/cache']],
    'all of them' => [['/pages', '/locks', '/cache']],
])->with([200, 404]);

it('sends the page to a visitor with a session and to a real page of the site as well', function (string $folder): void {
    $site = Site::factory()->withTranslations(siteDomainData: ['domain' => 'real.test', 'scheme' => 'https', 'path' => null, 'default' => true])->create();
    Page::factory()->site($site)->published()->withTranslations(slug: 'opening-hours')->create(['name' => 'Opening hours']);
    chmod($this->folder . $folder, 0555);

    if (is_writable($this->folder . $folder)) {
        $this->markTestSkipped('This user may write everywhere.');
    }

    $this->get('https://real.test/opening-hours')->assertOk();
    $this->withCookie(config()->string('session.cookie'), 'a-session')->get('https://real.test/opening-hours')->assertOk();

    expect(File::allFiles($this->folder . '/pages'))->toBe([]);
})->with(['/pages', '/locks']);
