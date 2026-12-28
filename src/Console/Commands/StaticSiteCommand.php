<?php

declare(strict_types=1);

namespace Capell\HtmlCache\Console\Commands;

use Capell\Core\Models\Language;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\HtmlCache\Support\StaticSite\StaticSiteGenerator;
use Capell\HtmlCache\Support\StoredPagesSwitch;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;
use Symfony\Component\Console\Helper\ProgressBar;

final class StaticSiteCommand extends Command
{
    protected $description = 'Generate static HTML cache files for the specified site or all sites if none is specified.';

    protected $signature = 'capell:static-site {--site=} {--internal : Render URLs through the current Laravel kernel} {--refresh : Delete affected HTML cache files before rendering}';

    private ?ProgressBar $progressBar = null;

    public function handle(): int
    {
        if (StoredPagesSwitch::extensionIsOff()) {
            $this->error((string) __('capell-html-cache::cache.off_refused'));

            return self::FAILURE;
        }

        $this->line('Starting static HTML generator' . PHP_EOL);

        $sites = $this->getSites();
        $previousInternalRequests = config('capell-html-cache.static_generation.internal_requests', false);

        if ($this->option('internal') === true) {
            config()->set('capell-html-cache.static_generation.internal_requests', true);
        }

        try {
            $sites->each(function (Site $site): void {
                (new StaticSiteGenerator(
                    site: $site,
                    refresh: $this->option('refresh') === true,
                ))->process(
                    start: function (Site $site, SiteDomain $domain): void {
                        $language = $domain->language;

                        $this->newLine();
                        $this->comment(sprintf('%s(%d) - %s', $site->name, $site->id, $language instanceof Language ? $language->name : ''));
                    },
                    prepare: function (int $total, SiteDomain $siteDomain): void {
                        $this->line(sprintf('Total URLs: %d for domain: %s', $total, $siteDomain->full_url));
                        $this->progressBar = $this->output->createProgressBar($total);
                        $this->progressBar->setFormat('%current%/%max% [%bar%] %percent:3s%% %message%');
                        $this->progressBar->setMessage('');
                    },
                    checkpoint: function (string $url): void {
                        $this->progressBar?->setMessage($url);
                        $this->progressBar?->advance();
                    },
                    end: function (): void {
                        $this->progressBar?->setMessage('');
                        $this->progressBar?->finish();
                        $this->newLine();
                    },
                    // Keeps a deploy log moving. The bar redraws without a trailing newline, so a line printed
                    // straight after it would be glued onto the redraw: on a terminal clear the bar and draw it
                    // again around the line, otherwise start the line on a fresh one.
                    progress: function (string $line): void {
                        if ($this->output->isDecorated() && $this->progressBar instanceof ProgressBar) {
                            $this->progressBar->clear();
                            $this->line($line);
                            $this->progressBar->display();

                            return;
                        }

                        $this->newLine();
                        $this->line($line);
                    },
                );
            });
        } finally {
            config()->set('capell-html-cache.static_generation.internal_requests', $previousInternalRequests);
        }

        $this->newLine();
        $this->info('Static HTML generated successfully');

        return Command::SUCCESS;
    }

    /** @return Collection<int, Site> */
    private function getSites(): Collection
    {
        $query = Site::query()
            ->with('siteDomains.language')
            ->enabled();

        if ($this->option('site') !== null) {
            $query->where('id', $this->option('site'));
        }

        return $query->get();
    }
}
