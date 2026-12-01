<?php

declare(strict_types=1);

namespace Capell\HtmlCache\Console\Commands;

use Capell\HtmlCache\Actions\RetirePrivateApplicationRoutesAction;
use Illuminate\Console\Command;
use Throwable;

final class RetirePrivateRoutesCommand extends Command
{
    protected $description = 'When the private application routes change, clear the HTML cache and static exports and owe a whole-site edge purge. Safe to rerun; run on every deploy.';

    protected $signature = 'capell:html-cache:retire-private-routes';

    public function handle(): int
    {
        try {
            $result = RetirePrivateApplicationRoutesAction::run();
        } catch (Throwable $throwable) {
            // Fail closed: the deploy stops rather than serve private HTML it could not check.
            report($throwable);
            $this->error((string) __('capell-html-cache::cache.private_routes_failed'));

            return Command::FAILURE;
        }

        $this->info((string) ($result->cleared
            ? __('capell-html-cache::cache.private_routes_retired', ['purges' => $result->purges])
            : __('capell-html-cache::cache.private_routes_unchanged', ['purges' => $result->purges])));

        if ($result->deliveryFailed) {
            $this->warn((string) __('capell-html-cache::cache.private_routes_delivery_failed'));
        }

        if ($result->failures === [] && $result->purges === 0 && ! $result->deliveryFailed) {
            return Command::SUCCESS;
        }

        if ($result->purges > 0 || $result->deliveryFailed) {
            // The origin is clear, but the edge may still hold private HTML: the routes are still owed.
            $this->error((string) __('capell-html-cache::cache.private_routes_purge_owed', ['count' => max($result->purges, 1)]));
        }

        if ($result->failures === []) {
            return Command::FAILURE;
        }

        // Anything left behind may still be private HTML on disk: fail closed.
        $this->error((string) __('capell-html-cache::cache.private_routes_incomplete', ['count' => count($result->failures)]));

        foreach ($result->failures as $failure) {
            $this->line('  ' . $failure);
        }

        return Command::FAILURE;
    }
}
