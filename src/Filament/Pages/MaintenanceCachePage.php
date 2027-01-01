<?php

declare(strict_types=1);

namespace Capell\HtmlCache\Filament\Pages;

use BackedEnum;
use Capell\Admin\Contracts\Diagnostics\SiteHealthSubpage;
use Capell\Admin\Enums\NavigationGroupEnum;
use Capell\Admin\Filament\Pages\SiteHealthPage;
use Capell\Admin\Support\Notifications\FailureReason;
use Capell\Admin\Support\SiteScope;
use Capell\Core\Models\Site;
use Capell\Frontend\Support\Maintenance\MaintenanceManifestStore;
use Capell\HtmlCache\Actions\BuildMaintenanceCacheOverviewAction;
use Capell\HtmlCache\Actions\DisableGlobalMaintenanceAction;
use Capell\HtmlCache\Actions\DisableSiteMaintenanceOverrideAction;
use Capell\HtmlCache\Actions\EnableGlobalMaintenanceAction;
use Capell\HtmlCache\Actions\EnableSiteMaintenanceOverrideAction;
use Capell\HtmlCache\Actions\PrepareMaintenanceCacheAction;
use Capell\HtmlCache\Actions\PrepareSiteMaintenanceCacheAction;
use Capell\HtmlCache\Actions\ReadMaintenancePagePreviewAction;
use Capell\HtmlCache\Data\MaintenanceCacheDomainData;
use Capell\HtmlCache\Data\MaintenanceCacheOverviewData;
use Capell\HtmlCache\Data\MaintenancePreparationFailureData;
use Capell\HtmlCache\Data\MaintenanceSiteStatusData;
use Capell\HtmlCache\Enums\MaintenanceCacheAttentionReason;
use Capell\HtmlCache\Enums\MaintenanceGlobalAction;
use Capell\HtmlCache\Enums\MaintenanceSiteAction;
use Capell\HtmlCache\Support\Maintenance\MaintenanceCachePermissions;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\HtmlString;
use Override;
use RuntimeException;

class MaintenanceCachePage extends Page implements HasActions, SiteHealthSubpage
{
    use InteractsWithActions;

    protected static bool $shouldRegisterNavigation = true;

    protected static ?string $slug = 'html-cache/maintenance-cache';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedWrenchScrewdriver;

    protected static ?int $navigationSort = 10;

    protected string $view = 'capell-html-cache::filament.pages.maintenance-cache';

    private ?MaintenanceCacheOverviewData $requestOverview = null;

    #[Override]
    public static function canAccess(): bool
    {
        return MaintenanceCachePermissions::canManage(auth()->user());
    }

    #[Override]
    public static function getNavigationLabel(): string
    {
        return __('capell-html-cache::admin.maintenance_cache');
    }

    #[Override]
    public static function getNavigationParentItem(): ?string
    {
        return SiteHealthPage::canAccess() ? SiteHealthPage::getNavigationLabel() : null;
    }

    #[Override]
    public static function getNavigationGroup(): NavigationGroupEnum
    {
        // Site Health children must share its group to nest beneath it.
        return SiteHealthPage::getNavigationGroup();
    }

    #[Override]
    public function getTitle(): string|Htmlable
    {
        return __('capell-html-cache::admin.maintenance_cache');
    }

    #[Override]
    public function getSubheading(): string
    {
        return __('capell-html-cache::admin.maintenance_cache_description');
    }

    #[Override]
    public function content(Schema $schema): Schema
    {
        $overview = $this->overview();

        $global = array_map(
            static fn (MaintenanceCacheAttentionReason $reason): Text => Text::make($reason->label())->color('danger'),
            array_filter($overview->attentionReasons, static fn (MaintenanceCacheAttentionReason $reason): bool => $reason !== MaintenanceCacheAttentionReason::GenerationFailed),
        );

        $sites = array_map($this->siteSection(...), $overview->sites);

        return $schema->components([
            ...array_values($global),
            ...($sites === [] ? [Text::make(__('capell-html-cache::admin.maintenance_no_accessible_sites'))] : $sites),
        ]);
    }

    /** @return Collection<int, Site> */
    public function sites(): Collection
    {
        return $this->accessibleSitesQuery()
            ->with(['siteDomains', 'language'])
            ->ordered()
            ->get();
    }

    /** @return array<string, mixed> */
    public function manifest(): array
    {
        return resolve(MaintenanceManifestStore::class)->read();
    }

    /**
     * Share a request-local snapshot across header actions, status and polling.
     * A worker completing during render must not remove polling while leaving
     * the terminal action absent. Refresh and writes invalidate this snapshot.
     */
    public function overview(): MaintenanceCacheOverviewData
    {
        return $this->requestOverview ??= BuildMaintenanceCacheOverviewAction::run($this->sites());
    }

    public function refreshStatus(): void
    {
        abort_unless(static::canAccess(), 403);
        $this->refreshOverview();
    }

    public function prepareSite(int $siteId): void
    {
        try {
            PrepareSiteMaintenanceCacheAction::run(auth()->user(), $siteId);
        } catch (RuntimeException $runtimeException) {
            Notification::make()->warning()->title(__('capell-admin::outcome.not_done'))->body(FailureReason::of($runtimeException)->toHtml())->send();

            return;
        } finally {
            $this->refreshOverview();
        }

        Notification::make()
            ->success()
            ->title(__('capell-html-cache::admin.maintenance_cache_queued'))
            ->send();
    }

    public function enableSiteOverride(int $siteId): void
    {
        try {
            EnableSiteMaintenanceOverrideAction::run(auth()->user(), $siteId);
        } catch (RuntimeException $runtimeException) {
            Notification::make()->warning()->title(__('capell-admin::outcome.not_done'))->body(FailureReason::of($runtimeException)->toHtml())->send();

            return;
        } finally {
            $this->refreshOverview();
        }

        Notification::make()
            ->success()
            ->title(__('capell-html-cache::admin.maintenance_site_updated'))
            ->send();
    }

    public function disableSiteOverride(int $siteId): void
    {
        try {
            DisableSiteMaintenanceOverrideAction::run(auth()->user(), $siteId);
        } finally {
            $this->refreshOverview();
        }

        Notification::make()
            ->success()
            ->title(__('capell-html-cache::admin.maintenance_site_updated'))
            ->send();
    }

    /** @return array<int, Action> */
    #[Override]
    protected function getHeaderActions(): array
    {
        $overview = $this->overview();
        $regenerate = $overview->currentRunId === null && ! $overview->globalManifestActive && $overview->totalSites > 0
            ? [$this->prepareAction()]
            : [];

        return match ($overview->primaryAction()) {
            MaintenanceGlobalAction::Prepare, null => $regenerate,
            MaintenanceGlobalAction::ReviewAndEnable => [...$regenerate, $this->reviewAndEnableAction()],
            MaintenanceGlobalAction::ExitMaintenance => [$this->exitMaintenanceAction()],
        };
    }

    private function siteSection(MaintenanceSiteStatusData $site): Section
    {
        $failure = $site->failure;

        return Section::make($site->siteName)
            ->key('maintenance-site-' . $site->siteId)
            ->description(implode(', ', array_map(static fn (MaintenanceCacheDomainData $domain): string => $domain->url(), $site->domains)) ?: null)
            ->headerActions(array_values(array_filter([
                $this->previewAction($site),
                $this->siteAction($site),
            ])))
            ->columns(2)
            ->schema([
                TextEntry::make('status_' . $site->siteId)
                    ->label(__('capell-html-cache::admin.maintenance_status'))
                    ->state($site->status->label())
                    ->badge()
                    ->color($site->status->color()),
                TextEntry::make('generated_' . $site->siteId)
                    ->label(__('capell-html-cache::admin.maintenance_last_generated'))
                    ->state($site->lastGeneratedAt)
                    ->since()
                    ->dateTimeTooltip()
                    ->placeholder(__('capell-html-cache::admin.maintenance_never_generated')),
                TextEntry::make('reason_' . $site->siteId)
                    ->label(__('capell-html-cache::admin.maintenance_failure_reason'))
                    ->state($failure?->summary)
                    ->color('danger')
                    ->visible($failure instanceof MaintenancePreparationFailureData),
                TextEntry::make('fix_' . $site->siteId)
                    ->label(__('capell-html-cache::admin.maintenance_failure_fix'))
                    ->state($failure?->recovery)
                    ->visible($failure instanceof MaintenancePreparationFailureData),
            ]);
    }

    private function previewAction(MaintenanceSiteStatusData $site): ?Action
    {
        $domain = $site->domains[0] ?? null;

        if (! $domain instanceof MaintenanceCacheDomainData) {
            return null;
        }

        return Action::make('preview_' . $site->siteId)
            ->label(__('capell-html-cache::admin.maintenance_preview'))
            ->icon(Heroicon::OutlinedEye)
            ->link()
            ->modalHeading($domain->url())
            ->modalWidth('7xl')
            ->modalSubmitAction(false)
            ->modalContent(static function () use ($domain): HtmlString {
                $html = ReadMaintenancePagePreviewAction::run($domain->file);

                if ($html === null) {
                    return new HtmlString(e(__('capell-html-cache::admin.maintenance_preview_unavailable')));
                }

                // No allow-scripts: the page loads its own stylesheets but runs no script, so it cannot act on the admin.
                // The base element lets the page's relative stylesheet and image URLs resolve against its own site.
                $base = '<base href="' . e($domain->url()) . '">';
                $document = preg_replace_callback('/<head\b[^>]*>/i', static fn (array $match): string => $match[0] . $base, $html, 1, $count);
                $document = $count === 1 && is_string($document) ? $document : $base . $html;

                return new HtmlString('<iframe sandbox="allow-same-origin" title="' . e($domain->url()) . '" style="height: 70vh; width: 100%; border: 0;" srcdoc="' . e($document) . '"></iframe>');
            });
    }

    private function siteAction(MaintenanceSiteStatusData $site): ?Action
    {
        $siteId = $site->siteId;

        return match ($site->action()) {
            MaintenanceSiteAction::Prepare => Action::make('prepare_site_' . $siteId)
                ->label(MaintenanceSiteAction::Prepare->label())
                ->icon(Heroicon::OutlinedArrowPath)
                ->color('gray')
                ->size('sm')
                ->action(fn () => $this->prepareSite($siteId)),
            MaintenanceSiteAction::EnableOverride => Action::make('enable_site_' . $siteId)
                ->label(MaintenanceSiteAction::EnableOverride->label())
                ->color('gray')
                ->size('sm')
                ->requiresConfirmation()
                ->modalDescription(__('capell-html-cache::admin.maintenance_site_enable_effect'))
                ->action(fn () => $this->enableSiteOverride($siteId)),
            MaintenanceSiteAction::DisableOverride => Action::make('disable_site_' . $siteId)
                ->label(MaintenanceSiteAction::DisableOverride->label())
                ->color('danger')
                ->size('sm')
                ->action(fn () => $this->disableSiteOverride($siteId)),
            null => null,
        };
    }

    private function refreshOverview(): void
    {
        $this->requestOverview = null;
        unset($this->cachedSchemas['content']);
        $this->cachedHeaderActions = [];
        $this->cacheInteractsWithHeaderActions();
    }

    private function prepareAction(): Action
    {
        return Action::make('prepare')
            ->label(MaintenanceGlobalAction::Prepare->label())
            ->icon('heroicon-o-arrow-path')
            ->color('gray')
            ->authorize(fn (): bool => MaintenanceCachePermissions::canManage(auth()->user()))
            ->action(function (): void {
                try {
                    PrepareMaintenanceCacheAction::run(auth()->user());
                } catch (RuntimeException $runtimeException) {
                    Notification::make()->warning()->title(__('capell-admin::outcome.not_done'))->body(FailureReason::of($runtimeException)->toHtml())->send();

                    return;
                } finally {
                    $this->refreshOverview();
                }

                Notification::make()
                    ->success()
                    ->title(__('capell-html-cache::admin.maintenance_cache_queued'))
                    ->send();
            });
    }

    private function reviewAndEnableAction(): Action
    {
        return Action::make('review-and-enable')
            ->label(MaintenanceGlobalAction::ReviewAndEnable->label())
            ->icon('heroicon-o-lock-closed')
            ->authorize(fn (): bool => MaintenanceCachePermissions::canManageGlobal(auth()->user()))
            ->requiresConfirmation()
            ->modalDescription(__('capell-html-cache::admin.maintenance_global_enable_effect'))
            ->action(function (): void {
                try {
                    EnableGlobalMaintenanceAction::run(auth()->user());
                } catch (RuntimeException $runtimeException) {
                    Notification::make()->warning()->title(__('capell-admin::outcome.not_done'))->body(FailureReason::of($runtimeException)->toHtml())->send();

                    return;
                } finally {
                    $this->refreshOverview();
                }

                Notification::make()
                    ->success()
                    ->title(__('capell-html-cache::admin.global_maintenance_queued'))
                    ->send();
            });
    }

    private function exitMaintenanceAction(): Action
    {
        return Action::make('exit-maintenance')
            ->label(MaintenanceGlobalAction::ExitMaintenance->label())
            ->icon('heroicon-o-lock-open')
            ->color('success')
            ->authorize(fn (): bool => MaintenanceCachePermissions::canManageGlobal(auth()->user()))
            ->requiresConfirmation()
            ->modalDescription(__('capell-html-cache::admin.maintenance_global_disable_effect'))
            ->action(function (): void {
                try {
                    DisableGlobalMaintenanceAction::run(auth()->user());
                } finally {
                    $this->refreshOverview();
                }

                Notification::make()
                    ->success()
                    ->title(__('capell-html-cache::admin.global_maintenance_disabled'))
                    ->send();
            });
    }

    /**
     * @return Builder<Site>
     */
    private function accessibleSitesQuery(): Builder
    {
        return SiteScope::applyForCurrentActor(Site::query(), 'id', denyWhenMissingActor: true);
    }
}
