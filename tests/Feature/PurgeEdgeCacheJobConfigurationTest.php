<?php

declare(strict_types=1);

use Capell\HtmlCache\Actions\PurgeEdgeCacheAction;
use Capell\HtmlCache\Data\EdgeCachePurgeData;
use Capell\HtmlCache\Tests\HtmlCacheTestCase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Testing\Fakes\QueueFake;
use Lorisleiva\Actions\Decorators\JobDecorator;
use Lorisleiva\Actions\Decorators\UniqueJobDecorator;

uses(HtmlCacheTestCase::class);

it('queues an edge purge with its retry attempts, backoff and unique lock lifetime applied', function (): void {
    Queue::fake();

    PurgeEdgeCacheAction::dispatch(new EdgeCachePurgeData(urls: ['https://example.test/withdrawn']));

    $queue = Queue::getFacadeRoot();
    assert($queue instanceof QueueFake);

    $job = $queue->pushed(UniqueJobDecorator::class, static fn (JobDecorator $job): bool => $job->decorates(PurgeEdgeCacheAction::class))->sole();
    assert($job instanceof UniqueJobDecorator);

    // The worker reads these from the queued decorator, not from the action.
    expect($job->tries)->toBe(5)
        ->and($job->backoff())->toBe([5, 30, 120, 300])
        ->and($job->uniqueFor)->toBe(600);
});
