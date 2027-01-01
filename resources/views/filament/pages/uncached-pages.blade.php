<x-filament-panels::page>
    <x-filament::section>
        <p class="text-sm text-gray-600 dark:text-gray-400">{{ __('capell-html-cache::admin.uncached_scope') }}</p>
        <p class="mt-2 text-sm text-gray-600 dark:text-gray-400">{{ __('capell-html-cache::admin.uncached_metrics_gap') }}</p>
    </x-filament::section>

    <x-filament::section>
        <p class="px-3 text-sm font-medium text-gray-950 dark:text-white">
            {{ trans_choice('capell-html-cache::admin.uncached_total', $overview->total, ['count' => \Illuminate\Support\Number::format($overview->total, locale: app()->getLocale())]) }}
        </p>
        @include('capell-html-cache::filament.pages.partials.uncached-pages-table')
        <x-filament::pagination
            :paginator="$paginator"
            class="mt-4"
        />
    </x-filament::section>
</x-filament-panels::page>
