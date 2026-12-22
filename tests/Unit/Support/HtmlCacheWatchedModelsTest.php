<?php

declare(strict_types=1);

use Capell\Core\Models\Language;
use Capell\HtmlCache\Support\Cache\HtmlCacheWatchedModels;
use Capell\HtmlCache\Tests\Fixtures\WatchedModelsAuthorStub;
use Capell\HtmlCache\Tests\HtmlCacheTestCase;

uses(HtmlCacheTestCase::class);

/**
 * @param  array<string, mixed>  $before
 * @param  array<string, mixed>  $after
 */
function watchedModelsSaved(array $before, array $after): WatchedModelsAuthorStub
{
    $model = new WatchedModelsAuthorStub;
    $model->setRawAttributes($before, true);
    $model->forceFill($after);
    $model->syncChanges();

    return $model;
}

// Bug caught: a package that records a model in its renders without registering it as a Capell model (an author's
// user record) could not have its pages cleared when that model changed.
it('watches only the registered class and only the registered attributes', function (): void {
    $registry = new HtmlCacheWatchedModels;
    $registry->watch(WatchedModelsAuthorStub::class, ['name']);

    expect($registry->watches(new WatchedModelsAuthorStub))->toBeTrue()
        ->and($registry->watches(new Language))->toBeFalse()
        ->and($registry->changed(watchedModelsSaved(['name' => 'Before', 'flag' => 'a'], ['name' => 'After'])))->toBeTrue()
        ->and($registry->changed(watchedModelsSaved(['name' => 'Before', 'flag' => 'a'], ['flag' => 'b'])))->toBeFalse();
});

it('treats any attribute but the update timestamp as a change when none are named', function (): void {
    $registry = new HtmlCacheWatchedModels;
    $registry->watch(WatchedModelsAuthorStub::class);

    expect($registry->changed(watchedModelsSaved(['flag' => 'a'], ['flag' => 'b'])))->toBeTrue()
        ->and($registry->changed(watchedModelsSaved(['flag' => 'a', 'updated_at' => '2026-01-01 00:00:00'], ['updated_at' => '2026-01-02 00:00:00'])))->toBeFalse();
});

it('keeps watching every attribute once any change is asked for', function (): void {
    $registry = new HtmlCacheWatchedModels;
    $registry->watch(WatchedModelsAuthorStub::class);
    $registry->watch(WatchedModelsAuthorStub::class, ['name']);

    expect($registry->changed(watchedModelsSaved(['flag' => 'a'], ['flag' => 'b'])))->toBeTrue();

    $reversed = new HtmlCacheWatchedModels;
    $reversed->watch(WatchedModelsAuthorStub::class, ['name']);
    $reversed->watch(WatchedModelsAuthorStub::class);

    expect($reversed->changed(watchedModelsSaved(['flag' => 'a'], ['flag' => 'b'])))->toBeTrue();
});

it('refuses a Capell model, whose changes already clear the pages that render it', function (): void {
    (new HtmlCacheWatchedModels)->watch(Language::class, ['name']);
})->throws(InvalidArgumentException::class);
