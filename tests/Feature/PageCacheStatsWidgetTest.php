<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Admin\Filament\Resources\Pages\Pages\ListPages;
use Capell\Core\Models\Page;
use Capell\Core\Support\Publishing\PublishSentinel;
use Capell\HtmlCache\Enums\HtmlCachePermission;
use Capell\HtmlCache\Filament\Resources\CachedModelUrls\Pages\ListCachedModelUrls;
use Capell\HtmlCache\Models\CachedModelUrl;
use Capell\HtmlCache\Support\Admin\PagesAwaitingCacheTile;
use Capell\HtmlCache\Tests\HtmlCacheTestCase;
use Capell\Tests\Fixtures\Models\User;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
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

/** @return list<Stat> */
function pagesAwaitingCacheTiles(?int $siteId = null): array
{
    return resolve(PagesAwaitingCacheTile::class)->tiles(PageResource::class, $siteId);
}

function pagesAwaitingCache(): string
{
    $value = (pagesAwaitingCacheTiles()[0] ?? null)?->getValue();

    return is_scalar($value) ? (string) $value : '';
}

beforeEach(function (): void {
    Cache::flush();
    $user = User::factory()->create();
    $user->assignRole('super_admin');

    test()->actingAs($user);
});

it('counts the published pages without a stored copy and leads to them', function (): void {
    $cached = Page::factory()->createOne(['visible_from' => now()->subDay()]);
    Page::factory()->createOne(['visible_from' => now()->subDay()]);
    Page::factory()->createOne(['visible_from' => PublishSentinel::draftValue()]);
    // Saving a page invalidates cached copies on its site, so cache last.
    cachePageCopy($cached);

    $tiles = pagesAwaitingCacheTiles();

    expect($tiles)->toHaveCount(1)
        ->and($tiles[0]->getValue())->toBe((string) (Page::query()->published()->count() - 1))
        ->and($tiles[0]->getUrl())->toContain('filters%5Bhtml_cached%5D%5Bvalue%5D=0')
        ->and(pagesAwaitingCacheTiles($cached->site_id))->toBe([]);
});

it('says nothing when no page waits, and when pages are not stored at all', function (): void {
    $page = Page::factory()->createOne(['visible_from' => now()->subDay()]);

    config(['capell-html-cache.enabled' => false]);
    expect(pagesAwaitingCacheTiles())->toBe([]);

    config(['capell-html-cache.enabled' => true]);
    Page::query()->published()->get()->each(static fn (Page $published) => cachePageCopy($published));
    expect(pagesAwaitingCacheTiles())->toBe([])->and($page->exists)->toBeTrue();
});

it('adds a cached filter to the Pages list', function (): void {
    $cached = Page::factory()->createOne(['visible_from' => now()->subDay()]);
    $uncached = Page::factory()->createOne(['visible_from' => now()->subDay()]);
    cachePageCopy($cached);

    Livewire::test(ListPages::class)
        ->filterTable('html_cached', true)
        ->assertCanSeeTableRecords([$cached])
        ->assertCanNotSeeTableRecords([$uncached])
        ->filterTable('html_cached', false)
        ->assertCanSeeTableRecords([$uncached])
        ->assertCanNotSeeTableRecords([$cached]);
});

it('shows nothing to people who may not see cached pages', function (): void {
    Page::factory()->createOne(['visible_from' => now()->subDay()]);
    test()->actingAs(User::factory()->create());

    expect(pagesAwaitingCacheTiles())->toBe([]);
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

it('finds a cached page by part of its address and by the whole of it', function (string $search): void {
    // Catches: a list that says no page is cached when somebody types the part of the address they remember.
    [$wanted, $other] = Page::factory()->count(2)->create(['visible_from' => now()->subDay()])->all();
    cachePageCopy($wanted);
    cachePageCopy($other);
    CachedModelUrl::query()->where('cacheable_id', $wanted->getKey())->update([
        'url' => 'https://cache-stats.test/about/opening-hours',
        'url_hash' => CachedModelUrl::hashUrl('https://cache-stats.test/about/opening-hours'),
        'path' => '/about/opening-hours',
    ]);

    Livewire::test(ListCachedModelUrls::class)
        ->searchTable($search)
        ->assertCanSeeTableRecords(CachedModelUrl::query()->where('cacheable_id', $wanted->getKey())->get())
        ->assertCanNotSeeTableRecords(CachedModelUrl::query()->where('cacheable_id', $other->getKey())->get());
})->with(['opening', '/about/opening-hours', 'https://cache-stats.test/about/opening-hours']);

it('reuses one cache entry across renders seconds apart', function (): void {
    Page::factory()->createOne(['visible_from' => now()->subDay()]);
    $before = pagesAwaitingCache();

    $this->travel(5)->seconds();
    Page::factory()->createOne(['visible_from' => now()->subDay()]);

    // A time-dependent key would miss here and recount the new page.
    expect(pagesAwaitingCache())->toBe($before);
});

it('counts only the pages of their own site for a site-scoped person, also after a global one looked', function (): void {
    $siteA = Page::factory()->createOne(['visible_from' => now()->subDay()]);
    Page::factory()->createOne(['visible_from' => now()->subDay()]);
    $everyPage = Page::query()->published()->count();
    $ownPages = Page::query()->published()->where('site_id', $siteA->site_id)->count();

    expect($everyPage)->toBeGreaterThan($ownPages)
        ->and(pagesAwaitingCache())->toBe((string) $everyPage);

    config(['permission.teams' => true]);
    resolve(PermissionRegistrar::class)->teams = true;
    $scoped = User::factory()->create();
    Role::findOrCreate('site-member', 'web')->givePermissionTo(Permission::findOrCreate(HtmlCachePermission::ViewCachedModelUrls->value, 'web'));
    $scoped->assignRoleForSite($siteA->site, 'site-member');
    test()->actingAs($scoped);
    resolve(PermissionRegistrar::class)->setPermissionsTeamId((int) $siteA->site_id);

    expect($scoped->getAssignedSiteIds()->all())->toBe([(int) $siteA->site_id])
        ->and(pagesAwaitingCache())->toBe((string) $ownPages);

    resolve(PermissionRegistrar::class)->teams = false;
    config(['permission.teams' => false]);
});
