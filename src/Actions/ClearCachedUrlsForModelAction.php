<?php

declare(strict_types=1);

namespace Capell\HtmlCache\Actions;

use Capell\HtmlCache\Exceptions\StoredPagesClearOverdueException;
use Capell\HtmlCache\Models\CachedModelUrl;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsJob;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * @method static int run(Model|string $model, int|string|null $modelKey = null, bool $refresh = false, ?CarbonImmutable $deadline = null)
 */
final class ClearCachedUrlsForModelAction
{
    use AsFake;
    use AsJob;
    use AsObject;

    public bool $jobDeleteWhenMissingModels = true;

    /** @param  CarbonImmutable|null  $deadline  gives up with a StoredPagesClearOverdueException once this has passed */
    public function handle(Model|string $model, int|string|null $modelKey = null, bool $refresh = false, ?CarbonImmutable $deadline = null): int
    {
        $urls = ResolveCachedUrlsForModelAction::run($model, $modelKey);
        [$morphClass, $key] = $this->modelIdentifier($model, $modelKey);

        $cleared = 0;

        foreach ($urls as $url) {
            throw_if($deadline?->isPast() ?? false, StoredPagesClearOverdueException::class);

            // Keep tracked ownership when the URL now resolves to another site's domain.
            $cachedUrl = CachedModelUrl::query()
                ->where('cacheable_type', $morphClass)
                ->where('cacheable_id', $key)
                ->where('url_hash', CachedModelUrl::hashUrl($url))
                ->first();

            if (ClearCachedUrlAction::run($cachedUrl ?? $url, refresh: $refresh, allPorts: true)) {
                $cleared++;
            }
        }

        return $cleared;
    }

    public function getJobUniqueId(Model|string $model, int|string|null $modelKey = null): string
    {
        [$morphClass, $key] = $this->modelIdentifier($model, $modelKey);

        return 'clear-cached-model-urls-' . $morphClass . '-' . $key;
    }

    /**
     * @return array{0: string, 1: int}
     */
    private function modelIdentifier(Model|string $model, int|string|null $modelKey): array
    {
        if ($model instanceof Model) {
            return [$model->getMorphClass(), (int) $model->getKey()];
        }

        return [$model, (int) $modelKey];
    }
}
