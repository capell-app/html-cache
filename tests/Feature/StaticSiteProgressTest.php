<?php

declare(strict_types=1);

use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\HtmlCache\Support\StaticSite\StaticSiteExtensionRegistry;
use Capell\HtmlCache\Support\StaticSite\StaticSiteGenerator;
use Capell\HtmlCache\Tests\HtmlCacheTestCase;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Console\Output\BufferedOutput;

uses(HtmlCacheTestCase::class);

/** A site with one public domain and $pages generated pages. */
function staticProgressSite(int $pages): Site
{
    return Model::withoutEvents(function () use ($pages): Site {
        $english = Language::factory()->english(isDefault: true)->createOne();
        $site = Site::factory()->createOne();
        SiteDomain::factory()->site($site)->language($english)->createOne(['scheme' => 'https', 'domain' => '8.8.8.8', 'path' => null, 'port' => null, 'status' => true]);

        for ($index = 1; $index <= $pages; $index++) {
            $page = Page::factory()->site($site)->withTranslations($english)->createOne(['visible_from' => now()->subDay(), 'visible_until' => null]);
            PageUrl::factory()->page($page)->site($site)->language($english)->createOne(['url' => '/page-' . $index]);
        }

        return $site;
    });
}

it('prints one progress line every 50 pages, with the count, the total and the time taken', function (): void {
    $site = staticProgressSite(120);
    app()->instance(StaticSiteExtensionRegistry::class, new StaticSiteExtensionRegistry);
    config(['capell-html-cache.static_generation.internal_requests' => false]);
    Http::fake(fn () => Http::response('ok', 200));

    $lines = [];
    (new StaticSiteGenerator($site))->process(progress: function (string $line) use (&$lines): void {
        $lines[] = $line;
    });

    expect($lines)->toHaveCount(2)
        ->and($lines[0])->toMatch('/^8\.8\.8\.8: 50 of 120 pages, \d+s elapsed$/')
        ->and($lines[1])->toMatch('/^8\.8\.8\.8: 100 of 120 pages, \d+s elapsed$/');
});

it('prints no progress lines for a run shorter than one interval', function (): void {
    $site = staticProgressSite(3);
    app()->instance(StaticSiteExtensionRegistry::class, new StaticSiteExtensionRegistry);
    config(['capell-html-cache.static_generation.internal_requests' => false]);
    Http::fake(fn () => Http::response('ok', 200));

    $lines = [];
    (new StaticSiteGenerator($site))->process(progress: function (string $line) use (&$lines): void {
        $lines[] = $line;
    });

    expect($lines)->toBe([]);
});

it('keeps each progress line on its own line when capell:static-site writes to buffered, undecorated output', function (): void {
    $site = staticProgressSite(120);
    app()->instance(StaticSiteExtensionRegistry::class, new StaticSiteExtensionRegistry);
    config(['capell-html-cache.static_generation.internal_requests' => false]);
    Http::fake(fn () => Http::response('ok', 200));

    $output = new BufferedOutput;
    $exit = Artisan::call('capell:static-site', ['--site' => $site->getKey()], $output);
    $text = $output->fetch();

    // The bar redraws at each 10% with no trailing newline; a progress line glued to that redraw would not start a line.
    preg_match_all('/^8\.8\.8\.8: (\d+) of 120 pages, \d+s elapsed$/m', $text, $matches);

    expect($exit)->toBe(0)
        ->and($matches[1])->toBe(['50', '100']);
});
