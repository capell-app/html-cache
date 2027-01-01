<?php

declare(strict_types=1);

namespace Capell\HtmlCache\Actions;

use Capell\Frontend\Support\Static\StaticPageArtifactStore;
use Capell\HtmlCache\Data\PrivateRouteRetirementData;
use Capell\HtmlCache\Models\CachedModelUrl;
use Capell\HtmlCache\Models\HtmlCachePrivateRoutePurge;
use Capell\HtmlCache\Models\StaleCachedUrl;
use Capell\HtmlCache\Support\Cache\HtmlCacheStore;
use Capell\HtmlCache\Support\Cache\PrivateRoutes\PrivateApplicationRoute;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

/**
 * Retires shared copies of private application pages when the set of private routes changes (run by deploy).
 *
 * The middleware already keeps these pages out of every cache and tells every edge not to
 * store them, so this only removes copies stored before a route became private. Cached HTML is
 * derived data, and a file name cannot be read back to every address that could have written
 * it, so nothing is inferred from file names: when the private route table differs from the one
 * last retired, every file under the page cache root and the static export root is deleted and
 * a whole-site edge purge is owed. Visitors and warming rebuild the public pages.
 *
 * It fails closed. The purge debt is recorded before anything is deleted, the roots are listed
 * again afterwards, and anything left behind is a failure that keeps the table unrecorded, so
 * the next run clears again. The edge purges are delivered inline, and any purge still owed is reported
 * so the deploy stops instead of leaving cached private HTML at the edge.
 *
 * @method static PrivateRouteRetirementData run()
 */
final class RetirePrivateApplicationRoutesAction
{
    use AsFake;
    use AsObject;

    /** The private route table the caches were last cleared for. */
    public const string FINGERPRINT_KEY = 'capell-html-cache:private-route-table';

    /** Every owed row is a whole-site purge; this labels the one row a clear reopens. */
    public const string PURGE_ALL_LABEL = '*';

    /** @var list<string> every path left in place, with the reason */
    private array $failures = [];

    public function handle(): PrivateRouteRetirementData
    {
        $this->failures = [];
        $fingerprint = $this->privateRouteFingerprint();
        $cleared = false;

        if ($this->storedFingerprint() !== $fingerprint) {
            // The debt is written before anything goes, so an interrupted run never loses it.
            $this->recordWholeSitePurge();
            $this->clearPageCache();
            $this->clearStaticExports();
            $this->forgetTracking();
            $cleared = true;

            // Only a complete clear is recorded; anything left makes the next run clear again.
            if ($this->failures === []) {
                // The origin is confirmed clear, so the edge purge may now run without refilling from it.
                HtmlCachePrivateRoutePurge::query()->whereNull('purged_at')->whereNull('cancelled_at')->whereNull('origin_cleared_at')->update(['origin_cleared_at' => now()]);
                Cache::forever(self::FINGERPRINT_KEY, $fingerprint);
            }
        }

        $deliveryFailed = false;

        // An edge purge while the origin still holds a private copy would only refill the edge from it.
        // The rows stay owed on failure, the command fails, and the schedule keeps retrying them.
        try {
            $deliveryFailed = $this->failures === [] && DeliverPrivateRoutePurgesAction::run(inline: true)['failed'] > 0;
        } catch (Throwable $throwable) {
            report($throwable);
            $deliveryFailed = true;
        }

        return new PrivateRouteRetirementData(
            cleared: $cleared,
            purges: HtmlCachePrivateRoutePurge::query()->whereNull('purged_at')->whereNull('cancelled_at')->count(),
            deliveryFailed: $deliveryFailed,
            failures: $this->failures,
        );
    }

    /**
     * Every route a GET reaches that is an application page, by domain and URI. A route whose
     * middleware cannot be read is counted as private, so it changes the table too.
     */
    private function privateRouteFingerprint(): string
    {
        $table = [];

        // Routes are matched in order, and a constraint or a public fallback decides which route an
        // address reaches, so the table is the ordered GET routing config, not just the private URIs.
        foreach (resolve(Router::class)->getRoutes()->getRoutes() as $route) {
            if ($route instanceof Route && in_array('GET', $route->methods(), true)) {
                $wheres = $route->wheres;
                ksort($wheres);
                $table[] = implode('|', [
                    PrivateApplicationRoute::is($route) ? 'private' : 'public',
                    $route->getDomain() ?? '',
                    $route->uri(),
                    json_encode($wheres, JSON_THROW_ON_ERROR),
                    $route->isFallback ? 'fallback' : '',
                ]);
            }
        }

        return hash('sha256', implode("\n", $table));
    }

    private function storedFingerprint(): ?string
    {
        try {
            $stored = Cache::get(self::FINGERPRINT_KEY);
        } catch (Throwable $throwable) {
            // An unreadable record is treated as a change: clearing again only costs regeneration.
            report($throwable);

            return null;
        }

        return is_string($stored) ? $stored : null;
    }

    /**
     * A copy reached the edge under any address, so the whole site is purged. A purge delivered
     * or cancelled earlier is owed again.
     */
    private function recordWholeSitePurge(): void
    {
        $purge = HtmlCachePrivateRoutePurge::query()->firstOrCreate(
            ['url_hash' => hash('sha256', self::PURGE_ALL_LABEL)],
            ['url' => self::PURGE_ALL_LABEL, 'tags' => [], 'attempts' => 0, 'origin_cleared_at' => null],
        );

        // One atomic statement: a new generation, owed again and not deliverable until the origin copies are
        // confirmed gone. A worker holding an earlier generation can no longer acknowledge the row.
        HtmlCachePrivateRoutePurge::query()->whereKey($purge->getKey())->update([
            'generation' => DB::raw('generation + 1'),
            'origin_cleared_at' => null,
            'purged_at' => null,
            'cancelled_at' => null,
            'attempts' => 0,
            'last_attempted_at' => null,
        ]);
    }

    private function clearPageCache(): void
    {
        try {
            $store = resolve(HtmlCacheStore::class);
            $root = $store->root();
            $result = $store->deleteAll();
            // Nobody waits for an answer here, and a private copy must be gone, not only out of reach.
            $store->deleteOutdated();
        } catch (Throwable $throwable) {
            report($throwable);
            $this->fail('page cache', $throwable->getMessage());

            return;
        }

        foreach ($result->failures() as $failure) {
            $this->fail($failure, 'could not be deleted');
        }

        // The error and maintenance pages are not route pages and stay.
        $this->failRemaining($root, HtmlCacheStore::STATIC_ARTEFACT_DIRECTORIES);
    }

    private function clearStaticExports(): void
    {
        try {
            $root = resolve(StaticPageArtifactStore::class)->root();
        } catch (Throwable $throwable) {
            report($throwable);
            $this->fail('static export', $throwable->getMessage());

            return;
        }

        if (! is_dir($root)) {
            return;
        }

        foreach ($this->entries($root) as $entry) {
            $path = $root . '/' . $entry;

            try {
                // A link is removed itself; its target is never followed.
                is_dir($path) && ! is_link($path) ? File::deleteDirectory($path) : File::delete($path);
            } catch (Throwable $throwable) {
                report($throwable);
            }
        }

        $this->failRemaining($root, []);
    }

    private function forgetTracking(): void
    {
        foreach ([CachedModelUrl::class, StaleCachedUrl::class] as $model) {
            if (Schema::hasTable((new $model)->getTable())) {
                $model::query()->delete();
            }
        }
    }

    /**
     * Confirms by listing the root again: every entry still there, other than the kept
     * top-level directories, is a failure named by its path.
     *
     * @param  list<string>  $keep
     */
    private function failRemaining(string $root, array $keep): void
    {
        if (! is_dir($root)) {
            return;
        }

        foreach ($this->entries($root) as $entry) {
            if (! in_array($entry, $keep, true)) {
                $this->failLeaves($root . '/' . $entry);
            }
        }
    }

    private function failLeaves(string $path): void
    {
        if (is_dir($path) && ! is_link($path)) {
            $entries = $this->entries($path);

            if ($entries === []) {
                $this->fail($path, 'could not be deleted');
            }

            foreach ($entries as $entry) {
                $this->failLeaves($path . '/' . $entry);
            }

            return;
        }

        $this->fail($path, 'could not be deleted');
    }

    /**
     * @return list<string>
     */
    private function entries(string $directory): array
    {
        clearstatcache();
        $entries = @scandir($directory);

        if ($entries === false) {
            $this->fail($directory, 'directory could not be read');

            return [];
        }

        return array_values(array_diff($entries, ['.', '..']));
    }

    private function fail(string $path, string $reason): void
    {
        $this->failures[] = $path . ' (' . $reason . ')';
    }
}
