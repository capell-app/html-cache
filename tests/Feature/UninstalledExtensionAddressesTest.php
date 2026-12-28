<?php

declare(strict_types=1);

use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\HtmlCache\Actions\BuildCacheMapOverviewAction;
use Capell\HtmlCache\Actions\BuildUncachedPagesAction;
use Capell\HtmlCache\Actions\Dashboard\BuildHtmlCacheDashboardStatsAction;
use Capell\HtmlCache\Actions\Dashboard\BuildHtmlCacheUrlRowsAction;
use Capell\HtmlCache\Actions\EnsureHtmlCachePermissionsAction;
use Capell\HtmlCache\Actions\ListCacheMapResourceOptionsAction;
use Capell\HtmlCache\Filament\Resources\CachedModelUrls\Pages\ListCachedModelUrls;
use Capell\HtmlCache\Models\CachedModelUrl;
use Capell\HtmlCache\Support\Cache\AnonymousSessionPages;
use Capell\HtmlCache\Support\StaticSite\StaticSiteExtensionRegistry;
use Capell\HtmlCache\Support\StaticSite\StaticSiteGenerator;
use Capell\HtmlCache\Tests\HtmlCacheTestCase;
use Capell\Tests\Fixtures\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

uses(HtmlCacheTestCase::class);

/*
 * Blog keeps its data when it is uninstalled, so its addresses stay in page_urls under the name "article",
 * and nothing registers the class behind that name any more.
 */
$morphMapBefore = [];

beforeEach(function () use (&$morphMapBefore): void {
    $morphMapBefore = Relation::morphMap();
    Relation::morphMap(Arr::except(Relation::morphMap(), ['article']), merge: false);
    config(['capell-html-cache.enabled' => true, 'capell-html-cache.write_enabled' => true]);
    Storage::fake('page_cache');
    EnsureHtmlCachePermissionsAction::run();
    $user = User::factory()->create();
    $user->assignRole('super_admin');

    test()->actingAs($user);
});

afterEach(function () use (&$morphMapBefore): void {
    Relation::morphMap($morphMapBefore, merge: false);
});

/** @return array{site: Site, domain: SiteDomain, page: PageUrl, article: PageUrl} */
function siteWithAnAddressOfUninstalledBlog(): array
{
    return Model::withoutEvents(function (): array {
        $english = Language::factory()->english(isDefault: true)->createOne();
        $french = Language::factory()->french()->createOne(['fallback_language_id' => $english->getKey()]);
        $site = Site::factory()->createOne();
        $domain = SiteDomain::factory()->site($site)->language($english)->createOne(['scheme' => 'https', 'domain' => '8.8.8.8', 'path' => null, 'port' => null, 'status' => true]);
        SiteDomain::factory()->site($site)->language($french)->createOne(['scheme' => 'https', 'domain' => '8.8.4.4', 'path' => null, 'port' => null, 'status' => true]);
        $urls = [];

        foreach (['page' => '/about', 'article' => '/blog/hello'] as $key => $path) {
            $page = Page::factory()->site($site)->withTranslations($english)->createOne(['visible_from' => now()->subDay(), 'visible_until' => null]);
            $urls[$key] = PageUrl::factory()->page($page)->site($site)->language($english)->createOne(['url' => $path]);
        }

        PageUrl::query()->whereKey($urls['article']->getKey())->update(['pageable_type' => 'article']);

        return ['site' => $site, 'domain' => $domain, 'page' => $urls['page'], 'article' => $urls['article']];
    });
}

it('generates the pages of a site that still has addresses of uninstalled Blog', function (): void {
    $fixture = siteWithAnAddressOfUninstalledBlog();
    app()->instance(StaticSiteExtensionRegistry::class, new StaticSiteExtensionRegistry);
    config(['capell-html-cache.static_generation.internal_requests' => false]);
    Http::fake(fn () => Http::response('ok', 200));

    $visited = [];
    $totals = [];
    new StaticSiteGenerator($fixture['site'])->process(
        prepare: function (int $total, SiteDomain $domain) use (&$totals): void {
            $totals[$domain->domain] = $total;
        },
        checkpoint: function (string $url) use (&$visited): void {
            $visited[] = $url;
        },
    );

    // The French domain answers the English page by fallback, which is a query of its own.
    expect($visited)->toEqualCanonicalizing(['https://8.8.8.8/about', 'https://8.8.4.4/about'])
        ->and($totals)->toBe(['8.8.8.8' => 1, '8.8.4.4' => 1]);
});

it('lists the uncached pages of a site that still has addresses of uninstalled Blog', function (): void {
    $fixture = siteWithAnAddressOfUninstalledBlog();

    $listed = array_column(BuildUncachedPagesAction::run()->pages, 'pageUrlId');

    expect($listed)->toContain($fixture['page']->getKey())
        ->not->toContain($fixture['article']->getKey());
});

it('counts no page of uninstalled Blog as waiting for the cache', function (): void {
    siteWithAnAddressOfUninstalledBlog();

    $stats = BuildHtmlCacheDashboardStatsAction::run();

    expect($stats->pageUrls)->toBe(1)
        ->and($stats->uncachedPageUrls)->toBe(1)
        ->and(BuildHtmlCacheUrlRowsAction::run('uncached')->pluck('url')->all())->toBe(['/about']);
});

it('diagnoses an address of uninstalled Blog as one without a public page', function (): void {
    siteWithAnAddressOfUninstalledBlog();

    $exitCode = Artisan::call('capell:html-cache:diagnose', ['url' => 'https://8.8.8.8/blog/hello', '--no-render' => true, '--json' => true]);

    expect($exitCode)->toBe(0)
        ->and(Artisan::output())->toContain('"unpublished_page"')->toContain('"pageable_type": "article"');
});

it('reports no error when a visitor asks for an address of uninstalled Blog', function (): void {
    siteWithAnAddressOfUninstalledBlog();
    Exceptions::fake();

    $pages = new AnonymousSessionPages;
    $pages->declarePageType('type-of-a-package');

    expect($pages->matches(Request::create('https://8.8.8.8/blog/hello')))->toBeFalse();
    Exceptions::assertNothingReported();
});

it('shows the cache map while it still holds pages of uninstalled Blog', function (): void {
    $fixture = siteWithAnAddressOfUninstalledBlog();
    $url = 'https://8.8.8.8/blog/hello';
    $cached = CachedModelUrl::query()->create([
        'url' => $url,
        'url_hash' => CachedModelUrl::hashUrl($url),
        'path' => '/blog/hello',
        'site_id' => $fixture['site']->getKey(),
        'site_domain_id' => $fixture['domain']->getKey(),
        'language_id' => $fixture['domain']->language_id,
        'cacheable_type' => 'article',
        'cacheable_id' => 5,
        'cached_at' => now(),
        'last_seen_at' => now(),
    ]);

    Livewire::test(ListCachedModelUrls::class)
        ->call('loadTable')
        ->assertSuccessful()
        ->assertCanSeeTableRecords([$cached])
        ->assertSee('article #5');

    expect(BuildCacheMapOverviewAction::run($fixture['site']->id)->topResources[0]->label)->toBe('article #5')
        ->and(ListCacheMapResourceOptionsAction::run('article')[0]->label)->toBe('article #5');
});
