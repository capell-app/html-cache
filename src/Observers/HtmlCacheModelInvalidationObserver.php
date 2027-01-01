<?php

declare(strict_types=1);

namespace Capell\HtmlCache\Observers;

use Capell\Core\Contracts\Pageable;
use Capell\Core\Enums\PublishVisibilityStateEnum;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Contracts\Publishable;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\Core\Octane\Resettable;
use Capell\Core\Support\TableName;
use Capell\HtmlCache\Actions\MarkCachedUrlsForSiteStaleAction;
use Capell\HtmlCache\Support\Cache\HtmlCacheWatchedModels;
use Capell\HtmlCache\Support\Cache\OutdatedStoredPages;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;

final class HtmlCacheModelInvalidationObserver implements Resettable
{
    /**
     * What decides which listings carry a publishable model with its own address: when it shows, where, and under
     * whose name. A model without a column simply never reports it changed.
     */
    private const array LISTING_ATTRIBUTES = ['visible_from', 'site_id', 'author_id'];

    /** @var array<class-string<Model>, true>|null */
    private ?array $capellModelClasses = null;

    public function flushOctaneState(): void
    {
        $this->capellModelClasses = null;
    }

    /**
     * @param  array<int, mixed>  $payload
     */
    public function createdFromEvent(string $eventName, array $payload): void
    {
        $model = $this->modelFromPayload($payload);

        if ($model instanceof Model) {
            $this->created($model);
        }
    }

    public function created(Model $model): void
    {
        if ($this->requiresImmediateGlobalInvalidation($model)) {
            $this->outdated()->clearAll($model);

            return;
        }

        if ($this->isExcludedRouteModel($model)) {
            return;
        }

        if (! $this->shouldInvalidateForModel($model)) {
            return;
        }

        $this->clearPagesShowing($model);
        $this->clearPagesShowingOwner($model);
    }

    /**
     * @param  array<int, mixed>  $payload
     */
    public function updatedFromEvent(string $eventName, array $payload): void
    {
        $model = $this->modelFromPayload($payload);

        if ($model instanceof Model) {
            $this->updated($model);
        }
    }

    public function updated(Model $model): void
    {
        if ($this->requiresImmediateGlobalInvalidation($model)) {
            $this->outdated()->clearAll($model);

            return;
        }

        if ($this->withdrawsSiteWideContent($model)) {
            $this->outdated()->clearAll($model);

            return;
        }

        if ($model instanceof Page && $model->wasChanged(['visible_from', 'visible_until'])) {
            if (! $this->isPublic($model)) {
                // Withdrawal: a stale-marked file stays readable by the web
                // server, so the page's URLs and its dependants are removed.
                $this->withdrawModel($model);

                return;
            }

            if (! $this->isPublic($this->previousState($model))) {
                // Publication adds the page to listings and menus that do not
                // record it yet, so their dependants cannot be targeted.
                $this->outdated()->clearAll($model);

                return;
            }
        }

        if ($this->handlesOwnPublication($model)) {
            return;
        }

        if ($this->watchedModels()->watches($model)) {
            if (! $this->watchedModels()->changed($model)) {
                return;
            }

            $this->clearPagesShowing($model);

            return;
        }

        if ($model instanceof Site && $model->wasChanged('theme_id')) {
            $this->refreshPagesOfSite($model);

            return;
        }

        if (! $this->shouldInvalidateForModel($model)) {
            return;
        }

        if ($this->isTimestampOnlyUpdate($model)) {
            return;
        }

        $this->clearPagesShowing($model);
    }

    /**
     * @param  array<int, mixed>  $payload
     */
    public function deletedFromEvent(string $eventName, array $payload): void
    {
        $model = $this->modelFromPayload($payload);

        if ($model instanceof Model) {
            $this->deleted($model);
        }
    }

    public function deleted(Model $model): void
    {
        if ($this->requiresImmediateGlobalInvalidation($model) || $model instanceof Site) {
            $this->outdated()->clearAll();

            return;
        }

        if ($this->isExcludedRouteModel($model)) {
            return;
        }

        if ($model instanceof Publishable && $model instanceof Pageable) {
            // As when it is hidden: a copy that is only marked for renewal is still served.
            $this->withdrawModel($model);

            return;
        }

        if (! $this->shouldInvalidateForModel($model) && ! $this->watchedModels()->watches($model)) {
            return;
        }

        $this->clearPagesShowing($model);
    }

    /**
     * @param  array<int, mixed>  $payload
     */
    private function modelFromPayload(array $payload): ?Model
    {
        $model = $payload[0] ?? null;

        return $model instanceof Model ? $model : null;
    }

    private function shouldInvalidateForModel(Model $model): bool
    {
        if ($model instanceof PageUrl) {
            return false;
        }

        if ($model instanceof Page) {
            return true;
        }

        if ($model instanceof Translation) {
            return true;
        }

        return isset($this->capellModelClasses()[$model::class]);
    }

    private function isExcludedRouteModel(Model $model): bool
    {
        return $model instanceof Page || $model instanceof PageUrl;
    }

    /**
     * @return array<class-string<Model>, true>
     */
    private function capellModelClasses(): array
    {
        if ($this->capellModelClasses !== null) {
            return $this->capellModelClasses;
        }

        $this->capellModelClasses = [];

        foreach (CapellCore::getModels() as $modelClass) {
            if (! is_subclass_of($modelClass, Model::class)) {
                continue;
            }

            /** @var class-string<Model> $modelClass */
            $this->capellModelClasses[$modelClass] = true;
        }

        return $this->capellModelClasses;
    }

    private function clearPagesShowing(Model $model): void
    {
        $modelKey = $this->integerModelKey($model);

        if ($modelKey !== null) {
            $this->outdated()->modelChanged($model->getMorphClass(), $modelKey, $model);
        }
    }

    /**
     * What is new is in no stored page yet: a first picture, item or words of a widget show where their owner does.
     * A page in another language has an address of its own, which clears what is stored for it.
     */
    private function clearPagesShowingOwner(Model $model): void
    {
        $attributes = $model->getAttributes();
        [$type, $key] = match (true) {
            $model instanceof Translation => [$attributes['translatable_type'] ?? null, $attributes['translatable_id'] ?? null],
            $model instanceof Media => [$attributes['model_type'] ?? null, $attributes['model_id'] ?? null],
            // An item of a widget, for one page or for every page with the widget.
            $model->getTable() === TableName::resolve('widget_assets') => isset($attributes['pageable_id'])
                ? [$attributes['pageable_type'] ?? null, $attributes['pageable_id']]
                : ['widget', $attributes['widget_id'] ?? null],
            default => [null, null],
        };

        $isPageInAnotherLanguage = $model instanceof Translation && is_string($type) && is_a(Relation::getMorphedModel($type) ?? $type, Pageable::class, true);

        if (is_string($type) && is_numeric($key) && ! $isPageInAnotherLanguage) {
            $this->outdated()->modelChanged($type, (int) $key, $model);
        }
    }

    private function integerModelKey(Model $model): ?int
    {
        $modelKey = $model->getKey();

        return is_numeric($modelKey) ? (int) $modelKey : null;
    }

    private function refreshPagesOfSite(Site $site): void
    {
        $siteId = $this->integerModelKey($site);

        if ($siteId === null) {
            return;
        }

        if (config('capell-html-cache.invalidation.mode', 'instant') === 'scheduled') {
            $this->outdated()->note('site:' . $siteId, static fn (): int => MarkCachedUrlsForSiteStaleAction::run($siteId));

            return;
        }

        $this->outdated()->clearSurrogateKeys(['site-' . $siteId]);
    }

    private function isTimestampOnlyUpdate(Model $model): bool
    {
        $changedAttributes = array_keys($model->getChanges());

        return $changedAttributes !== []
            && array_diff($changedAttributes, [$model->getUpdatedAtColumn()]) === [];
    }

    private function requiresImmediateGlobalInvalidation(Model $model): bool
    {
        return in_array($model->getTable(), [TableName::resolve('access_gate_areas'), TableName::resolve('access_gate_site_access_policies')], true);
    }

    /**
     * Updates that stop serving content across a whole site. Scheduled mode
     * stale-marks ordinary edits, but a stale file is still served by the web
     * server, so these remove every origin copy and rotate the publication
     * generation so an in-flight render cannot restore them. Blueprints are
     * shared by sites, themes, pages, widgets and navigation, so the pages a
     * blueprint change withdraws are not recorded anywhere to target.
     */
    private function withdrawsSiteWideContent(Model $model): bool
    {
        return match (true) {
            $model instanceof Site => $model->wasChanged('status'),
            default => $model->getTable() === TableName::resolve('blueprints') && $model->wasChanged('status'),
        };
    }

    /**
     * Any other publishable model that serves its own address (a blog article) goes through the same steps as a
     * Page. Returns whether it dealt with the update.
     *
     * Leaving public view withdraws its addresses, in scheduled mode too, because a stale-marked file is still
     * served. Joining public view, or staying public while a change moves it between listings (its date, site or
     * author), adds it to listings that do not record it yet, and its own address may hold a cached 404 from before.
     */
    private function handlesOwnPublication(Model $model): bool
    {
        if ($model instanceof Page || ! $model instanceof Publishable || ! $model instanceof Pageable) {
            return false;
        }

        if ($model->wasChanged(['visible_from', 'visible_until'])) {
            if (! $this->isPublic($model)) {
                $this->withdrawModel($model);

                return true;
            }

            if (! $this->isPublic($this->previousState($model))) {
                $this->outdated()->clearAll($model);

                return true;
            }
        }

        if ($this->isPublic($model) && $model->wasChanged(self::LISTING_ATTRIBUTES)) {
            $this->outdated()->clearAll($model);

            return true;
        }

        return false;
    }

    private function outdated(): OutdatedStoredPages
    {
        return resolve(OutdatedStoredPages::class);
    }

    private function watchedModels(): HtmlCacheWatchedModels
    {
        return resolve(HtmlCacheWatchedModels::class);
    }

    private function isPublic(Model&Publishable $model): bool
    {
        return $model->publishVisibilityState() === PublishVisibilityStateEnum::published;
    }

    /**
     * @template TModel of Model&Publishable
     *
     * @param  TModel  $model
     * @return TModel
     */
    private function previousState(Model&Publishable $model): Model&Publishable
    {
        /** @var TModel $previous */
        $previous = $model->newInstance()->setRawAttributes([...$model->getAttributes(), ...$model->getPrevious()]);

        return $previous;
    }

    private function withdrawModel(Model $model): void
    {
        $modelKey = $this->integerModelKey($model);

        if ($modelKey === null) {
            $this->outdated()->clearAll($model);

            return;
        }

        $this->outdated()->withdrawModel($model->getMorphClass(), $modelKey, beingSaved: $model);
    }
}
