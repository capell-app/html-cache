<?php

declare(strict_types=1);

namespace Capell\HtmlCache\Support\Cache;

use Capell\Core\Facades\CapellCore;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * Models a package records in its renders without registering them as Capell
 * models (an author's user record, for example). A change to a watched model
 * clears the cached pages that recorded it, so those pages do not keep showing
 * the old values.
 */
final class HtmlCacheWatchedModels
{
    /** @var array<class-string<Model>, list<string>> attributes per watched class; an empty list watches every attribute */
    private array $watched = [];

    /**
     * Watching with no attributes means any change, and stays that way: a later registration naming attributes
     * cannot narrow it.
     *
     * @param  class-string<Model>  $modelClass  not a Capell model: those are tracked and cleared without this
     * @param  list<string>  $attributes  only a change to one of these clears the pages; empty means any change
     *
     * @throws InvalidArgumentException when the class is a registered Capell model
     */
    public function watch(string $modelClass, array $attributes = []): void
    {
        foreach (CapellCore::getModels() as $capellModel) {
            if (is_a($modelClass, $capellModel, true)) {
                throw new InvalidArgumentException($modelClass . ' is a Capell model; its changes already clear the pages that render it.');
            }
        }

        if (isset($this->watched[$modelClass]) && ($this->watched[$modelClass] === [] || $attributes === [])) {
            $this->watched[$modelClass] = [];

            return;
        }

        $this->watched[$modelClass] = array_values(array_unique([...($this->watched[$modelClass] ?? []), ...$attributes]));
    }

    public function watches(Model $model): bool
    {
        return $this->attributesFor($model) !== null;
    }

    /**
     * Whether the update just saved changed something a cached page shows.
     */
    public function changed(Model $model): bool
    {
        $attributes = $this->attributesFor($model);

        if ($attributes === null) {
            return false;
        }

        if ($attributes === []) {
            return array_diff(array_keys($model->getChanges()), [$model->getUpdatedAtColumn()]) !== [];
        }

        return $model->wasChanged($attributes);
    }

    /**
     * @return list<string>|null
     */
    private function attributesFor(Model $model): ?array
    {
        foreach ($this->watched as $modelClass => $attributes) {
            if ($model instanceof $modelClass) {
                return $attributes;
            }
        }

        return null;
    }
}
