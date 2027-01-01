<?php

declare(strict_types=1);

use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Frontend\Support\Loader\PageLoader;
use Capell\HtmlCache\Actions\ResolveCachedUrlsForModelAction;
use Capell\HtmlCache\Support\ModelServing\RetrievedModelStore;
use Capell\HtmlCache\Tests\HtmlCacheTestCase;

uses(HtmlCacheTestCase::class);

it('knows that the stored page of a copy is outdated when its main page changes', function (): void {
    config(['capell-html-cache.model_event_registration_mode' => 'sync']);
    $site = Site::factory()->withTranslations(siteDomainData: ['domain' => 'example.test', 'scheme' => 'https', 'path' => null, 'default' => true])->createOne();
    $page = static fn (string $slug, array $meta = []): Page => Page::factory()->site($site)->withTranslations(slug: $slug)->published()->createOne(['meta' => $meta]);
    $main = $page('main');
    $copy = $page('copy', ['canonical_pageable_type' => $main->getMorphClass(), 'canonical_pageable_id' => $main->id]);
    $store = resolve(RetrievedModelStore::class);

    // Made well before the visit: a page changed in the seconds around its own render is stored again.
    $this->travel(1)->minutes();
    $store->startRender();
    PageLoader::loadPage($copy->getMorphClass(), $copy->id, $site, $site->language);
    $store->flushToUrl('https://example.test/copy');

    expect(collect(ResolveCachedUrlsForModelAction::run($main))->flatten()->map(strval(...))->implode(' '))->toContain('https://example.test/copy');
});
