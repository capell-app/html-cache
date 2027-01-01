<?php

declare(strict_types=1);

use Capell\Core\Events\FrontendSurrogateKeysInvalidated;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Models\Theme;
use Capell\Core\Models\Translation;
use Capell\Frontend\Contracts\FrontendOutputCacheInvalidator;
use Capell\HtmlCache\Actions\ClearAllHtmlCacheAction;
use Capell\HtmlCache\Contracts\CachePurger;
use Capell\HtmlCache\Data\EdgeCachePurgeData;
use Capell\HtmlCache\Http\Middleware\EnsureModelEventsRegistered;
use Capell\HtmlCache\Http\Middleware\HtmlCacheMiddleware;
use Capell\HtmlCache\Http\Middleware\StartModelEvents;
use Capell\HtmlCache\Models\CachedModelUrl;
use Capell\HtmlCache\Observers\HtmlCacheModelInvalidationObserver;
use Capell\HtmlCache\Support\Cache\HtmlCacheStore;
use Capell\HtmlCache\Support\Cache\OutdatedStoredPages;
use Capell\HtmlCache\Support\Cache\RefreshWorkerHeartbeat;
use Capell\HtmlCache\Tests\HtmlCacheTestCase;
use Capell\Tests\Fixtures\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

uses(HtmlCacheTestCase::class);

/** Every job waits in the database, as on a new Laravel application, and no worker ever takes one. */
beforeEach(function (): void {
    Storage::fake('page_cache');
    Cache::clear();

    if (! Schema::hasTable('jobs')) {
        Schema::create('jobs', function (Blueprint $table): void {
            $table->id();
            $table->string('queue')->index();
            $table->longText('payload');
            $table->unsignedTinyInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
            $table->unsignedInteger('created_at');
        });
    }

    config([
        'queue.default' => 'database',
        'queue.connections.database' => ['driver' => 'database', 'table' => 'jobs', 'queue' => 'default', 'retry_after' => 90],
        'capell-html-cache.write_enabled' => true,
        'capell-html-cache.request_coalescing.enabled' => false,
    ]);

    $this->domain = Model::withoutEvents(static fn (): SiteDomain => SiteDomain::factory()->create(['scheme' => 'https', 'domain' => 'example.test', 'path' => null, 'port' => null]));
    $this->offer = changesSeenPage($this->domain, 'Spring offer', '/offer');
    $this->hidden = changesSeenPage($this->domain, 'Summer offer', '/summer', ['visible_from' => now()->addYear()]);

    foreach (['/offer' => $this->offer->id, '/summer' => $this->hidden->id] as $address => $pageId) {
        changesSeenRoute($address, static function () use ($pageId): Response {
            $page = Page::query()->with('translations')->whereKey($pageId)->get()->first(changesSeenIsPublic(...));

            return $page instanceof Page
                ? changesSeenHtml('<h1>' . $page->translations->first()?->title . '</h1>')
                : changesSeenHtml('<h1>Not found</h1>', 404);
        });
    }

    changesSeenRoute('/', static fn (): Response => changesSeenHtml(implode('|', [
        Site::query()->first()?->name,
        json_encode(Theme::query()->first()?->meta),
        Layout::query()->first()?->name,
        Page::query()->with('translations')->get()->filter(changesSeenIsPublic(...))
            ->map(static fn (Page $page): string => (string) $page->translations->first()?->title)->implode(','),
    ])));
});

function changesSeenRoute(string $address, Closure $page): void
{
    Route::get($address, $page)->middleware([StartModelEvents::class, HtmlCacheMiddleware::class, EnsureModelEventsRegistered::class]);
}

/** @param  array<string, mixed>  $attributes */
function changesSeenPage(SiteDomain $domain, string $title, string $address, array $attributes = []): Page
{
    return Model::withoutEvents(static function () use ($domain, $title, $address, $attributes): Page {
        $page = Page::factory()->site($domain->site)->withTranslations($domain->language)->create(['visible_from' => now()->subDay(), 'visible_until' => null, ...$attributes]);
        Translation::query()->where('translatable_type', $page->getMorphClass())->where('translatable_id', $page->id)->update(['title' => $title]);
        PageUrl::factory()->page($page)->site($domain->site)->language($domain->language)->create(['url' => $address]);

        return $page;
    });
}

function changesSeenIsPublic(Page $page): bool
{
    return $page->visible_from?->isPast() !== false && $page->visible_until?->isPast() !== true;
}

function changesSeenHtml(string $body, int $status = 200): Response
{
    return response('<!doctype html><html><body>' . $body . '</body></html>', $status, ['Content-Type' => 'text/html']);
}

function changesSeenIsStored(string $address): bool
{
    return Storage::disk('page_cache')->exists('https.example.test/' . $address . '.html');
}

/** What a visitor gets: the stored file when there is one, as a web server hands it out without asking PHP. */
function changesSeenByVisitor(HtmlCacheTestCase $test, string $address): string
{
    $file = $address === '/' ? 'pc__index__pc' : ltrim($address, '/');

    return changesSeenIsStored($file)
        ? (string) Storage::disk('page_cache')->get('https.example.test/' . $file . '.html')
        : (string) $test->get('https://example.test' . $address)->getContent();
}

function changesSeenStoreAllPages(HtmlCacheTestCase $test): void
{
    foreach (['/', '/offer', '/summer'] as $address) {
        changesSeenByVisitor($test, $address);
    }

    expect(changesSeenIsStored('offer'))->toBeTrue()
        ->and(changesSeenIsStored('pc__index__pc'))->toBeTrue();
}

function changesSeenRename(Page $page, string $title): void
{
    Translation::query()->where('translatable_type', $page->getMorphClass())->where('translatable_id', $page->id)->firstOrFail()->update(['title' => $title]);
}

it('shows the next visitor what was just changed when no worker runs', function (string $change, string $address, string $gone, string $shown, bool $inTransaction): void {
    changesSeenStoreAllPages($this);

    $make = fn (): mixed => match ($change) {
        'text saved' => changesSeenRename($this->offer, 'Autumn offer'),
        'page published' => $this->hidden->update(['visible_from' => now()->subMinute()]),
        'page taken offline' => $this->offer->update(['visible_until' => now()->subSecond()]),
        'page deleted' => $this->offer->delete(),
        'site renamed' => $this->domain->site->update(['name' => 'New name']),
        'theme colour' => Theme::query()->firstOrFail()->update(['meta' => ['colors' => ['primary' => '#ab12cd']]]),
        'layout' => Layout::query()->firstOrFail()->update(['name' => 'New layout']),
        default => throw new UnexpectedValueException($change),
    };
    $inTransaction ? DB::transaction($make) : $make();

    $seen = changesSeenByVisitor($this, $address);

    if ($gone !== '') {
        expect($seen)->not->toContain($gone);
    }

    expect($seen)->toContain($shown);
})->with([
    'text saved' => ['text saved', '/offer', 'Spring offer', 'Autumn offer'],
    'text saved, on the page that lists it' => ['text saved', '/', 'Spring offer', 'Autumn offer'],
    'page published' => ['page published', '/summer', 'Not found', 'Summer offer'],
    'page published, on the page that lists it' => ['page published', '/', '', 'Summer offer'],
    'page taken offline' => ['page taken offline', '/offer', 'Spring offer', 'Not found'],
    'page taken offline, on the page that listed it' => ['page taken offline', '/', 'Spring offer', '<body>'],
    'page deleted' => ['page deleted', '/offer', 'Spring offer', 'Not found'],
    'page deleted, on the page that listed it' => ['page deleted', '/', 'Spring offer', '<body>'],
    'site renamed' => ['site renamed', '/', '', 'New name'],
    'theme colour' => ['theme colour', '/', '', 'ab12cd'],
    'layout' => ['layout', '/', '', 'New layout'],
])->with(['on its own' => [false], 'inside a transaction' => [true]]);

// A record that is new is in no stored page yet: the pages that show its owner are the ones to make again.
it('shows the next visitor the first picture or words of something the page already shows', function (string $added): void {
    $page = $this->offer;
    $picture = static fn (): Media => Media::factory()->create(['model_type' => $page->getMorphClass(), 'model_id' => $page->id, 'file_name' => 'quince.jpg']);
    $drawing = $added === 'words' ? Model::withoutEvents($picture) : null;
    changesSeenRoute('/added', static function () use ($page): Response {
        $shown = Media::query()->where(['model_type' => $page->getMorphClass(), 'model_id' => $page->id])->first();
        Page::query()->findOrFail($page->id);

        $words = $shown?->translations()->value('title');

        return changesSeenHtml('<p>' . $shown?->file_name . '</p><p>' . (is_string($words) ? $words : '') . '</p>');
    });
    expect(changesSeenByVisitor($this, '/added'))->not->toContain($added === 'words' ? 'A ripe quince' : 'quince.jpg')
        ->and(changesSeenIsStored('added'))->toBeTrue();

    $drawing instanceof Media
        ? $drawing->translations()->create(['language_id' => $this->domain->language_id, 'title' => 'A ripe quince'])
        : $picture();

    expect(changesSeenByVisitor($this, '/added'))->toContain($added === 'words' ? 'A ripe quince' : 'quince.jpg');
})->with(['picture', 'words']);

it('takes the stored pages with a widget away when something is added to the widget', function (?int $pageId, bool $isCleared): void {
    changesSeenStoreAllPages($this);
    CachedModelUrl::query()->where('url', 'https://example.test/offer')->firstOrFail()
        ->replicate()->forceFill(['cacheable_type' => 'widget', 'cacheable_id' => 7])->save();
    $item = new class extends Model
    {
        protected $table = 'widget_assets';
    };
    CapellCore::registerModels([...CapellCore::getModels(), $item::class]);

    $observer = resolve(HtmlCacheModelInvalidationObserver::class);
    $observer->flushOctaneState();
    $observer->created($item->forceFill([
        'widget_id' => 7, 'pageable_id' => $pageId, 'pageable_type' => $pageId === null ? null : $this->offer->getMorphClass(),
    ]));

    expect(changesSeenIsStored('offer'))->toBe(! $isCleared);
})->with(['for every page' => [null, true], 'for another page' => [987654, false]]);

it('keeps every stored page when the change is undone', function (): void {
    changesSeenStoreAllPages($this);

    rescue(fn () => DB::transaction(function (): never {
        $this->offer->update(['visible_until' => now()->subSecond()]);

        throw new RuntimeException('Something else in the same save failed.');
    }), report: false);

    expect(changesSeenIsStored('offer'))->toBeTrue();
});

it('does not keep a page that was being made while its text was saved', function (): void {
    changesSeenRoute('/news', function (): Response {
        $title = Page::query()->with('translations')->findOrFail($this->offer->id)->translations->first()?->title;

        if ($title === 'Spring offer') {
            changesSeenRename($this->offer, 'Autumn offer');
        }

        return changesSeenHtml('<h1>' . $title . '</h1>');
    });

    changesSeenByVisitor($this, '/news');

    expect(changesSeenByVisitor($this, '/news'))->toContain('Autumn offer');
});

it('leaves the stored pages that do not show the change', function (): void {
    changesSeenRoute('/contact', static fn (): Response => changesSeenHtml('<h1>' . Site::query()->first()?->name . '</h1>'));
    changesSeenStoreAllPages($this);
    changesSeenByVisitor($this, '/contact');

    changesSeenRename($this->offer, 'Autumn offer');

    expect(changesSeenIsStored('contact'))->toBeTrue()
        ->and(changesSeenIsStored('offer'))->toBeFalse();
});

it('takes every page away at once when page by page takes too long or fails', function (string $trouble): void {
    changesSeenStoreAllPages($this);
    Exceptions::fake();
    $first = true;
    DB::listen(function (QueryExecuted $query) use ($trouble, &$first): void {
        if ($first && str_contains($query->sql, 'cached_model_urls') && str_starts_with(strtolower($query->sql), 'delete from')) {
            $first = false;
            $trouble === 'slow' ? $this->travel(2)->minutes() : throw new RuntimeException('One address failed.');
        }
    });

    changesSeenRename($this->offer, 'Autumn offer');

    expect($first)->toBeFalse()
        ->and(changesSeenByVisitor($this, '/'))->toContain('Autumn offer')
        ->and(changesSeenByVisitor($this, '/offer'))->toContain('Autumn offer');
})->with(['slow', 'fails']);

// Outcome: after a save in the browser no visitor gets the old look. Laravel has no other way to say that a browser asks.
it('shows a new look at once to a person who saved it, although a worker could make the pages again later', function (): void {
    changesSeenStoreAllPages($this);
    resolve(RefreshWorkerHeartbeat::class)->touch('database');
    $inConsole = new ReflectionProperty(Application::class, 'isRunningInConsole');
    $inConsole->setValue(app(), false);

    try {
        resolve(FrontendOutputCacheInvalidator::class)->invalidateAll();
    } finally {
        $inConsole->setValue(app(), true);
    }

    expect(changesSeenIsStored('offer'))->toBeFalse();
});

it('finds a page again that a visitor made right after everything was cleared', function (): void {
    changesSeenStoreAllPages($this);
    // A visit that comes while no page may be stored is answered all the same, and noted.
    Exceptions::fake();
    $now = new ArrayObject(['clearing' => true, 'visiting' => false]);
    DB::connection()->beforeExecuting(function (string $query) use ($now): void {
        // The visitor comes when the pages are gone, and their index rows are about to go.
        if ($now['clearing'] && ! $now['visiting'] && ! changesSeenIsStored('pc__index__pc') && str_starts_with(strtolower($query), 'delete from') && str_contains($query, 'cached_model_urls')) {
            $now['visiting'] = true;
            changesSeenByVisitor($this, '/');
            $now['visiting'] = false;
        }
    });

    ClearAllHtmlCacheAction::run();
    $now['clearing'] = false;
    changesSeenByVisitor($this, '/');
    expect(changesSeenIsStored('pc__index__pc'))->toBeTrue();

    changesSeenRename($this->offer, 'Autumn offer');

    expect(changesSeenByVisitor($this, '/'))->toContain('Autumn offer');
});

it('does not keep the old page of a visitor who came before the save had told everybody', function (string $change, string $shown): void {
    $old = new ArrayObject(['page' => '']);
    changesSeenRoute('/kept', function () use ($old): Response {
        $page = Page::query()->with('translations')->findOrFail($this->offer->id);

        return changesSeenHtml('<h1>' . ($old['page'] !== '' ? $old['page'] : ($page->visible_until === null ? 'Open: ' : 'Closed: ') . $page->translations->first()?->title) . '</h1>');
    });
    expect(changesSeenByVisitor($this, '/kept'))->toContain('Open: Spring offer');
    // Another listener still has a copy of the record, which it forgets when the save is over.
    Event::listen('eloquent.updated: *', function (string $event, array $payload) use ($old): void {
        if (($payload[0] ?? null) instanceof Page || ($payload[0] ?? null) instanceof Translation) {
            $old['page'] = 'Open: Spring offer';
            changesSeenByVisitor($this, '/kept');
            $old['page'] = '';
        }
    });

    $change === 'text saved' ? changesSeenRename($this->offer, 'Autumn offer') : $this->offer->update(['visible_until' => now()->subSecond()]);

    expect(changesSeenByVisitor($this, '/kept'))->toContain($shown);
})->with([
    'text saved' => ['text saved', 'Open: Autumn offer'],
    'page taken offline' => ['page taken offline', 'Closed: Spring offer'],
]);

it('clears every other page when one address has a host the application no longer trusts', function (string $change): void {
    changesSeenRoute('/contact', static fn (): Response => changesSeenHtml('<h1>' . Site::query()->first()?->name . '</h1>'));
    changesSeenStoreAllPages($this);
    changesSeenByVisitor($this, '/contact');
    $translation = Translation::query()->where('translatable_type', $this->offer->getMorphClass())->where('translatable_id', $this->offer->id)->firstOrFail();
    CachedModelUrl::query()->create([
        'url' => 'https://legacy-capell.invalid/offer', 'url_hash' => CachedModelUrl::hashUrl('https://legacy-capell.invalid/offer'), 'path' => '/offer',
        'cacheable_type' => $translation->getMorphClass(), 'cacheable_id' => $translation->id, 'cached_at' => now(), 'last_seen_at' => now(),
    ]);
    Exceptions::fake();
    Request::setTrustedHosts(['^example\\.test$']);

    try {
        $change === 'text saved' ? changesSeenRename($this->offer, 'Autumn offer') : $this->offer->update(['visible_until' => now()->subSecond()]);

        expect(changesSeenByVisitor($this, '/offer'))->not->toContain('Spring offer')
            ->and(changesSeenByVisitor($this, '/'))->not->toContain('Spring offer')
            ->and(changesSeenIsStored('contact'))->toBeTrue();
        Exceptions::assertNothingReported();
    } finally {
        Request::setTrustedHosts([]);
    }
})->with(['text saved', 'page taken offline']);

it('clears the other pages of a record that also has an address on a domain that is switched off', function (string $change): void {
    changesSeenRoute('/contact', static fn (): Response => changesSeenHtml('<h1>' . Site::query()->first()?->name . '</h1>'));
    changesSeenStoreAllPages($this);
    changesSeenByVisitor($this, '/contact');
    $site = $this->domain->site;
    Model::withoutEvents(function () use ($site): void {
        $language = Language::factory()->create();
        $off = SiteDomain::factory()->create(['site_id' => $site->id, 'language_id' => $language->id, 'scheme' => 'https', 'domain' => 'legacy-capell.invalid', 'path' => null, 'port' => null, 'status' => false]);
        PageUrl::factory()->page($this->offer)->site($site)->language($language)->create(['url' => '/old-offer']);
        SiteDomain::factory()->create(['scheme' => 'https', 'domain' => 'other.test', 'path' => null, 'port' => null]);

        $translation = Translation::query()->where('translatable_type', $this->offer->getMorphClass())->where('translatable_id', $this->offer->id)->firstOrFail();
        CachedModelUrl::query()->create([
            'url' => 'https://legacy-capell.invalid/old-offer', 'url_hash' => CachedModelUrl::hashUrl('https://legacy-capell.invalid/old-offer'), 'path' => '/old-offer', 'site_id' => $site->id, 'site_domain_id' => $off->id,
            'cacheable_type' => $translation->getMorphClass(), 'cacheable_id' => $translation->id, 'cached_at' => now(), 'last_seen_at' => now(),
        ]);
    });
    // What a web server would go on handing out at the old address, on its own port too.
    Storage::disk('page_cache')->put('https.legacy-capell.invalid/old-offer.html', 'Spring offer');
    Storage::disk('page_cache')->put('~port-8443/https.legacy-capell.invalid/old-offer.html', 'Spring offer');
    Storage::disk('page_cache')->put('https.other.test/about.html', 'About the other site');
    Exceptions::fake();
    Request::setTrustedHosts(['^example\\.test$']);

    try {
        match ($change) {
            'text saved' => changesSeenRename($this->offer, 'Autumn offer'),
            'page taken offline' => $this->offer->update(['visible_until' => now()->subSecond()]),
            default => event(new FrontendSurrogateKeysInvalidated(['site-' . $site->id])),
        };

        expect(changesSeenIsStored('offer'))->toBeFalse()
            ->and(changesSeenIsStored('pc__index__pc'))->toBeFalse()
            ->and(changesSeenIsStored('contact'))->toBe($change !== 'whole site')
            ->and(Storage::disk('page_cache')->exists('https.legacy-capell.invalid/old-offer.html'))->toBeFalse()
            ->and(Storage::disk('page_cache')->exists('~port-8443/https.legacy-capell.invalid/old-offer.html'))->toBeFalse()
            ->and(Storage::disk('page_cache')->exists('https.other.test/about.html'))->toBeTrue();
        Exceptions::assertNothingReported();
    } finally {
        Request::setTrustedHosts([]);
    }
})->with(['text saved', 'page taken offline', 'whole site']);

it('leaves the pages of the other sites when those of one site take too long', function (): void {
    changesSeenStoreAllPages($this);
    $other = Model::withoutEvents(static fn (): SiteDomain => SiteDomain::factory()->create(['scheme' => 'https', 'domain' => 'other.test', 'path' => null, 'port' => null]));
    Storage::disk('page_cache')->put('https.other.test/about.html', 'About the other site');
    CachedModelUrl::query()->create([
        'url' => 'https://other.test/about', 'url_hash' => CachedModelUrl::hashUrl('https://other.test/about'), 'path' => '/about', 'site_id' => $other->site_id, 'site_domain_id' => $other->id,
        'cacheable_type' => $other->site->getMorphClass(), 'cacheable_id' => $other->site_id, 'cached_at' => now(), 'last_seen_at' => now(),
    ]);
    $slow = true;
    DB::listen(function (QueryExecuted $query) use (&$slow): void {
        if ($slow && str_starts_with(strtolower($query->sql), 'delete from') && str_contains($query->sql, 'cached_model_urls')) {
            $slow = false;
            $this->travel(1)->minutes();
        }
    });

    event(new FrontendSurrogateKeysInvalidated(['site-' . $this->domain->site_id]));

    expect($slow)->toBeFalse()
        ->and(changesSeenIsStored('offer'))->toBeFalse()
        ->and(changesSeenIsStored('pc__index__pc'))->toBeFalse()
        ->and(Storage::disk('page_cache')->get('https.other.test/about.html'))->toBe('About the other site')
        ->and(CachedModelUrl::query()->where('site_id', $other->site_id)->exists())->toBeTrue()
        ->and(CachedModelUrl::query()->where('site_id', $this->domain->site_id)->exists())->toBeFalse();
});

it("leaves no page behind that a slow site stored at an address that is now another site's", function (): void {
    changesSeenStoreAllPages($this);
    $siteId = $this->domain->site_id;
    Model::withoutEvents(fn (): bool => $this->domain->update(['site_id' => SiteDomain::factory()->create(['scheme' => 'https', 'domain' => 'other.test', 'path' => null, 'port' => null])->site_id]));
    $slow = true;
    DB::listen(function (QueryExecuted $query) use (&$slow): void {
        if ($slow && str_starts_with(strtolower($query->sql), 'delete from') && str_contains($query->sql, 'cached_model_urls')) {
            $slow = false;
            $this->travel(1)->minutes();
        }
    });

    event(new FrontendSurrogateKeysInvalidated(['site-' . $siteId]));

    // Its index rows are gone, so nothing would find a page that is left when it is taken offline.
    expect(CachedModelUrl::query()->where('site_id', $siteId)->exists())->toBeFalse()
        ->and(changesSeenIsStored('offer'))->toBeFalse()
        ->and(changesSeenIsStored('pc__index__pc'))->toBeFalse();
});

it('leaves the other pages when the last page to clear ends late', function (): void {
    changesSeenRoute('/contact', static fn (): Response => changesSeenHtml('<h1>' . Site::query()->first()?->name . '</h1>'));
    changesSeenStoreAllPages($this);
    changesSeenByVisitor($this, '/contact');
    DB::listen(function (QueryExecuted $query): void {
        if (str_starts_with(strtolower($query->sql), 'delete from') && str_contains($query->sql, 'cached_model_urls')) {
            $this->travel(2)->minutes();
        }
    });

    resolve(OutdatedStoredPages::class)->clearUrl('https://example.test/offer');

    expect(changesSeenIsStored('offer'))->toBeFalse()
        ->and(changesSeenIsStored('contact'))->toBeTrue();
});

// Outcome: a person who saves in the browser gets an answer within two seconds. Laravel has no other way to say that a browser asks.
it('keeps a person waiting for two seconds at most, however many pages show what was saved', function (): void {
    foreach (range(1, 12) as $number) {
        changesSeenRoute('/list-' . $number, fn (): Response => changesSeenHtml('<h1>' . Page::query()->with('translations')->findOrFail($this->offer->id)->translations->first()?->title . '</h1>'));
        changesSeenByVisitor($this, '/list-' . $number);
    }

    // Each page takes 0.3 seconds to clear.
    DB::listen(function (QueryExecuted $query): void {
        if (str_starts_with(strtolower($query->sql), 'delete from') && str_contains($query->sql, 'cached_model_urls') && ! str_contains($query->sql, 'last_seen_at')) {
            $this->travel(300)->milliseconds();
        }
    });
    $this->freezeTime();
    $startedAt = now()->toImmutable();
    $inConsole = new ReflectionProperty(Application::class, 'isRunningInConsole');
    $inConsole->setValue(app(), false);

    try {
        changesSeenRename($this->offer, 'Autumn offer');
        changesSeenRename($this->offer, 'Winter offer');
    } finally {
        $inConsole->setValue(app(), true);
    }

    expect($startedAt->diffInMilliseconds(now()))->toBeLessThanOrEqual(2000)
        ->and(changesSeenByVisitor($this, '/list-1'))->toContain('Winter offer')
        ->and(changesSeenByVisitor($this, '/list-12'))->toContain('Winter offer');
});

it('clears everything, and tells the CDN, although another clear is deleting the same old pages', function (): void {
    changesSeenStoreAllPages($this);
    // As it is for this clear when the other one has just taken the directory away: there, and not to be opened.
    $outdated = Storage::disk('page_cache')->path('~outdated-' . str_repeat('ab', 16));
    File::ensureDirectoryExists($outdated);
    chmod($outdated, 0);

    try {
        ClearAllHtmlCacheAction::run();
    } finally {
        chmod($outdated, 0755);
    }

    expect(changesSeenIsStored('offer'))->toBeFalse()
        ->and(DB::table('jobs')->where('payload', 'like', '%PurgeEdgeCacheAction%')->exists())->toBeTrue();
});

it('deletes later what a clear has set aside, and nothing else', function (): void {
    changesSeenStoreAllPages($this);
    $store = resolve(HtmlCacheStore::class);
    $outdated = Storage::disk('page_cache')->path('~outdated-' . str_repeat('ab', 16));
    $elsewhere = dirname($outdated) . '-elsewhere';
    File::ensureDirectoryExists($elsewhere);
    File::put($elsewhere . '/not-ours.txt', 'keep');
    File::ensureDirectoryExists($outdated . '/https.example.test');
    File::put($outdated . '/https.example.test/offer.html', 'old page');
    File::link($elsewhere, $outdated . '/linked');

    try {
        expect($store->deleteOutdated(0.0))->toBeFalse()
            ->and($store->deleteOutdated(10.0))->toBeTrue()
            ->and(is_dir($outdated))->toBeFalse()
            ->and(File::exists($elsewhere . '/not-ours.txt'))->toBeTrue()
            ->and(changesSeenIsStored('offer'))->toBeTrue();
    } finally {
        File::deleteDirectory($elsewhere);
    }
});

it('tells a CDN about the change without a worker, and leaves it to the worker where one runs', function (bool $workerRuns): void {
    $cdn = new class implements CachePurger
    {
        /** @var list<string> */
        public array $purged = [];

        public function purge(EdgeCachePurgeData $purge): bool
        {
            $this->purged = [...$this->purged, ...$purge->urls];

            return true;
        }
    };
    app()->instance(CachePurger::class, $cdn);
    changesSeenStoreAllPages($this);
    Route::get('/save-in-admin', function () use ($cdn): string {
        changesSeenRename($this->offer, 'Autumn offer');

        // Nobody waits for the CDN: it is told after the answer.
        return implode(',', $cdn->purged);
    });

    if ($workerRuns) {
        resolve(RefreshWorkerHeartbeat::class)->touch('database');
    }

    $answer = $this->get('/save-in-admin')->assertOk()->getContent();

    expect($answer)->toBe('')
        ->and(in_array('https://example.test/offer', $cdn->purged, true))->toBe(! $workerRuns)
        ->and(DB::table('jobs')->where('payload', 'like', '%PurgeEdgeCacheAction%')->exists())->toBeTrue();
})->with(['no worker' => [false], 'a worker' => [true]]);

it('keeps the page that was stored right after a change when somebody else gets a page of their own', function (string $visitor): void {
    changesSeenRename($this->offer, 'Autumn offer');
    changesSeenStoreAllPages($this);

    if ($visitor === 'signed in') {
        config()->set('capell-html-cache.cache_skip_authenticated', true);
        $this->actingAs(User::factory()->create());
    }

    $this->get('https://example.test/offer' . ($visitor === 'made-up address' ? '?anything=1' : ''))->assertOk()->assertHeaderContains('Cache-Control', 'no-store');

    expect(changesSeenIsStored('offer'))->toBeTrue()
        ->and(CachedModelUrl::query()->where('url', 'https://example.test/offer')->exists())->toBeTrue();
})->with(['signed in', 'made-up address']);

it('keeps the pages that are stored after a clear, whatever is saved next', function (): void {
    // Restoring tells its listeners after its save is over, so nothing of it may be left for the next save to act on.
    $this->hidden->delete();
    $this->hidden->restore();
    changesSeenStoreAllPages($this);

    CachedModelUrl::query()->firstOrFail()->update(['last_seen_at' => now()->addSecond()]);

    expect(changesSeenIsStored('offer'))->toBeTrue();
});

it('takes an address that is switched off away wherever visitors could open it', function (string $copy, bool $inTransaction): void {
    Model::withoutEvents(function (): void {
        $this->domain->update(['scheme' => null]);
        SiteDomain::factory()->create(['site_id' => $this->domain->site_id, 'language_id' => $this->domain->language_id, 'scheme' => 'https', 'domain' => 'www.example.test', 'path' => null, 'port' => null]);
    });
    changesSeenPage($this->domain, 'Terms', '/terms');
    changesSeenRoute('/terms', static fn (): Response => PageUrl::query()->where('url', '/terms')->where('status', true)->first() instanceof PageUrl
        ? changesSeenHtml('<h1>Terms</h1>')
        : changesSeenHtml('<h1>Not found</h1>', 404));
    $file = str_replace('://', '.', $copy) . '/terms.html';
    $this->get($copy . '/terms');
    expect(Storage::disk('page_cache')->exists($file))->toBeTrue();

    $switchOff = static fn (): bool => PageUrl::query()->where('url', '/terms')->firstOrFail()->update(['status' => false]);
    $inTransaction ? DB::transaction($switchOff) : $switchOff();

    expect(Storage::disk('page_cache')->exists($file))->toBeFalse();
})->with(['https://example.test', 'http://example.test', 'https://www.example.test'])->with(['saved by itself' => [false], 'in a transaction' => [true]]);

it('takes a page of a site away at http and https before it is noted what the page shows', function (string $scheme): void {
    Model::withoutEvents(fn (): bool => $this->domain->update(['scheme' => null]));
    Storage::disk('page_cache')->put($scheme . '.example.test/just-stored.html', 'Old page');

    event(new FrontendSurrogateKeysInvalidated(['site-' . $this->domain->site_id]));

    expect(Storage::disk('page_cache')->exists($scheme . '.example.test/just-stored.html'))->toBeFalse();
})->with(['http', 'https']);
