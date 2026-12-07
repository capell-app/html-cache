<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Admin\Filament\Resources\Pages\Pages\ListPages;
use Capell\Core\Models\Page;
use Capell\Core\Support\Publishing\PublishSentinel;
use Capell\HtmlCache\Filament\Resources\CachedModelUrls\Pages\ListCachedModelUrls;
use Capell\HtmlCache\Filament\Widgets\PageCacheStatsWidget;
use Capell\HtmlCache\Models\CachedModelUrl;
use Capell\HtmlCache\Tests\HtmlCacheTestCase;
use Capell\Tests\Fixtures\Models\User;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(HtmlCacheTestCase::class);

function cachePageCopy(Page $page): void
{
    $url = 'https://cache-stats.test/' . $page->id;

    CachedModelUrl::query()->create([
        'url' => $url,
        'url_hash' => CachedModelUrl::hashUrl($url),
        'path' => '/' . $page->id,
        'site_id' => $page->site_id,
        'cacheable_type' => $page->getMorphClass(),
        'cacheable_id' => $page->getKey(),
    ]);
}

beforeEach(function (): void {
    Cache::flush();
    $user = User::factory()->create();
    $user->assignRole('super_admin');
    test()->actingAs($user);
});

it('counts cached and awaiting published pages and links to each list', function (): void {
    $cached = Page::factory()->createOne(['visible_from' => now()->subDay()]);
    Page::factory()->createOne(['visible_from' => now()->subDay()]);
    Page::factory()->createOne(['visible_from' => PublishSentinel::draftValue()]);
    // Saving a page invalidates cached copies on its site, so cache last.
    cachePageCopy($cached);

    $published = Page::query()->published()->count();

    $widget = Livewire::test(PageCacheStatsWidget::class)
        ->assertSeeText(['Cached pages', 'Awaiting cache', 'Published, not cached yet'])
        ->assertSeeHtml('html-cache/cached-model-urls')
        ->assertSeeHtml('tableFilters%5Bhtml_cached%5D%5Bvalue%5D=0');

    $instance = $widget->instance();
    assert($instance instanceof PageCacheStatsWidget);

    $values = [];
    foreach ((array) new ReflectionMethod($instance, 'getStats')->invoke($instance) as $stat) {
        assert($stat instanceof Stat);
        $value = $stat->getValue();
        $values[] = is_scalar($value) ? (string) $value : '';
    }

    expect($values)->toBe(['1', (string) ($published - 1)]);
});

it('adds the cache stats and a cached filter to the Pages list', function (): void {
    $cached = Page::factory()->createOne(['visible_from' => now()->subDay()]);
    $uncached = Page::factory()->createOne(['visible_from' => now()->subDay()]);
    cachePageCopy($cached);

    expect(PageResource::getWidgets())->toContain(PageCacheStatsWidget::class);

    Livewire::test(ListPages::class)
        ->filterTable('html_cached', true)
        ->assertCanSeeTableRecords([$cached])
        ->assertCanNotSeeTableRecords([$uncached])
        ->filterTable('html_cached', false)
        ->assertCanSeeTableRecords([$uncached])
        ->assertCanNotSeeTableRecords([$cached]);
});

it('hides the cache stats from users who cannot view cached pages', function (): void {
    test()->actingAs(User::factory()->create());

    expect(PageCacheStatsWidget::canView())->toBeFalse();
});

it('leads the cached pages table with the page title and its path beneath', function (): void {
    $page = Page::factory()->createOne(['name' => 'Spring catalogue', 'visible_from' => now()->subDay()]);
    cachePageCopy($page);

    $table = Livewire::test(ListCachedModelUrls::class)
        ->assertCanRenderTableColumn('cacheable')
        ->assertCanNotRenderTableColumn('url')
        ->assertSeeText(['Spring catalogue', '/' . $page->id]);

    $instance = $table->instance();
    assert($instance instanceof ListCachedModelUrls);

    expect(array_key_first($instance->getTable()->getColumns()))->toBe('cacheable');
});

/** @return array{cached: int, awaiting: int} */
function pageCacheStatsCounts(): array
{
    $widget = new PageCacheStatsWidget;

    /** @var array{cached: int, awaiting: int} */
    return new ReflectionMethod($widget, 'counts')->invoke($widget);
}

it('reuses one cache entry across renders seconds apart', function (): void {
    Page::factory()->createOne(['visible_from' => now()->subDay()]);
    $before = pageCacheStatsCounts();

    $this->travel(5)->seconds();
    Page::factory()->createOne(['visible_from' => now()->subDay()]);

    // A time-dependent key would miss here and recount the new page.
    expect(pageCacheStatsCounts())->toBe($before);
});

it('keeps site-scoped actors on separate cache entries', function (): void {
    $siteA = Page::factory()->createOne(['visible_from' => now()->subDay()]);
    Page::factory()->createOne(['visible_from' => now()->subDay()]);
    $global = pageCacheStatsCounts();

    config(['permission.teams' => true]);
    resolve(PermissionRegistrar::class)->teams = true;
    $scoped = User::factory()->create();
    Role::findOrCreate('site-member', 'web');
    $scoped->assignRoleForSite($siteA->site, 'site-member');
    test()->actingAs($scoped);
    resolve(PermissionRegistrar::class)->setPermissionsTeamId((int) $siteA->site_id);

    expect($scoped->getAssignedSiteIds()->all())->toBe([(int) $siteA->site_id])
        ->and(pageCacheStatsCounts())->not->toBe($global);

    resolve(PermissionRegistrar::class)->teams = false;
    config(['permission.teams' => false]);
});
