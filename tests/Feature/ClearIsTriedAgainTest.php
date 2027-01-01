<?php

declare(strict_types=1);

use Capell\Core\Models\Page;
use Capell\Core\Models\SiteDomain;
use Capell\HtmlCache\Actions\ClearAllHtmlCacheAction;
use Capell\HtmlCache\Models\CachedModelUrl;
use Capell\HtmlCache\Tests\HtmlCacheTestCase;
use Capell\Tests\Support\Concerns\UsesIsolatedMigrationDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

uses(HtmlCacheTestCase::class, UsesIsolatedMigrationDatabase::class);

// Bug caught: a clear that met another write in the database failed as a whole, and the list of stored pages kept its old rows.
it('tries a clear again when the database ends it to let another write through', function (): void {
    Storage::fake('page_cache');
    $domain = SiteDomain::factory()->create(['scheme' => 'https', 'domain' => 'example.test', 'path' => null]);
    $page = Page::factory()->create(['site_id' => $domain->site_id]);
    $url = 'https://example.test/about';
    CachedModelUrl::query()->create([
        'url' => $url,
        'url_hash' => CachedModelUrl::hashUrl($url),
        'path' => '/about',
        'site_id' => $domain->site_id,
        'site_domain_id' => $domain->id,
        'language_id' => $domain->language_id,
        'cacheable_type' => $page->getMorphClass(),
        'cacheable_id' => $page->id,
        'cached_at' => now(),
        'last_seen_at' => now(),
    ]);

    $connection = DB::connection();
    // The clear of a real job is in no transaction, so it can be tried again.
    while ($connection->transactionLevel() > 0) {
        $connection->commit();
    }

    $refusals = 2;
    $connection->beforeExecuting(static function (string $query) use (&$refusals): void {
        if ($refusals > 0 && str_starts_with($query, 'delete from') && str_contains($query, 'cached_model_urls')) {
            $refusals--;

            throw new PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction');
        }
    });

    ClearAllHtmlCacheAction::run();

    expect($refusals)->toBe(0)->and(CachedModelUrl::query()->count())->toBe(0);
});
