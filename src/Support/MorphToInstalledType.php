<?php

declare(strict_types=1);

namespace Capell\HtmlCache\Support;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use Override;

/**
 * An uninstalled extension leaves its rows behind, and nothing knows the class behind their type any more.
 * Laravel ends in an error on such a row. Here it has no owner, like a row whose owner was deleted.
 *
 * @template TRelatedModel of Model
 * @template TDeclaringModel of Model
 *
 * @extends MorphTo<TRelatedModel, TDeclaringModel>
 */
final class MorphToInstalledType extends MorphTo
{
    public static function isInstalled(string $type): bool
    {
        return class_exists(Relation::getMorphedModel($type) ?? $type);
    }

    /** @return Collection<int, TDeclaringModel> */
    #[Override]
    public function getEager(): Collection
    {
        $this->dictionary = array_filter($this->dictionary, self::isInstalled(...), ARRAY_FILTER_USE_KEY);

        return parent::getEager();
    }
}
