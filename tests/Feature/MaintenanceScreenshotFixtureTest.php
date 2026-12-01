<?php

declare(strict_types=1);

use Capell\HtmlCache\Tests\HtmlCacheTestCase;
use Capell\Tests\Support\ScreenshotManifest;
use Illuminate\View\Factory;

uses(HtmlCacheTestCase::class);

beforeEach(function (): void {
    $this->previousScreenshotEnvironment = [
        'CAPELL_SCREENSHOT_FIXTURE' => getenv('CAPELL_SCREENSHOT_FIXTURE'),
        'CAPELL_SCREENSHOT_APP_PATH' => getenv('CAPELL_SCREENSHOT_APP_PATH'),
    ];
    putenv('CAPELL_SCREENSHOT_FIXTURE=record-state');
    putenv('CAPELL_SCREENSHOT_APP_PATH=' . base_path());
    require __DIR__ . '/../../workbench/routes/screenshot-fixtures.php';
});

afterEach(function (): void {
    foreach ($this->previousScreenshotEnvironment as $key => $value) {
        putenv($value === false ? $key : $key . '=' . $value);
    }
});

it('serves the real maintenance template separately from the cached public homepage', function (): void {
    $entry = ScreenshotManifest::entry(__DIR__ . '/../../docs/screenshots.json', 'html-cache-maintenance-page');
    expect($entry['url'])->toBe('/screenshot-fixtures/html-cache/maintenance');
    $response = $this->get('/screenshot-fixtures/html-cache/maintenance')->assertStatus(503);
    $views = app(Factory::class);
    $template = $views->getFinder()->find('errors::503');
    $response->assertContent($views->file($template)->render())
        ->assertDontSee('wire:id', false)
        ->assertDontSee('data-capell-authoring', false);
});

it('refuses the maintenance fixture in a selected application that is not disposable', function (): void {
    // The route once checked only the environment, so it served any local checkout, such as one on a real database.
    $application = sys_get_temp_dir() . '/capell-not-disposable-' . bin2hex(random_bytes(6));
    mkdir($application, 0700);
    $basePath = base_path();
    putenv('CAPELL_SCREENSHOT_APP_PATH=' . $application);
    app()->setBasePath((string) realpath($application));

    try {
        expect(app()->environment())->toBe('testing');
        $this->get('/screenshot-fixtures/html-cache/maintenance')->assertForbidden();
    } finally {
        app()->setBasePath($basePath);
        rmdir($application);
    }
});
