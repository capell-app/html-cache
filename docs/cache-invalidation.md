# HTML Cache Invalidation

HTML Cache stores cached HTML files, an index of which models were seen while rendering each URL, and optionally a stale URL queue for scheduled refreshes. Clear or refresh both when a package changes content that may already be cached.

## Invalidation Modes

The default invalidation mode is `instant`: a model or routing change takes the affected cached files away in the process that saved it, after its transaction is committed and before the answer is sent. It never waits for a queue worker. Work for one save is done once, however many records it touched.

A request clears page by page for one second at most, all its saves together (40 seconds in a command or a queued job), so that nobody waits longer than two seconds for an answer. When that is not enough, or a page cannot be cleared, the whole store is taken away in one step: its directories are renamed to `~outdated-*`, which no address reaches. They are deleted after the answer where the server can send it first, and otherwise by the daily clean-up or the next clear. A clear of one site, such as after a menu or layout change, takes only that site's pages away in that step; a site that shares its host loses its pages too, and a site that answers at any host needs the whole store cleared. Only making pages again is left to a worker, or to the next visit.

An address whose host the application does not trust, such as that of a domain that is switched off, is passed over and logged once a day. Pages still stored for that host are taken away, and every other page of the record is cleared as usual.

A site-wide change from a queued job or a command, such as new critical CSS, still marks pages as stale instead when a worker is known to run and `origin_stale_while_revalidate` is on. A change that a person saves in the browser never does.

Enable scheduled invalidation with:

```env
CAPELL_HTML_CACHE_INVALIDATION_MODE=scheduled
CAPELL_HTML_CACHE_INVALIDATION_SCHEDULE=everyFiveMinutes
CAPELL_HTML_CACHE_INVALIDATION_BATCH_SIZE=100
CAPELL_HTML_CACHE_PROCESSING_TIMEOUT_MINUTES=15
CAPELL_HTML_CACHE_RETRY_BACKOFF_MINUTES=5
CAPELL_HTML_CACHE_MAX_ATTEMPTS=5
```

In `scheduled` mode, model changes insert rows into `stale_cached_urls` instead of deleting cached files immediately. The scheduler runs `capell:html-cache:process-stale` on the configured cadence, renders fresh HTML through the Laravel kernel, and atomically replaces the existing cache file only after the refreshed response is safe and cacheable.

Site-domain scheme, host, path, site, and language mutations clear the full cache right after commit, even in scheduled mode. Those changes can make the old file path or public URL unsafe to serve while waiting for the next scheduled refresh cycle.

Private SiteSpec repair is a synchronous security boundary. When Core dispatches
`Capell\Core\Events\SiteSpecPrivacyRepaired` with its `SiteSpecPrivacyRepairData`
(`siteIds` and `domains`), HTML Cache immediately clears the entire page-cache
store through its publication guard, removes the dependency index, and awaits a
complete purge by the configured package edge driver. This deliberately evicts
other sites too: dependency registration may still be queued, and historical
domain, port, query and fragment files may have no index entry identifying their
site. Publication fencing prevents renders started before repair from restoring
those files. Neither stopped workers nor pending scheduled invalidation delays
this withdrawal. Pending stale rows may subsequently regenerate from the repaired
database state.

Origin deletion and edge purge failures propagate to Core without marking the
repair complete. Retrying performs the edge purge again even if the previous
attempt already removed every origin file. Normal full clears retain their
queued after-commit edge purge; this listener calls
`ClearAllHtmlCacheAction::run(awaitEdgePurge: true)`. The listener is registered
only when Core provides the event class.

Route/structure model creates and deletes still trigger broad invalidation because they can change public URL resolution. Non-route model creates and translation updates use the dependency index instead: only cached URLs that previously recorded that model are cleared in `instant` mode or marked stale in `scheduled` mode. This avoids cold-starting the full cache when a leaf record is created.

Domain non-resolution is treated as an obsolete-domain policy, including preview-excluded domains and temporarily disabled sites. If a stale URL no longer resolves to an enabled site domain, the processor treats that as confirmation that the old public cache entry is obsolete. While caching and cache writes are enabled, it deletes the old cache files and removes matching `cached_model_urls` rows; otherwise it leaves the artefacts intact and the refresh retryable.

## When The Extension Is Off

Off means no stored copy is read or written, and none is left for a web server to read without PHP. What removes the
files depends on how the extension was turned off:

| How it was turned off                                                                           | What removes the stored copies                                                                                                                                                                              |
| ----------------------------------------------------------------------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `capell:extension-uninstall`, with or without `--delete-package`, or **Uninstall** in the admin | The uninstallation itself, before it reports success. The CDN purge is awaited.                                                                                                                             |
| **Disable** in the admin                                                                        | The clean-up after that request, or after the next one. The CDN purge is queued.                                                                                                                            |
| `CAPELL_HTML_CACHE=false`                                                                       | The clean-up after the next request or command that boots with the setting. Maintenance pages stay, because the extension still renews them.                                                                |
| Downloaded and never installed                                                                  | The clean-up after the next request, if files are there.                                                                                                                                                    |
| `composer remove` by hand                                                                       | Core, when Composer runs `package:discover`. This needs a Core that knows `storage/framework/capell-public-files`; with an older one, uninstall the extension first or delete `public/page-cache` yourself. |

The clean-up after a request looks at the names in one directory and does nothing else when no copy is there. When the
database cannot say whether the extension is on, stored pages are still served and nothing is deleted.

Only directories this package makes are deleted: one per scheme and host, `~port-*`, `error` and `maintenance`. Other
files in `public/page-cache` stay. If a lockdown moved the live copies aside, those go too.

A removal that fails names the files that are left, and is reported at most once a minute. Run
`php artisan capell:html-cache:clear` when the cause is fixed.

## Clear One Origin Immediately

Call `Capell\HtmlCache\Actions\ClearCurrentOriginHtmlCacheAction::run()` to
clear the current HTTP request origin before returning. It clears cached pages
and fragment metadata for that scheme, host and port under the publication fence.
Static error and maintenance pages stay available. The action can clear dormant
files while caching is disabled if the HTML Cache service provider has bound
the page cache. It returns `false` when the binding or origin directory is
absent. Filesystem failures propagate to the caller.

## Cache Root Layout

An absent port, port 80 and port 443 retain the existing layout byte for byte,
regardless of perceived scheme or whether the port is an integer or string:
`http.example.test` and `https.example.test`. Homepage files remain `pc__index__pc.html`; `/form` remains
`form.html`, with `form.404.html` for a cached 404. This is a compatibility contract:
nginx reads these files directly using a configured scheme/host root, for example
`set $capell_page_cache_root /page-cache/https.capell.app`, followed by
`try_files $capell_page_cache_root/pc__index__pc.html` or
`$capell_page_cache_root$uri.html` before falling back to PHP. The maintained
web-server rules for this layout (the per-origin root, the bypass list, the keys only
PHP can compute, and the fact that a file served from disk skips the
`filesystem_ttl_seconds` check) live in Core's
[Web server configuration](https://github.com/capell-app/capell/blob/main/docs/operations/web-server.md#serving-the-static-html-cache);
this guide describes the layout and does not repeat those rules.

Only other ports add a separate top-level component, for example
`~port-8080/http.example.test/form.html` or `~port-8443/https.example.test/form.html`.
A standard scheme/host root can never match this component. Request ports come from the effective origin, including
forwarded headers only when the proxy is trusted. Domain-relative paths use the
configured site-domain origin, including its port. Eligibility diagnostics select
the inspected origin only for non-standard ports; standard-port diagnostics retain
their historical ambient request root, including cross-scheme inspections. Historical
domain overrides still identify their owning scheme/host; the URL supplies the
serving port.

A trusted proxy can serve the site under a folder and name it in `X-Forwarded-Prefix`. Pages under such a folder are made
for each visit and not stored, because a stored page is filed under its address without that folder. A proxy that sends
no folder, or only `/`, changes nothing.

Stale and static warmers retain a Host port only for non-standard ports. Both 80
and 443 retain the historical bare Host header, even across schemes, and therefore
retain the scheme's effective request port and site-selection behaviour. For
non-standard ports, refresh publication derives the current request key
even when an old stale row stores a root from before port isolation, and does not
overwrite standard-port HTML. Standard ports publish to the stored path unchanged,
including historical keys and domain aliases. Port-only domain saves retain the
existing site-surrogate invalidation; they do not add a full clear. Domain invalidation does not automatically warm pages:
the next cacheable request rebuilds a cleared entry. Exact purges stay inside the
resolved origin root. URL hashes and stale keys already retain ports; withdrawal counters deliberately fence every port and query
variant of a host/path, and the publication generation remains shared by the disk.

Broad model and page-surrogate clears discover sibling port roots on disk as well
as indexed URLs, so a queued dependency-registration job cannot leave another
port's copy readable. Site-surrogate clearing also removes matching non-standard
domain directories, including mounted site paths, when pages have no model index.
It fences in-flight publication even before an origin directory exists. For
standard-port domains, it also removes unindexed pages and their fragment sidecars
under the site's mount, preserving pages owned by another site's nested mount.
This includes theme activation through Core's site-surrogate invalidation event:
public HTML without recorded model dependencies must not retain the previous theme.
Exact URL clears still preserve neighbouring ports. Native URL deletion strips the complete domain root
before checking descendants: a port root has two components, not one.

Publication and generic filesystem operations verify the resolved target or its
deepest existing ancestor against the resolved cache root before creating
directories, writing or deleting. Pre-existing symlinks cannot redirect those
operations outside the disk; tracked URL deletion additionally refuses symlinked
descendants within its owning domain.

## Stored Keys And Exact Clearing

Relative stored keys are unchanged. Allow-listed query parameters and the `X-Fragment` marker still share one `~<16-hex>` hash; requests without either use the canonical filename without a hash. Existing standard-port full-response and combined-fragment files remain readable after upgrade. Non-standard ports use the isolated roots above. Publication does not add a separate `~f` fragment suffix.

URL clearing and retirement reconcile current keys with historical row and index paths, removing HTML, 404 files and fragment sidecars within the owning site/domain directory. Stored paths cannot cross the cache root or follow symlinks. When historical ownership cannot be resolved, explicit clears delete the selected tracking rows and purge the edge URL, skip filesystem deletion, and return false; observer and job callers do not throw or guess a filename. Artefacts attributable to a URL through its request key, `cached_model_urls`, or recorded `stale_cached_urls` paths are cleared exactly. Recorded neighbours, including other query variants, retain their files byte-for-byte and their index rows. Independently keyed `~f` fragment artefacts, where present, are also attributable to their query variant.

### Conservative Eviction Of Unattributable Legacy Artefacts

The narrow exception is an unrecorded `~<16-hex>` HTML or 404 filename (or its fragment sidecar) on the same page path in the same site/domain. Legacy fragment files and untracked full-response query-variant files share this opaque form: their names cannot distinguish the two or recover their URL ownership. Both are conservatively evicted, because over-eviction only costs regeneration and retaining stale content is unsafe.

For example, clearing `/page?page=2` also removes an **untracked** `/page?page=3` full response and its sidecars. A **tracked** `/page?page=3` survives byte-for-byte. The canonical `/page` entry has no hash and always survives that query-variant clear, even without tracking. Other page paths, sites and domains remain outside the exception.

Request-specific fragment retirement clears the selected attributable fragment, subject to this same legacy exception. URL-wide retirement and CLI clearing remove the URL's attributable fragment family through the shared deletion Action. URLs without a safe cache key bypass retirement and are not queued for refresh.

Middleware checks deterministic origin policy before rejecting unsafe shared HTML, synthetic responses, non-HTML fragments or incomplete capture data. Retirement uses the original response directives, accepts only 2xx/301/308, preserves the same key/site/domain scope and honours inline edge-purge suppression. Disabled caching prevents automatic retirement. Stored key derivation remains independent of cache enablement so explicit clears can still remove existing pagination variants within their exact scope. Visitor bypasses cannot retire anonymous entries. Failed fragment rendering, publication/write failures preserve previous artefacts because they do not establish a lasting policy change; an incomplete capture with otherwise eligible output also preserves them. A cacheable 404 refresh publishes the new error HTML and removes the previous 200 HTML and its sidecar. Cache hits and coalescing retries have no new origin policy to inspect. Every middleware path records an explicit origin decision; consumers never infer retirement from headers rewritten outside that boundary. Published HTML is accepted even when outer middleware rewrites Cache-Control or Content-Type. Fragment-capture and cookie-stripping helper returns rejoin the miss path; response-header returns occur after retirement checks and cannot turn middleware-added privacy into a retirement reason.

Failed refreshes retry after the configured backoff until `max_attempts` is reached. Rows that keep failing are marked `exhausted` instead of being retried forever. Their previous artefacts remain available because transient failures do not justify eviction. The package health diagnostic fails while exhausted rows exist; inspect `last_error`, repair the cause, then mark the URL stale again or explicitly clear it. Deterministic ineligibility discovered during a refresh — such as a configured bypass path, a package that blocks shared caching, a redirect, a deleted page that answers 410, a closed one that answers 401 or 403, or a page that Access Gate keeps out of the store — is marked `not_applicable` and is not retried. Transient failures remain `failed`/`exhausted` and continue to signal an unfinished refresh.

A page that holds a Livewire component and no Livewire script is never stored: the first visitor would have a working form and everyone after them a dead one. Its reason is `livewire_runtime_missing`. A copy stored in that state by an earlier release counts as not stored, so the next visit makes the page again, and a refresh that cannot give it the script removes the copy.

Every successful URL clear or stale refresh also queues an edge purge. A full local clear and global maintenance transitions queue a complete edge purge. Where no queue worker has been seen in the last two minutes, the purge is sent to the CDN after the answer as well; the job stays and repeats it when a worker starts. Purge failures retry independently, so a temporary CDN API failure does not roll back the origin cache operation.

## Pages Behind A Gate That Opens Or Closes On A Schedule

A web server reads a stored file without asking Laravel, so the file cannot end by itself at a set time. While an Access Gate area of the site still has an opening or closing time ahead, no page of that site is written to disk, and saving the area removes the files that were there.

The open pages of the site still go out to browsers and CDNs. Their `max-age` and `s-maxage` end at least a second before the next opening or closing, and `must-revalidate` allows no use after that. In the last second, or when a rule or the content changes while a page is made, it is sent `private, no-store`.

These pages are not in the URL index, so a change is not always purged from a CDN: a new text, menu or list can show up to ten minutes late there (`s-maxage`, 600 seconds by default). `php artisan capell:html-cache:clear <slug>` purges one address at once. A page that is unpublished or deleted in that time purges the whole CDN, and so does a change to an area or a site lock.

A page behind an area is never stored, also not at an address on the area's public allowlist or before its gate opens. It goes out `no-store`. Once the closing time has passed, it is stored like any other page. A refresh that finds the gate's mark removes the stored copy and finishes the row as not applicable, with the reason `access_gated`.

## Cold Requests And Origin Refreshes

Cold requests coalesce behind a bounded cache-lock wait when cache writes are
enabled. A contender rechecks eligible cached HTML after waiting; if none is
available and a cache write is still expected, it receives a translated `503`
response with `Retry-After` and `private, no-store`. A process-held render lock
prevents overlapping renders when the cache lease expires. These persistent lock
files sit beside the publication lock, outside the page-cache tree; do not unlink
them while workers are running. Shared page-cache nodes must share this lock
directory too. An unavailable render lock is reported and the request renders
normally without coalescing; publication safety checks still apply.

If the owner finishes without writing cacheable HTML, a short per-URL negative
marker lets waiting and subsequent requests render normally. This covers private
or cookie-bearing responses, redirects, server errors and rejected cache writes.
`CAPELL_HTML_CACHE_COALESCING_UNCACHEABLE_SECONDS` controls the marker lifetime
(default 5 seconds, minimum 1). After expiry, the next miss can try coalescing
again. The marker stores no response bytes and does not change cache eligibility.

PHP-served cache hits schedule a unique origin-refresh job, with at most one
scheduling attempt per URL per cooldown (default 30 seconds). A continuously hot
URL can therefore schedule one job every cooldown even when it is already fresh;
the worker checks whether a stale row needs refreshing. No stale-row query or
full render runs during request termination. Set
`CAPELL_HTML_CACHE_ORIGIN_SWR_CONNECTION` to a
durable `database`, `redis`, `sqs` or `beanstalkd` connection, or leave it unset to
use the default queue connection. The worker must have access to the same
page-cache files as the web node. Sync, deferred, background and failover
connections leave regeneration to `capell:html-cache:process-stale`; they never
run the refresh inline. `CAPELL_HTML_CACHE_ORIGIN_SWR_DISPATCH_INTERVAL_SECONDS`
controls the scheduling interval.

If a worker dies while holding the job's unique lock, new jobs for that URL can
remain suppressed until the lock expires. Its lifetime is
`invalidation.processing_timeout_minutes` (default 15 minutes), measured from
lock acquisition. `capell:html-cache:process-stale` still covers the durable stale
row independently of that job lock, subject to claim expiry and retry backoff.

Broker failures retain the stale bytes, cooldown and unclaimed durable stale row
for a later hit or the stale processor. Hit-telemetry delivery failures are also
reported without interrupting stale serving. Claim expiry, retry backoff and
publication fencing are applied by the existing refresh action in the queue worker.

Hit-telemetry flush jobs now use `beforeCommit()` instead of `afterCommit()`.
Their counters are buffered in cache and do not depend on an enclosing database
transaction committing. Immediate dispatch keeps broker failures inside the
telemetry Action's reporting boundary; a deferred after-commit dispatch could
throw later, outside that boundary, and interrupt an otherwise valid cached
response or its origin-refresh scheduling.

## Preventing Publication After Invalidation

Cache misses capture a publication generation before rendering. Hard URL,
directory and full-cache deletions advance that generation under the same POSIX
file lock used for publication. A render that started before deletion cannot
restore the deleted HTML or its fragment metadata. Rendering and minification
run outside the lock; only publication and deletion hold it. Existing cache
hits do not acquire the publication lock.

The generation is shared by the entire cache root, so an unrelated hard clear
also rejects an in-flight miss. The completed response remains readable but is
marked `private, no-store`; the next request can render and cache current data.
Failure to read or acquire the publication guard also refuses the write and
shared response caching. Invalidation failures throw rather than reporting a
successful clear.

The normal middleware and stale-refresh Action capture automatically. Custom
renderers calling `PageCache::cache()` must call
`HtmlCachePublicationGuard::capture($request)` **before rendering**, then pass
that same request to the writer and check its boolean result. A missing or
failed pre-render capture rejects publication; the writer never creates a
replacement token after rendering. `WriteRefreshedHtmlCacheFileAction` likewise
requires the original request as its third argument.

The default lock file lives under `storage/framework/cache/html-cache-publication`,
outside the page-cache tree, so clearing cached files cannot replace its inode.
For shared page storage, configure `CAPELL_HTML_CACHE_PUBLICATION_LOCK_PATH` to
the **same persistent, POSIX-lock-capable file on every web and queue node**,
outside the page-cache directory. Setting `shared_page_cache=true` without this
path refuses publication and raises an error on invalidation. A node-local
lock path does not coordinate shared storage.

## Read-only Consequence Planning

`ResolveCachedUrlsForModelAction::run($model)` returns distinct tracked URLs plus a page's current `PageUrl` URLs, matching instant model invalidation. It also accepts a morph class and model key. For scheduled model invalidation, pass `includePageUrls: false`: that path marks only already-tracked URLs stale, so including untracked page URLs would overstate the planned work.

`ResolveCachedUrlsForSurrogateKeysAction::run($keys)` returns the distinct union selected by page and site surrogate keys, including page URL fallbacks. Use this separately when the save emits surrogate-key invalidation; that path still clears immediately in scheduled mode. Its `pageIds()` and `siteIds()` methods let the clearing Action retain its existing page-first execution and subsequent pass over the site's addresses.

A site key clears each address of the site once, however many records its page shows, and removes the address's index rows together. The site is fenced once, before anything is deleted, so a page made from then on is stored while the rest is still being cleared. An address that cannot be cleared does not keep the others: they are cleared, then the first reason is reported and the whole store is taken away. A clear that an earlier version queued works for at most 40 seconds, then queues the rest behind the jobs that already wait.

Both resolvers only read the current dependency index and page routes. They do not delete cache files, write stale rows, queue refreshes, or enact invalidation. Callers should resolve an explicit preview on demand and apply the save path's actual invalidation mode; URL selection alone does not imply that regeneration is scheduled.

## Deployment Topology And Purge Reach

HTML Cache supports two production topologies:

1. One web node with a local `page_cache` disk.
2. Multiple web or queue nodes mounting the same shared POSIX `page_cache` directory.

An `http` or `cloudflare` purge driver adds edge purging to either topology; it does not replace shared origin storage. Multiple web nodes with separate node-local `page_cache` directories are unsupported whatever the purge driver: a clear job deletes files only from the node that runs it, and the edge purge then empties the CDN, so the next edge miss can be answered from another node's stale copy of the withdrawn page.

Declare the topology so Diagnostics can detect this unsafe combination:

```env
CAPELL_HTML_CACHE_WEB_NODE_COUNT=2
CAPELL_HTML_CACHE_SHARED_PAGE_CACHE=false
```

Set `CAPELL_HTML_CACHE_SHARED_PAGE_CACHE=true` only when every web and queue node mounts the same POSIX directory. The **HTML Cache: cache clearing configured for every server** health check fails when more than one web node is declared while `page_cache` is local and shared storage is not acknowledged, and it says so explicitly when an edge purge driver is configured on top of node-local storage. With `CAPELL_MULTI_NODE=true` the package also refuses to boot in that state instead of leaving unpurgeable cached pages behind.

The `stale_cached_urls` table is not a cross-node purge journal. Scheduled invalidation runs `capell:html-cache:process-stale` with `onOneServer()`, and each row has one global claim and processed state. It safely regenerates one shared cache entry, but it cannot make every node consume the same deletion. A correct per-node journal would require stable node identities, membership and retirement rules, per-node acknowledgements, and bounded retention; do not treat scheduled mode as a workaround for node-local multi-node storage.

## Private Application Routes

A route whose middleware includes `frontend.application` (Core's `ResolveApplicationPageContext`, however it is reached: alias, group or class) is private for every visitor. The middleware never reads it from the page cache, never writes it, and sends `Cache-Control: private, no-store` with `CDN-Cache-Control`, `Cloudflare-CDN-Cache-Control` and `Surrogate-Control` set to `no-store`. A response Core marks private on any other route gets the same headers and skips the cache, but its URL is not treated as private for other visitors.

No request ever evicts or purges a shared copy. Copies stored before a route became an application page are removed by `capell:html-cache:retire-private-routes`. Run it on every deploy, after migrations; it is safe to rerun.

Cached HTML is derived data, and a cache or export file name cannot be read back to every address that could have written it, so the command infers nothing from file names. It compares the private route table (every GET route whose middleware includes the application middleware, by domain and URI) with the table it last cleared for. A route whose middleware cannot be read counts as private, and reading it never changes the shared route. When the table has changed, or no record of it can be read:

- it records a whole-site edge purge in `html_cache_private_route_purges` before deleting anything, so an interrupted run never loses it;
- it deletes every file under the page cache root (except the `error` and `maintenance` pages) and every file under Frontend's static export root (`capell-frontend.static_artifacts_path`, which may be served publicly), removing symbolic links without following them, and drops the `CachedModelUrl` and `StaleCachedUrl` tracking rows;
- it lists both roots again afterwards. Anything still there, a fragment sidecar included, is printed with its path and the command exits non-zero, so the deploy fails. An incomplete clear is not recorded, so the next run clears again;
- visitors and warming rebuild the public pages. Static exports are not rebuilt by warming: regenerate them after a deploy that cleared them.

While the table is unchanged the command clears nothing and only delivers purges still owed.

`DeliverPrivateRoutePurgesAction` sends each owed whole-site purge straight to the provider, and only a confirmed purge marks its row `purged_at`. A refused purge is retried with backoff and, after that, by the scheduled `capell-html-cache:deliver-private-route-purges` run every five minutes; a queue outage leaves the row owed for that run. The `no-store` headers stop new copies being stored at the edge.

## Personalised Route Bypass Examples

The package defaults cannot know application-specific routes, cookies, or request headers. Configure every shared URL whose response varies by visitor state, for example:

```php
'bypass' => [
    'paths' => ['/cart', '/cart/*', '/account/*', '/checkout/*'],
    'cookies' => ['currency_*', 'customer_segment'],
    'headers' => ['Accept-Language', 'X-Geo-Country'],
],
```

Use only the rules your application needs. A header rule bypasses caching whenever that header is present; it does not create a cache variant.

## Cloudflare

Cloudflare does not cache HTML by default. Configure a Cloudflare Cache Rule that makes the intended anonymous public routes cache eligible, while bypassing admin, account, preview, signed, personalised, and cookie-varying routes. Capell emits `Cache-Control` and `Cache-Tag` headers on cacheable responses. `Surrogate-Key` is withheld from public responses unless `CAPELL_HTML_CACHE_EXPOSE_SURROGATE_KEY` is true, because most CDNs forward it to visitors; purges are unaffected.

### Production cache rule

The `capell.app` zone uses an active Cache Rule named `Capell anonymous public HTML`. It is deliberately narrower than "all requests":

```text
(http.host eq "capell.app" and http.request.method in {"GET" "HEAD"} and not starts_with(http.request.uri.path, "/admin") and not starts_with(http.request.uri.path, "/api") and not starts_with(http.request.uri.path, "/livewire") and not starts_with(http.request.uri.path, "/filament") and not starts_with(http.request.uri.path, "/login") and not starts_with(http.request.uri.path, "/logout") and not starts_with(http.request.uri.path, "/register") and not starts_with(http.request.uri.path, "/account") and not starts_with(http.request.uri.path, "/checkout") and not starts_with(http.request.uri.path, "/billing") and not starts_with(http.request.uri.path, "/up") and not http.cookie contains "capell-session=")
```

Use these rule settings:

- **Cache eligibility:** Eligible for cache.
- **Edge TTL:** Use the origin `Cache-Control` header when present; bypass cache when it is absent.
- **Browser TTL:** Respect origin TTL.
- **Cache key:** Keep Cloudflare's default query-string behaviour. Capell rejects unsafe or unknown variants at the origin.

Do not replace the Edge TTL policy with "ignore cache-control". Capell relies on `private`, `no-store`, and `no-cache` to keep authenticated, signed, preview, personalised, and otherwise unsafe responses out of the shared edge cache. The path and session-cookie conditions are an additional guard, not a replacement for the origin response policy.

After deploying or changing the rule, make two anonymous requests to a public page. The first response should normally be `MISS`; the second should be `HIT` and include an `Age` header. An excluded or private route must remain `DYNAMIC` or `BYPASS`:

```bash
curl -sS -D - -o /dev/null https://capell.app/ \
    | rg -i '^(cache-control|cf-cache-status|age):'
curl -sS -D - -o /dev/null https://capell.app/ \
    | rg -i '^(cache-control|cf-cache-status|age):'
curl -sS -D - -o /dev/null https://capell.app/login \
    | rg -i '^(cache-control|cf-cache-status|age):'
```

The production check on 18 July 2026 returned `MISS` then `HIT` for `/` and `/pricing`. `/login` returned `Cache-Control: no-cache, private` and `CF-Cache-Status: DYNAMIC` on both requests.

Use the native Cloudflare purge adapter:

```env
CAPELL_HTML_CACHE_PURGE_DRIVER=cloudflare
CAPELL_HTML_CACHE_PURGE_REQUIRED=true
CAPELL_HTML_CACHE_PURGE_TOKEN=your-zone-cache-purge-token
CAPELL_HTML_CACHE_CLOUDFLARE_ZONE_ID=your-32-character-zone-id
```

The API token requires Cache Purge permission for the configured zone. URL purges are the precise baseline for page invalidation; cache tags are used for broader site, language, page, and extension invalidation. Every cached response also carries a `url-` tag shared by its query variants, so clearing one URL purges that URL, its `url-` tag and, for a page, its `page-` tag. It never purges the `site-` or `lang-` tags every response carries; a site or language invalidation sends those once for the whole site.

Edge objects cached before the `url-` tag existed do not carry it, so a URL clear cannot reach their query variants until they are refetched. Rolling this out therefore requires one full edge purge after the deploy; the site deploy's final edge-purge step performs it. After that purge every edge object carries the new tags.

URL clears and retirements send their `url-` and `page-` tags only when tag purges can be paced: a configured throttle, a shared store with atomic locks and a queue worker. Without pacing (the sync queue or an unshared store) they are sent as URL-only purges, which use the provider's much larger URL allowance, and one warning per hour records that their tags were skipped. Explicit site, language and maintenance tag purges are still sent. When an invalidation contains both, the adapter sends both operations and treats either failure as a failed purge. Run `capell:html-cache:edge-purge:verify --driver=cloudflare` during deployment to validate the selected driver and credential presence without transmitting the token or purging content. Do not configure Cloudflare to cache responses marked `private`, `no-store`, or `no-cache`, or responses that set personalised cookies.

### Pacing queued edge purges

Queued purges for the Cloudflare and HTTP drivers do not call the provider one job at a time. Each purge joins its zone's pending set, deduplicated, and a single drain job per zone sends the set after `coalesce_window_seconds`, in batches of at most `max_urls_per_request` URLs or `max_tags_per_request` tags. A token bucket shared through the cache store caps the requests for the whole zone at `requests_per_second` with a `burst`, so parallel queue workers cannot burst together.

The configured rate is a ceiling. A 429, a 503 with `Retry-After`, or a response reporting no remaining rate limit halves the learned rate (`decrease_factor`) and pauses the zone for the provider's `Retry-After` or rate-limit reset (`default_retry_after_seconds` when it gives none, capped at `max_retry_after_seconds`). Every `increase_after_successes` successful requests raise it by `increase_step` until it reaches the ceiling again. The learned rate is kept in the cache for `learned_rate_ttl_seconds`, so restarts and deploys start from the rate the provider last accepted. A throttled or failed drain job finishes and dispatches its successor for that wait, so a burst does not fill `failed_jobs` and waiting never runs into a retry deadline. A batch the provider refuses as a bad request (400, 413, 414 or 422) is split in half until the offending URL or tag is isolated, so its batch-mates are still purged; that single entry moves behind the other pending purges and is dropped after `max_batch_failures` refusals, with an error-level log entry and a warning in Site Health. The warning clears when that URL or tag is purged successfully, after any successful full-zone purge (queued or direct, such as `capell:html-cache:clear`), or `dropped_record_ttl_seconds` after the last drop. Refused credentials (401 or 403), outages and network errors never drop anything: the drain backs off and logs an error for credentials. A drain job that really fails gives up its claim so the next purge starts a new drainer.

When sending the pending set would take more than `escalate_pending_threshold` provider requests (default 50; each request carries up to `max_urls_per_request` URLs or `max_tags_per_request` tags, both 100 by default, Cloudflare's per-request limit), or the oldest has waited `escalate_after_seconds`, the pending set is replaced by one full-zone purge if `escalate_to_full_purge` allows it. Provider status, the learned rate, and escalations are written as structured log entries on `log_channel`, and the Site Health check "HTML Cache: edge purge pacing" reports the learned rate, the pending backlog and any provider pause.

```dotenv
CAPELL_HTML_CACHE_PURGE_THROTTLE=true
CAPELL_HTML_CACHE_PURGE_THROTTLE_STORE=redis
CAPELL_HTML_CACHE_PURGE_REQUESTS_PER_SECOND=2
CAPELL_HTML_CACHE_PURGE_BURST=5
CAPELL_HTML_CACHE_PURGE_ESCALATE_PENDING_THRESHOLD=50
```

The pacing store must support atomic locks and be shared by every queue worker. With the array or null store, the sync queue or a queue driver built on it (deferred, background), or a driver without a rate-limited zone, queued purges are sent directly as before. Synchronous purges, such as a deployment's awaited full-zone purge, are always sent directly.

The `page_cache` disk must expose local filesystem paths because refreshes use atomic file replacement. Use a local disk for a single web node or a shared POSIX filesystem mounted by every web and queue node. Object-storage disks are not supported. Site Health reports an error when the disk cannot provide local paths; the deployment-topology check separately reports unsafe multi-node purge configuration.

## Main Actions

| Action                              | Use it when                                                                  |
| ----------------------------------- | ---------------------------------------------------------------------------- |
| `ClearCachedUrlAction`              | You know the public URL that should be removed from the cache.               |
| `ClearCachedPageUrlsAction`         | You have a collection of URLs and want a simple count of cleared entries.    |
| `ClearCachedUrlsForModelAction`     | You changed one model and want to clear every cached URL that referenced it. |
| `MarkCachedUrlStaleAction`          | You know a URL should be refreshed on the next scheduled cycle.              |
| `MarkCachedUrlsForModelStaleAction` | You changed one model and want scheduled mode to refresh indexed URLs.       |
| `MarkAllCachedUrlsStaleAction`      | Broad routing/domain changes should queue all indexed URLs as stale.         |
| `ProcessStaleHtmlCacheAction`       | Process pending stale URLs and atomically refresh their cached HTML.         |
| `RecordCachedModelUrlsAction`       | A render pass knows which models contributed to a cached URL.                |
| `GenerateStaticSiteAction`          | A full static generation run is needed for one `Site`.                       |
| `GenerateStaticSitesAction`         | Static generation should run for all selected sites.                         |

The admin cache map reads `cached_model_urls`; it does not scan public HTML on every request. If a package renders model-backed content but never records dependencies, cache invalidation can only work by URL.

## Clear One URL

```php
use Capell\HtmlCache\Actions\ClearCachedUrlAction;

ClearCachedUrlAction::run('https://example.test/about', refresh: true);
```

`refresh: true` dispatches `Capell\Core\Actions\VisitUrlAction` after the file and index rows are removed. Use it only when the URL should be warmed immediately.

## Clear Every URL For A Model

```php
use Capell\HtmlCache\Actions\ClearCachedUrlsForModelAction;

$cleared = ClearCachedUrlsForModelAction::run($article, refresh: false);
```

This looks up rows where `cacheable_type` matches `$article->getMorphClass()` and `cacheable_id` matches the model key. If the model was never recorded with `RecordCachedModelUrlsAction`, the action returns `0`.

## Record Dependencies During Rendering

```php
use Capell\HtmlCache\Actions\RecordCachedModelUrlsAction;

RecordCachedModelUrlsAction::run($url, [
    $article->getMorphClass() => [$article->getKey()],
    $author->getMorphClass() => [$author->getKey()],
]);
```

`RecordCachedModelUrlsAction` resolves the site domain and path from the URL, upserts the current dependencies, and removes stale dependencies for the same URL hash.

## Configuration

| Key                                                            | Purpose                                                                                                                                                   |
| -------------------------------------------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `capell-html-cache.enabled`                                    | Turns HTML cache behaviour on or off.                                                                                                                     |
| `capell-html-cache.write_enabled`                              | Allows cache writes. Disable this when investigating output safety.                                                                                       |
| `capell-html-cache.minify_html`                                | Controls minification before writing cached HTML.                                                                                                         |
| `capell-html-cache.cache_ttl`                                  | Backward-compatible source for shared HTTP cache age when no explicit `shared_max_age` is configured.                                                     |
| `capell-html-cache.filesystem_ttl_seconds`                     | Hard expiry backstop for filesystem entries; `0` disables time-based expiry.                                                                              |
| `capell-html-cache.error_pages.max_files_per_host`             | Maximum cached `.404.html` files per host cache root; `0` disables cached 404 writes.                                                                     |
| `capell-html-cache.error_pages.retain_after_prune`             | Number of newest cached 404 files retained when the per-host cap is reached.                                                                              |
| `capell-html-cache.hit_recording.flush_delay_seconds`          | Delay used to batch cache-hit counters before one queued database update.                                                                                 |
| `capell-html-cache.hit_recording.buffer_ttl_seconds`           | Safety TTL for pending cache-hit counters and their scheduled-flush marker.                                                                               |
| `capell-html-cache.http_cache.shared_max_age`                  | `s-maxage` value for public cached responses; defaults to `cache_ttl / 6` when unset.                                                                     |
| `capell-html-cache.http_cache.browser_max_age`                 | Browser `max-age` value for public cached responses.                                                                                                      |
| `capell-html-cache.http_cache.stale_while_revalidate`          | CDN/browser `stale-while-revalidate` value while a ready edge purge driver removes withdrawn pages.                                                       |
| `capell-html-cache.http_cache.unpurged_stale_while_revalidate` | Ceiling on `stale-while-revalidate` without a ready edge purge driver (default 60), so a withdrawn page leaves shared caches within `s-maxage` plus this. |
| `capell-html-cache.request_coalescing.*`                       | Short per-URL lock and wait values that collapse simultaneous origin cache misses into one render.                                                        |
| `capell-html-cache.cache_skip_authenticated`                   | Off by default: signed-in visitors read the shared copy privately. Set `true` to render every signed-in request privately.                                |
| `capell-html-cache.bypass.paths`                               | Wildcard path rules that bypass public cache reads and writes.                                                                                            |
| `capell-html-cache.bypass.cookies`                             | Wildcard cookie-name rules that bypass public cache reads and writes. Use for personalization or variant cookies that are not encoded in the URL.         |
| `capell-html-cache.bypass.headers`                             | Wildcard header-name rules that bypass public cache reads and writes. Use for shared-URL locale or segment negotiation headers such as `Accept-Language`. |
| `capell-html-cache.access_gate.active_area_cache_seconds`      | Short TTL for the access-gate active-area lookup used by anonymous cache decisions. Set `0` to disable.                                                   |
| `capell-html-cache.invalidation.mode`                          | `instant` or `scheduled`. Default `instant`.                                                                                                              |
| `capell-html-cache.invalidation.schedule`                      | Scheduler frequency for stale processing. Default `everyFiveMinutes`.                                                                                     |
| `capell-html-cache.invalidation.batch_size`                    | Default stale URL batch size.                                                                                                                             |
| `capell-html-cache.invalidation.processing_timeout_minutes`    | Minutes before a `processing` stale row may be claimed again.                                                                                             |
| `capell-html-cache.invalidation.retry_backoff_minutes`         | Minutes before a failed stale row may be retried.                                                                                                         |
| `capell-html-cache.invalidation.max_attempts`                  | Maximum refresh attempts before a stale row becomes `exhausted`.                                                                                          |
| `capell-html-cache.retention.processed_stale_days`             | Days to retain completed stale-refresh rows for diagnostics.                                                                                              |
| `capell-html-cache.retention.generation_run_days`              | Days to retain completed or failed static-generation run records.                                                                                         |
| `capell-html-cache.purge.driver`                               | Edge purge adapter: `null`, `http`, or `cloudflare`.                                                                                                      |
| `capell-html-cache.purge.required`                             | Makes the null driver fail publication invalidation instead of succeeding as a local-only no-op.                                                          |
| `capell-html-cache.purge.token`                                | Bearer token for the configured edge purge API.                                                                                                           |
| `capell-html-cache.purge.cloudflare.zone_id`                   | Cloudflare zone ID used by the native purge adapter.                                                                                                      |
| `capell-html-cache.deployment.web_node_count`                  | Number of web nodes that may serve public HTML; used by the deployment-topology health diagnostic.                                                        |
| `capell-html-cache.deployment.shared_page_cache`               | Acknowledges that every web and queue node mounts the same POSIX `page_cache` directory.                                                                  |
| `capell-html-cache.model_event_registration_mode`              | Controls model event registration timing; default is `deferred`.                                                                                          |
| `capell-html-cache.static_generation.internal_requests`        | Renders static generation through the current Laravel kernel; enabled by default for reliable completion reporting.                                       |
| `capell-html-cache.public_html_authoring_markers`              | Strings used by diagnostics to detect authoring leakage in public HTML.                                                                                   |

Hit telemetry is operational metadata, not a durable event log. Pending counters and the scheduled-flush marker expire after `hit_recording.buffer_ttl_seconds`; if queue workers remain unavailable longer than that window, some hit and byte totals can be lost. This does not affect cached HTML correctness. Monitor queue workers and set the TTL longer than the longest outage for which telemetry must be retained.

## Console

The package command is:

```text
capell:html-cache:process-stale {--limit=}
capell:html-cache:diagnose {url?} {--site=} {--no-render} {--json}
capell:html-cache:edge-purge:verify {--driver=}
capell:html-cache:retire-private-routes
capell:static-site {--site=} {--internal} {--refresh}
```

`capell:html-cache:process-stale` is scheduled automatically in both invalidation modes, at `capell-html-cache.invalidation.schedule`. In `instant` mode it refreshes the stale copies that site-wide output changes leave behind, so a page nobody requests is refreshed rather than waiting for a visitor. `--limit` overrides the configured batch size for one run. A URL marked stale again while it renders is counted as deferred rather than failed: the render is discarded, the row stays pending under the newer mark, and a later pass or run refreshes it. A run that is under way when an extension is turned on or off stops before its next page, takes away the page it was drawing, and leaves the rest pending for the next scheduled run, which starts with the extensions as they are then.

Stale copies that no refresh replaced within `origin_stale_while_revalidate.max_stale_age_seconds` are cleared, so no old copy outlives that age. The expiry takes the whole origin refresh lock only when a copy is overdue, so a run with nothing to clear never makes background refreshes wait. Each cleared URL is queued once more for the stale processor, which rebuilds it; if that rebuild also misses the maximum age it is abandoned without clearing again, so a copy a visitor published since the clear is kept.

Render and publication lock files under `storage/framework/cache/html-cache-publication` are pruned daily on every server once unused for `capell-html-cache.retention.lock_file_days` (default 7). The live page cache root's publication lock and render slots are always kept, a lock held by a render is skipped, and one run removes at most 5,000 files.

`capell:html-cache:clear` queues a full refresh; it does not regenerate HTML, so existing cached HTML continues to be served until the stale queue is processed. Use `capell:html-cache:clear --process` when an explicit CLI maintenance run should queue and process the refresh in one command. When a queue job clears stored pages at the same moment, the command says so, waits, and tries the rejected pages again up to three times; any other failure is reported at once with its reason. While the application is in maintenance (`php artisan down`) every page answers with the maintenance page, so the command only marks the pages as old and succeeds, and `capell:upgrade` shows what follows: `php artisan up` removes the old copies, and the scheduler or the next visitor makes the pages again. If maintenance ends another way, the pages are still marked and the scheduler refreshes them. Every complete `capell:upgrade` marks all stored pages as old in the same way, whether it runs on the command line or from the admin. Visitors get the old copies until the scheduler has made the pages again, 100 pages every five minutes by default. Outside the `scheduled` invalidation mode, copies still old after 15 minutes (`CAPELL_HTML_CACHE_ORIGIN_SWR_MAX_STALE_AGE_SECONDS`) are removed, and a page without a copy is made at its next visit at the latest. On a site with more than about 300 pages, raise `CAPELL_HTML_CACHE_INVALIDATION_BATCH_SIZE` before the upgrade, or run `php artisan capell:html-cache:clear --process` right after it. HTTP and deployment callers should omit `--process` and leave processing to the queue or scheduler.

`capell:html-cache:clear <slug>` deletes one URL's copies (and its query variants) on the application's own host: on the command line Laravel builds the request from `app.url`. `--recursive` deletes a directory under the cache root instead, such as `https.example.test/blog`. Either way the command then queues an edge purge, so the CDN fetches a fresh render rather than serving its copy until the TTL ends. A single path is purged even when no origin copy is left, because an earlier clear or another server may have removed it while the edge still holds one. A recursive clear purges the tracked URLs whose copies live under that directory; an untracked file there has no known URL to purge. Running the command again is harmless, and with the `null` purge driver the purge does nothing.

`capell:html-cache:diagnose` draws the URL through the current kernel, as an anonymous visit would, and reports why the page would not be stored: the reasons, the packages that keep it out, and the actual response status, cache directives, `Vary`, cookies and edge tag headers. With `--no-render` it performs the cheaper check of the address and the settings only, which cannot see what a package or a response header does.

`--internal` renders through the current Laravel kernel. `--refresh` deletes affected cached files before rendering.

Internal static generation and stale-refresh renders are marked as synthetic HTML-cache renders. They still record the current model dependency index for the rendered URL, but they do it synchronously inside the synthetic request instead of deferring or queueing another `RegisterCachedModelUrlsJob`.

## Extension Point

Implement `Capell\HtmlCache\Contracts\PageCacheNotifiable` when a class needs to react after a page cache entry is recorded:

```php
use Capell\HtmlCache\Contracts\PageCacheNotifiable;
use Illuminate\Database\Eloquent\Model;

final class SearchIndexCacheNotifier implements PageCacheNotifiable
{
    public function notifyPageCached(Model $model): void
    {
        // Keep side effects small; this runs from cache recording paths.
    }
}
```

Keep notifications cheap. Cache writes happen on public page renders, so slow work belongs on a queue.

## Public Output Safety

HTML Cache must remain safe for anonymous visitors, signed-in users, admins, crawlers, and static exports. Do not put authoring attributes, model IDs, signed editor URLs, field paths, package names, or permission hints into cached HTML. If a package needs admin editing, use Frontend Authoring's post-load beacon.

Cache paths are also part of the public-output safety boundary. Encoded or double-encoded dot segments, control bytes, backslashes, and oversized path segments are rejected before cache reads or writes. Invalid paths are treated as uncacheable instead of being normalised into a nearby public cache file.
