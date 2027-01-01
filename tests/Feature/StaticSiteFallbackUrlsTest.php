<?php

declare(strict_types=1);

use Capell\Core\Enums\UrlTypeEnum;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Models\Translation;
use Capell\HtmlCache\Actions\RecordCachedModelUrlsAction;
use Capell\HtmlCache\Http\Middleware\EnsureModelEventsRegistered;
use Capell\HtmlCache\Models\CachedModelUrl;
use Capell\HtmlCache\Support\Cache\HtmlCachePathResolver;
use Capell\HtmlCache\Support\StaticSite\StaticSiteExtensionRegistry;
use Capell\HtmlCache\Support\StaticSite\StaticSiteGenerator;
use Capell\HtmlCache\Tests\HtmlCacheTestCase;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

uses(HtmlCacheTestCase::class);

/**
 * An English and a French domain (public IPs, so the outbound visitor accepts them) on one site, French falling back to English.
 * "/about" has only an English translation, so the French domain serves it at
 * the English path; "/contact" has its own French translation and URL.
 *
 * @return array{site: Site, english: SiteDomain, french: SiteDomain}
 */
function staticFallbackSite(): array
{
    return Model::withoutEvents(function (): array {
        $english = Language::factory()->english(isDefault: true)->createOne();
        $french = Language::factory()->french()->createOne(['fallback_language_id' => $english->getKey()]);
        $site = Site::factory()->createOne();
        $englishDomain = SiteDomain::factory()->site($site)->language($english)->createOne(['scheme' => 'https', 'domain' => '8.8.8.8', 'path' => null, 'port' => null, 'status' => true]);
        $frenchDomain = SiteDomain::factory()->site($site)->language($french)->createOne(['scheme' => 'https', 'domain' => '8.8.4.4', 'path' => null, 'port' => null, 'status' => true]);

        $about = Page::factory()->site($site)->withTranslations($english)->createOne(['visible_from' => now()->subDay(), 'visible_until' => null]);
        PageUrl::factory()->page($about)->site($site)->language($english)->createOne(['url' => '/about']);

        $contact = Page::factory()->site($site)->withTranslations($english)->createOne(['visible_from' => now()->subDay(), 'visible_until' => null]);
        Translation::factory()->translatable($contact)->language($french)->createOne(['title' => 'Contact FR']);
        PageUrl::factory()->page($contact)->site($site)->language($english)->createOne(['url' => '/contact']);
        PageUrl::factory()->page($contact)->site($site)->language($french)->createOne(['url' => '/nous-contacter']);

        return ['site' => $site, 'english' => $englishDomain, 'french' => $frenchDomain];
    });
}

it('generates the fallback-language URLs a domain serves for untranslated pages', function (): void {
    $fixture = staticFallbackSite();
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

    // The French domain answers /about with the English page, so static output must hold it;
    // /contact has a French translation and is served only at /nous-contacter.
    expect($visited)->toEqualCanonicalizing([
        'https://8.8.8.8/about',
        'https://8.8.8.8/contact',
        'https://8.8.4.4/nous-contacter',
        'https://8.8.4.4/about',
    ])
        ->and($totals)->toBe(['8.8.8.8' => 2, '8.8.4.4' => 2]);
});

it('skips redirect URLs, which answer 3xx and own no HTML', function (): void {
    $fixture = staticFallbackSite();
    $about = PageUrl::query()->where('url', '/about')->sole()->pageable;
    throw_unless($about instanceof Page, RuntimeException::class, 'Expected the /about page.');
    // The automatic redirect a page rename leaves behind.
    Model::withoutEvents(fn (): PageUrl => PageUrl::factory()->page($about)->site($fixture['site'])->language(Language::query()->findOrFail($fixture['english']->language_id))->createOne(['url' => '/about-us-old', 'type' => UrlTypeEnum::Redirect]));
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

    expect($visited)->not->toContain('https://8.8.8.8/about-us-old')
        ->and($visited)->toContain('https://8.8.8.8/about')
        ->and($totals['8.8.8.8'])->toBe(2);
});

it('leaves out a page no visitor can open, and exports the rest of the site', function (int $visibleFrom, ?int $visibleUntil, bool $addressIsOn): void {
    // Catches: one draft that ends the export of a whole site, and drafts reported as broken links after every update.
    $fixture = staticFallbackSite();
    Model::withoutEvents(function () use ($fixture, $visibleFrom, $visibleUntil, $addressIsOn): void {
        $english = Language::query()->findOrFail($fixture['english']->language_id);
        $hidden = Page::factory()->site($fixture['site'])->withTranslations($english)->createOne([
            'visible_from' => now()->addDays($visibleFrom),
            'visible_until' => $visibleUntil === null ? null : now()->addDays($visibleUntil),
        ]);
        PageUrl::factory()->page($hidden)->site($fixture['site'])->language($english)->createOne(['url' => '/hidden', 'status' => $addressIsOn]);
    });
    app()->instance(StaticSiteExtensionRegistry::class, new StaticSiteExtensionRegistry);
    config(['capell-html-cache.static_generation.internal_requests' => false]);
    Http::fake(fn (ClientRequest $request) => Http::response('', str_ends_with($request->url(), '/hidden') ? 404 : 200));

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

    expect($visited)->toContain('https://8.8.8.8/about')
        ->and($visited)->toContain('https://8.8.8.8/contact')
        ->and($visited)->not->toContain('https://8.8.8.8/hidden')
        ->and($visited)->not->toContain('https://8.8.4.4/hidden')
        ->and($totals['8.8.8.8'])->toBe(2);
})->with([
    'its date has not come' => [1, null, true],
    'its time is up' => [-2, -1, true],
    'its address is switched off' => [-1, null, false],
]);

it('notes only what each page shows when one process renders them all', function (): void {
    // Outcome: each public address is recorded against the page it shows and nothing else
    $fixture = staticFallbackSite();
    app()->instance(StaticSiteExtensionRegistry::class, new StaticSiteExtensionRegistry);
    config(['capell-html-cache.static_generation.internal_requests' => true]);
    $shown = PageUrl::query()->where('url', '/about')->sole()->pageable_id;
    $kernel = Mockery::mock(Kernel::class);
    $kernel->shouldReceive('handle')->times(4)->andReturnUsing(static fn (Request $request): mixed => resolve(EnsureModelEventsRegistered::class)
        ->handle($request, static function () use ($shown): Response {
            Page::query()->findOrFail($shown);

            return new Response('ok');
        }));
    $kernel->shouldReceive('terminate')->times(4);
    app()->instance(Kernel::class, $kernel);

    new StaticSiteGenerator($fixture['site'])->process();

    // The generator reads the list of addresses between pages; those belong to no page.
    expect(CachedModelUrl::query()->distinct()->count('url'))->toBe(4)
        ->and(CachedModelUrl::query()->pluck('cacheable_type')->unique()->values()->all())->toBe([(new Page)->getMorphClass()]);
});

it('purges the cached French fallback URL when the English translation is edited', function (): void {
    Storage::fake('page_cache');
    config()->set('queue.default', 'sync');
    config()->set('capell-html-cache.invalidation.mode', 'instant');

    $fixture = staticFallbackSite();
    $about = PageUrl::query()->where('url', '/about')->sole()->pageable;
    throw_unless($about instanceof Page, RuntimeException::class, 'Expected the /about page.');
    $englishTranslation = $about->translations()->where('language_id', $fixture['english']->language_id)->sole();

    $resolver = resolve(HtmlCachePathResolver::class);
    $frenchUrl = 'https://8.8.4.4/about';
    $frenchPath = $resolver->pathForUrl('/about', $fixture['french']);
    $englishPath = $resolver->pathForUrl('/about', $fixture['english']);
    Storage::disk('page_cache')->put($frenchPath, 'Cached French fallback');
    Storage::disk('page_cache')->put($englishPath, 'Cached English');
    // A fallback render on the French domain retrieves the English page and its English translation.
    $rendered = [$about->getMorphClass() => [$about->id], $englishTranslation->getMorphClass() => [$englishTranslation->id]];
    RecordCachedModelUrlsAction::run($frenchUrl, $rendered, CarbonImmutable::now()->subMinute());
    RecordCachedModelUrlsAction::run('https://8.8.8.8/about', $rendered, CarbonImmutable::now()->subMinute());

    $englishTranslation->update(['title' => 'About us, revised']);

    expect(Storage::disk('page_cache')->exists($frenchPath))->toBeFalse()
        ->and(Storage::disk('page_cache')->exists($englishPath))->toBeFalse()
        ->and(CachedModelUrl::query()->where('url', $frenchUrl)->exists())->toBeFalse();
});
