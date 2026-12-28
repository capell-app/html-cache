<?php

declare(strict_types=1);

use Capell\Core\Contracts\Rendering\RenderHookExtensionInterface;
use Capell\Core\Data\Rendering\RenderHookContext;
use Capell\Core\Enums\PageTypeEnum;
use Capell\Core\Enums\UrlTypeEnum;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\SiteDomain;
use Capell\Frontend\Contracts\CacheBypassResolver;
use Capell\Frontend\Data\RenderHookContributionData;
use Capell\Frontend\Enums\RenderHookLocation;
use Capell\Frontend\Support\Render\RenderHookFragmentRegistry;
use Capell\Frontend\Support\Render\RenderHookRegistry;
use Capell\HtmlCache\Support\Cache\AnonymousSessionPages;
use Capell\HtmlCache\Support\Cache\PageCache;
use Capell\HtmlCache\Tests\HtmlCacheTestCase;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

use function Pest\Laravel\call;
use function Pest\Laravel\flushSession;
use function Pest\Laravel\withCookie;
use function Pest\Laravel\withHeaders;
/*
 * A package may declare that one of its page types shows nothing personal. These tests drive real routes through the
 * cache middleware stack and check what a signed-out visitor with a session cookie gets on such a page, and on others.
 */

use function Pest\Laravel\withSession;

use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

uses(HtmlCacheTestCase::class);

beforeEach(function (): void {
    Storage::fake('page_cache');
    config([
        'capell-html-cache.enabled' => true,
        'capell-html-cache.write_enabled' => true,
        'session.cookie' => 'capell_session',
    ]);
});

function basketInSession(): string
{
    $basket = session('basket');

    return is_string($basket) ? $basket : 'empty';
}

/** A page of its own type at the address, whose route shows the visitor's basket when they have one. */
function anonymousSessionPage(string $path, string|Closure|null $body = null): Page
{
    $domain = SiteDomain::factory()->create(['scheme' => 'https', 'domain' => 'example.test', 'path' => null]);
    $page = Page::factory()->create(['site_id' => $domain->site_id]);
    PageUrl::query()->where('pageable_id', $page->getKey())->where('pageable_type', $page->getMorphClass())->forceDelete();
    PageUrl::factory()->create([
        'site_id' => $domain->site_id,
        'language_id' => $domain->language_id,
        'pageable_id' => $page->getKey(),
        'pageable_type' => $page->getMorphClass(),
        'url' => $path,
        'type' => null,
        'status' => true,
    ]);
    Route::get($path, static fn (): Response => response(
        '<html><body><main>' . (value($body) ?? 'Basket: ' . e(basketInSession())) . '</main></body></html>',
        200,
        ['Content-Type' => 'text/html'],
    ))->middleware(['frontend.no_session_cookies_on_cache', 'web', 'frontend.cache']);

    return $page;
}

function anonymousSessionPagesDeclare(Page $page): void
{
    resolve(AnonymousSessionPages::class)->declarePageType((string) $page->blueprint?->key);
}

/**
 * @param  array<string, mixed>  $session
 * @return TestResponse<SymfonyResponse>
 */
function anonymousSessionVisit(string $url, array $session = []): TestResponse
{
    withSession($session);

    session()->save();

    return withCookie('capell_session', session()->getId())->get($url);
}

/** @return TestResponse<SymfonyResponse> */
function anonymousSessionCookielessVisit(string $url): TestResponse
{
    flushSession();

    // Unlike get(), call() sends only the cookies it is given.
    return call('GET', $url);
}

function anonymousSessionCopy(string $url): ?string
{
    $copy = resolve(PageCache::class)->getCachePage(Request::create($url));

    return is_string($copy) ? $copy : null;
}

it('keeps a page whose type is not declared private for a visitor with a session', function (): void {
    anonymousSessionPage('/basket');
    resolve(AnonymousSessionPages::class)->declarePageType('some-other-type');
    $url = 'https://example.test/basket';

    anonymousSessionVisit($url)->assertOk();
    expect(anonymousSessionCopy($url))->toBeNull();

    anonymousSessionCookielessVisit($url)->assertSee('Basket: empty');
    expect(anonymousSessionCopy($url))->toContain('Basket: empty');

    $response = anonymousSessionVisit($url, ['basket' => 'two tickets']);

    $response->assertSee('Basket: two tickets');
    expect((string) $response->headers->get('Cache-Control'))->toContain('private')->toContain('no-store');
});

it('shares the stored copy of a declared page but never stores the render of a visitor with a session', function (): void {
    anonymousSessionPagesDeclare(anonymousSessionPage('/listing', 'The same for everyone'));
    $url = 'https://example.test/listing';

    $miss = anonymousSessionVisit($url)->assertOk();
    expect((string) $miss->headers->get('Cache-Control'))->toContain('private')->toContain('no-store')
        ->and(anonymousSessionCopy($url))->toBeNull();

    anonymousSessionCookielessVisit($url)->assertOk();
    $copy = anonymousSessionCopy($url);
    $hit = anonymousSessionVisit($url)->assertOk();

    expect($copy)->toContain('The same for everyone')
        ->and($hit->headers->get('X-Frontend-Cache'))->toBe('HIT')
        ->and($hit->getContent())->toBe($copy)
        ->and($hit->headers->getCookies())->toBe([]);
});

it('never gives a stranger what a declared page printed from the session of its first visitor', function (Closure $print, Closure $secret): void {
    anonymousSessionPagesDeclare(anonymousSessionPage('/listing', $print));
    $url = 'https://example.test/listing';
    Cache::put('basket:' . session()->getId(), 'two-tickets-of-the-first-visitor');

    $first = anonymousSessionVisit($url, ['_previous' => ['url' => 'https://example.test/orders/first-visitor']])->assertOk();
    $printed = $secret();

    expect($printed)->toBeString()->not->toBe('')
        ->and($first->getContent())->toContain($printed)
        ->and(anonymousSessionCopy($url))->toBeNull();

    $stranger = anonymousSessionCookielessVisit($url)->assertOk();

    expect($stranger->headers->get('X-Frontend-Cache'))->toBe('MISS')
        ->and($stranger->getContent())->not->toContain($printed);
})->with([
    'the token in a script' => [
        static fn (): string => '<script>window.App={csrfToken:"' . csrf_token() . '"}</script>',
        static fn (): string => (string) csrf_token(),
    ],
    'a row found by session ID' => [
        static fn (): string => 'Basket: ' . Cache::string('basket:' . session()->getId(), 'empty'),
        static fn (): string => 'two-tickets-of-the-first-visitor',
    ],
    'the previous address' => [
        static fn (): string => '<a href="' . e(url()->previous()) . '">Back</a>',
        static fn (): string => 'https://example.test/orders/first-visitor',
    ],
]);

it('keeps every render made for a visitor with a session private when the page sends a public header', function (Closure $arrange, array $headers): void {
    anonymousSessionPagesDeclare(anonymousSessionPage('/listing'));
    Route::get('/listing', static fn (): Response => response(
        '<html><body><main>Basket: ' . e(basketInSession()) . '</main></body></html>',
        200,
        ['Content-Type' => 'text/html', 'Cache-Control' => 'public, max-age=300'],
    ))->middleware(['frontend.no_session_cookies_on_cache', 'web', 'frontend.cache']);
    $url = 'https://example.test/listing';
    anonymousSessionCookielessVisit($url)->assertOk();
    expect(anonymousSessionCopy($url))->toContain('Basket: empty');
    $arrange();

    withHeaders($headers);
    $response = anonymousSessionVisit($url, ['basket' => 'two tickets'])->assertOk();

    $response->assertSee('Basket: two tickets');
    expect((string) $response->headers->get('Cache-Control'))->toContain('private')->toContain('no-store')->not->toContain('public')
        ->and($response->headers->get('CDN-Cache-Control'))->toBe('no-store');
})->with([
    'markdown asked for' => [static fn (): null => null, ['Accept' => 'text/markdown']],
    'cache switched off' => [static fn () => config(['capell-html-cache.enabled' => false]), []],
    'cache skipped by the application' => [static fn () => app()->instance(CacheBypassResolver::class, new class implements CacheBypassResolver
    {
        public function shouldBypass(): bool
        {
            return true;
        }
    }), []],
    'stored copy expired' => [static fn () => Date::setTestNow(now()->addDays(2)), []],
]);

it('looks up the page type only when a stored copy could be served', function (bool $stored, array $session, bool $looksUp): void {
    anonymousSessionPage('/basket');
    $url = 'https://example.test/basket';

    if ($stored) {
        anonymousSessionCookielessVisit($url)->assertOk();
    }

    $queries = static function () use ($url, $session): int {
        DB::enableQueryLog();
        DB::flushQueryLog();
        anonymousSessionVisit($url, $session)->assertOk();

        return count(DB::getQueryLog());
    };

    // The first visit warms what every request reads once, so the two counts differ only by the lookup.
    $queries();
    $undeclared = $queries();
    resolve(AnonymousSessionPages::class)->declarePageType('some-other-type');

    expect($queries() > $undeclared)->toBe($looksUp);
})->with([
    'nothing stored' => [false, [], false],
    'stored, with a flashed message waiting' => [true, ['notice' => 'Saved', '_flash' => ['old' => [], 'new' => ['notice']]], false],
    'stored' => [true, [], true],
]);

it('refuses to declare a general page type', function (string $key): void {
    expect(static fn () => resolve(AnonymousSessionPages::class)->declarePageType($key))
        ->toThrow(InvalidArgumentException::class, sprintf('The page type "%s" cannot be declared the same for every visitor', $key));
})->with([...array_column(PageTypeEnum::cases(), 'value'), '']);

it('keeps a declared page private when it holds a form with the visitor token', function (): void {
    $page = anonymousSessionPage('/form');
    anonymousSessionPagesDeclare($page);
    Route::get('/form', static fn (): Response => response(
        '<html><body><form method="post">' . csrf_field() . '</form></body></html>',
        200,
        ['Content-Type' => 'text/html'],
    ))->middleware(['frontend.no_session_cookies_on_cache', 'web', 'frontend.cache']);
    $url = 'https://example.test/form';

    $response = anonymousSessionVisit($url)->assertOk();

    expect($response->getContent())->toContain((string) csrf_token())
        ->and((string) $response->headers->get('Cache-Control'))->toContain('private')->toContain('no-store')
        ->and(anonymousSessionCopy($url))->toBeNull();
});

it('keeps a private fragment on a declared page out of the stored copy and the response private', function (): void {
    app()->instance(RenderHookFragmentRegistry::class, new RenderHookFragmentRegistry);
    $hooks = new RenderHookRegistry;
    app()->instance(RenderHookRegistry::class, $hooks);
    $hooks->contribute(RenderHookContributionData::extension(
        location: RenderHookLocation::BodyEnd,
        extension: new class implements RenderHookExtensionInterface
        {
            public function render(RenderHookContext $context): string
            {
                return '<nav>Basket: ' . e(basketInSession()) . '</nav>';
            }
        },
        owner: 'vendor/basket',
        key: 'basket',
        cacheSafe: false,
        fragment: true,
    ));
    anonymousSessionPagesDeclare(anonymousSessionPage('/listing'));
    Route::get('/listing', static fn (): Response => response(
        '<html><body><main>Listing</main>' . $hooks->renderAll(RenderHookLocation::BodyEnd) . '</body></html>',
        200,
        ['Content-Type' => 'text/html'],
    ))->middleware(['frontend.no_session_cookies_on_cache', 'web', 'frontend.cache']);
    $url = 'https://example.test/listing';

    anonymousSessionCookielessVisit($url)->assertOk();

    foreach ([[], ['basket' => 'two tickets']] as $session) {
        $response = anonymousSessionVisit($url, $session)->assertOk();

        $response->assertSee('Basket: ' . ($session['basket'] ?? 'empty'));
        expect((string) $response->headers->get('Cache-Control'))->toContain('private')->toContain('no-store')
            ->and(anonymousSessionCopy($url))->toContain('Listing')->not->toContain('Basket:');
    }
});

it('does not treat another address of a declared page as the page itself', function (): void {
    $page = anonymousSessionPage('/listing', 'The same for everyone');
    anonymousSessionPagesDeclare($page);
    PageUrl::query()->where('pageable_id', $page->getKey())->where('pageable_type', $page->getMorphClass())->update(['type' => UrlTypeEnum::Alias->value]);

    anonymousSessionCookielessVisit('https://example.test/listing')->assertOk();
    expect(anonymousSessionCopy('https://example.test/listing'))->toBeString();

    $response = anonymousSessionVisit('https://example.test/listing')->assertOk();

    expect($response->headers->get('X-Frontend-Cache'))->not->toBe('HIT')
        ->and((string) $response->headers->get('Cache-Control'))->toContain('private')->toContain('no-store');
});

it('keeps a visitor with a declared private cookie on a private render', function (): void {
    anonymousSessionPagesDeclare(anonymousSessionPage('/listing', 'The same for everyone'));
    resolve(AnonymousSessionPages::class)->keepPrivateWithCookie('draft_preview');
    $url = 'https://example.test/listing';
    anonymousSessionCookielessVisit($url)->assertOk();
    expect(anonymousSessionCopy($url))->toBeString();

    withCookie('draft_preview', 'draft');
    $response = anonymousSessionVisit($url)->assertOk();

    expect($response->headers->get('X-Frontend-Cache'))->not->toBe('HIT')
        ->and((string) $response->headers->get('Cache-Control'))->toContain('private')->toContain('no-store');
});
