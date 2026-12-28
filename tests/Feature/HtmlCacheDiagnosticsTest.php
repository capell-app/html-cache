<?php

declare(strict_types=1);

use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\HtmlCache\Actions\BuildCachedModelUrlDiagnosticsAction;
use Capell\HtmlCache\Actions\BuildHtmlCachePublicOutputSafetyDiagnosticsAction;
use Capell\HtmlCache\Actions\EnsureHtmlCachePermissionsAction;
use Capell\HtmlCache\Enums\HtmlCachePermission;
use Capell\HtmlCache\Models\CachedModelUrl;
use Capell\HtmlCache\Support\Cache\HtmlCachePathResolver;
use Capell\HtmlCache\Tests\HtmlCacheTestCase;
use Capell\Tests\Fixtures\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Permission;

require_once __DIR__ . '/../Support/CachedModelUrlsTestSupport.php';

uses(HtmlCacheTestCase::class);

beforeEach(function (): void {
    Cache::flush();
});

it('reports unsafe cached public html through package diagnostics', function (): void {
    Storage::fake('page_cache');
    $user = User::factory()->create();
    $user->assignRole('super_admin');

    test()->actingAs($user);

    $siteDomain = SiteDomain::factory()->create([
        'scheme' => 'https',
        'domain' => 'example.test',
        'path' => null,
    ]);
    $page = Page::factory()
        ->recycle($siteDomain->site)
        ->withTranslations()
        ->create();
    $url = 'https://example.test/about';
    $cachePath = resolve(HtmlCachePathResolver::class)->pathForUrl('/about', $siteDomain);

    Storage::disk('page_cache')->put($cachePath, '<div data-capell-editor="1"></div>');
    CachedModelUrl::query()->create([
        'url' => $url,
        'url_hash' => CachedModelUrl::hashUrl($url),
        'path' => '/about',
        'site_id' => $siteDomain->site_id,
        'site_domain_id' => $siteDomain->getKey(),
        'language_id' => $siteDomain->language_id,
        'cacheable_type' => $page->getMorphClass(),
        'cacheable_id' => $page->getKey(),
        'cached_at' => now(),
        'last_seen_at' => now(),
    ]);

    $checks = BuildHtmlCachePublicOutputSafetyDiagnosticsAction::run();

    expect($checks)->toHaveCount(1)
        ->and($checks[0]->status)->toBe('red')
        ->and($checks[0]->detail)->toContain('data-capell-editor');
});

it('scopes cached public html diagnostics to the selected site', function (): void {
    Storage::fake('page_cache');
    $user = User::factory()->create();
    $user->assignRole('super_admin');

    test()->actingAs($user);

    $firstSiteDomain = SiteDomain::factory()->create([
        'scheme' => 'https',
        'domain' => 'first.test',
        'path' => null,
    ]);
    $secondSiteDomain = SiteDomain::factory()->create([
        'scheme' => 'https',
        'domain' => 'second.test',
        'path' => null,
    ]);
    $firstPage = Page::factory()
        ->recycle($firstSiteDomain->site)
        ->withTranslations()
        ->create();
    $secondPage = Page::factory()
        ->recycle($secondSiteDomain->site)
        ->withTranslations()
        ->create();

    Storage::disk('page_cache')->put(
        resolve(HtmlCachePathResolver::class)->pathForUrl('/about', $firstSiteDomain),
        '<main>safe</main>',
    );
    Storage::disk('page_cache')->put(
        resolve(HtmlCachePathResolver::class)->pathForUrl('/about', $secondSiteDomain),
        '<div data-capell-editor="1"></div>',
    );

    foreach ([[$firstSiteDomain, $firstPage], [$secondSiteDomain, $secondPage]] as [$siteDomain, $page]) {
        CachedModelUrl::query()->create([
            'url' => sprintf('https://%s/about', $siteDomain->domain),
            'url_hash' => CachedModelUrl::hashUrl(sprintf('https://%s/about', $siteDomain->domain)),
            'path' => '/about',
            'site_id' => $siteDomain->site_id,
            'site_domain_id' => $siteDomain->getKey(),
            'language_id' => $siteDomain->language_id,
            'cacheable_type' => $page->getMorphClass(),
            'cacheable_id' => $page->getKey(),
            'cached_at' => now(),
            'last_seen_at' => now(),
        ]);
    }

    $checks = BuildHtmlCachePublicOutputSafetyDiagnosticsAction::run((int) $firstSiteDomain->site_id);

    expect($checks)->toHaveCount(1)
        ->and($checks[0]->status)->toBe('green');
});

it('does not inspect path-based cached public html outside the selected site', function (): void {
    Storage::fake('page_cache');
    $user = User::factory()->create();
    $user->assignRole('super_admin');

    test()->actingAs($user);

    $firstSiteDomain = SiteDomain::factory()->create([
        'scheme' => 'https',
        'domain' => 'example.test',
        'path' => '/uk',
    ]);
    $secondSiteDomain = SiteDomain::factory()->create([
        'scheme' => 'https',
        'domain' => 'example.test',
        'path' => '/fr',
    ]);

    Storage::disk('page_cache')->put(
        resolve(HtmlCachePathResolver::class)->pathForUrl('/', $firstSiteDomain),
        '<main>safe</main>',
    );
    Storage::disk('page_cache')->put(
        resolve(HtmlCachePathResolver::class)->pathForUrl('/', $secondSiteDomain),
        '<div data-capell-editor="1"></div>',
    );

    $checks = BuildHtmlCachePublicOutputSafetyDiagnosticsAction::run((int) $firstSiteDomain->site_id);

    expect(collect($checks)->pluck('status')->all())->not->toContain('red')
        ->and(collect($checks)->pluck('detail')->implode(' '))->not->toContain('data-capell-editor');
});

it('installs html cache permissions', function (): void {
    EnsureHtmlCachePermissionsAction::run();

    expect(Permission::query()->where('name', 'like', 'capell-html-cache.%')->pluck('name')->all())
        ->toEqualCanonicalizing([
            'capell-html-cache.view',
            'capell-html-cache.clear',
            'capell-html-cache.maintenance.manage',
        ])
        ->toEqualCanonicalizing(HtmlCachePermission::names());
});

it('reports unsafe unindexed cached public html files', function (): void {
    Storage::fake('page_cache');
    $user = User::factory()->create();
    $user->assignRole('super_admin');

    test()->actingAs($user);

    $siteDomain = SiteDomain::factory()->create([
        'scheme' => 'https',
        'domain' => 'example.test',
        'path' => null,
    ]);
    $orphanCachePath = resolve(HtmlCachePathResolver::class)->pathForUrl('/orphan', $siteDomain);

    Storage::disk('page_cache')->put($orphanCachePath, '<div data-capell-editor="1"></div>');

    $checks = BuildHtmlCachePublicOutputSafetyDiagnosticsAction::run((int) $siteDomain->site_id);

    expect(collect($checks)->pluck('status')->all())->toContain('amber', 'red')
        ->and(collect($checks)->pluck('detail')->implode(' '))->toContain('without cache index rows')
        ->and(collect($checks)->pluck('detail')->implode(' '))->toContain('data-capell-editor');
});

it('reports cached model url diagnostics for the selected site only', function (): void {
    $user = User::factory()->create();
    $user->assignRole('super_admin');

    test()->actingAs($user);

    $firstSite = Site::factory()->create();
    $secondSite = Site::factory()->create();
    $firstPage = Page::factory()
        ->recycle($firstSite)
        ->withTranslations()
        ->create();
    $secondPage = Page::factory()
        ->recycle($secondSite)
        ->withTranslations()
        ->create();

    CachedModelUrl::query()->create([
        'url' => 'https://first.test/about',
        'url_hash' => CachedModelUrl::hashUrl('https://first.test/about'),
        'path' => '/about',
        'site_id' => $firstSite->getKey(),
        'language_id' => $firstSite->language_id,
        'cacheable_type' => $firstPage->getMorphClass(),
        'cacheable_id' => $firstPage->getKey(),
        'cached_at' => now(),
        'last_seen_at' => now(),
    ]);
    CachedModelUrl::query()->create([
        'url' => 'https://second.test/about',
        'url_hash' => CachedModelUrl::hashUrl('https://second.test/about'),
        'path' => '/about',
        'site_id' => $secondSite->getKey(),
        'language_id' => $secondSite->language_id,
        'cacheable_type' => $secondPage->getMorphClass(),
        'cacheable_id' => $secondPage->getKey(),
        'cached_at' => now(),
        'last_seen_at' => now(),
    ]);

    $checks = BuildCachedModelUrlDiagnosticsAction::run((int) $firstSite->getKey());

    expect($checks)->toHaveCount(1)
        ->and($checks[0]->status)->toBe('green')
        ->and($checks[0]->detail)->toContain('1 of 1');
});

it('reports when no cached model urls are tracked', function (): void {
    $user = User::factory()->create();
    $user->assignRole('super_admin');

    test()->actingAs($user);

    $checks = BuildCachedModelUrlDiagnosticsAction::run();

    expect($checks)->toHaveCount(1)
        ->and($checks[0]->status)->toBe('note')
        ->and($checks[0]->detail)->toBe(__('capell-html-cache::admin.no_cached_model_urls_tracked'));
});

it('treats a long list of tracked pages as a count and still reports an unsafe file in a limited sample', function (): void {
    Storage::fake('page_cache');
    config([
        'capell-html-cache.site_health_cached_url_limit' => 1,
        'capell-html-cache.site_health_public_html_scan_limit' => 1,
    ]);
    $user = User::factory()->create();
    $user->assignRole('super_admin');

    test()->actingAs($user);

    $siteDomain = SiteDomain::factory()->create(['scheme' => 'https', 'domain' => 'example.test', 'path' => null]);
    $page = Page::factory()->recycle($siteDomain->site)->withTranslations()->create();

    foreach (['/about', '/contact'] as $minutesAgo => $path) {
        $url = 'https://example.test' . $path;
        CachedModelUrl::query()->create([
            'url' => $url,
            'url_hash' => CachedModelUrl::hashUrl($url),
            'path' => $path,
            'site_id' => $siteDomain->site_id,
            'site_domain_id' => $siteDomain->getKey(),
            'language_id' => $siteDomain->language_id,
            'cacheable_type' => $page->getMorphClass(),
            'cacheable_id' => $page->getKey(),
            'cached_at' => now(),
            'last_seen_at' => now()->subMinutes($minutesAgo),
        ]);
    }

    $inspected = resolve(HtmlCachePathResolver::class)->pathForUrl('/about', $siteDomain);
    Storage::disk('page_cache')->put($inspected, '<main>safe</main>');

    expect(collect(BuildCachedModelUrlDiagnosticsAction::run())->pluck('status')->all())->toBe(['green'])
        ->and(collect(BuildHtmlCachePublicOutputSafetyDiagnosticsAction::run())->pluck('status')->all())->toBe(['note', 'green']);

    Storage::disk('page_cache')->put($inspected, '<div data-capell-editor="1"></div>');

    expect(collect(BuildHtmlCachePublicOutputSafetyDiagnosticsAction::run())->pluck('status')->all())->toBe(['note', 'red']);
});
