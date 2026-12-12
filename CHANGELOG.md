# Changelog

All notable changes to `capell-app/html-cache` will be documented in this file.

## Unreleased

- `capell:html-cache:clear <slug>` now queues an edge purge for the cleared URL, and `--recursive` for the tracked URLs under the cleared directory. Before, the CDN kept serving the old copy until its TTL ended. The command says how many URLs it queued when an edge purge driver is configured.
- A refresh whose stale row is marked stale again while it renders is now counted as deferred, not failed. The row is pending under the newer mark and is refreshed by the next run, so `capell:html-cache:process-stale` no longer reports a failure and a queued refresh job finishes instead of using up its retries.
- Maximum-age expiry now takes the origin refresh lock only when a stale copy is actually overdue. It runs every five minutes and after every site-wide output change, and taking the lock with nothing to clear made background refreshes wait.
- A session guard that cannot be built is now reported once per request instead of every time the cache middleware checks whether the visitor is signed in. The guards are built once per request, so a guard fixed between requests is still picked up.
- Signed-in visitors are now served the shared copy of a public page instead of a private render, so their pages load as fast as everyone else's. The hit is sent `private, no-store` and keeps the cookies that refresh their session, so no browser or edge cache shares it. Whatever differs per visitor must come from render hook fragments, rendered for each request, or be fetched after the page loads. A signed-in miss renders privately and is never written, takes no render lock and retires nothing; the signed-in state is captured before rendering, so the frontend clearing the request's user for its anonymous render can no longer let a signed-in render through to the shared copy. Signed-in sessions carrying a flashed message and paths listed in `anonymous_session_cookie.private_paths` still render privately. `cache_skip_authenticated` now defaults to `false` (`CAPELL_HTML_CACHE_SKIP_AUTHENTICATED`); set it to `true` for the previous behaviour. Anonymous session cookies keep their existing bypass outside `anonymous_session_cookie.shared_paths`.

- A request whose site cannot be loaded, such as a site with no translation for the domain's language, is now reported. It keeps the all-sites stamp as before, but the fault used to be dropped without a trace.
- With HTML caching switched off, a plain public page now keeps the cache headers its route sent instead of being forced to `private, no-store`. The forced header made the static export treat every page as per-visitor output and withhold it, so a site with the cache disabled exported nothing. Fragments are still captured and the page is inspected as a cached one would be, so marked private pages, per-visitor fragments, baked session tokens, authoring surfaces, signed-in requests, sensitive or blocking package output and bypassed requests are still sent `no-store`.
- Required shared origin storage for multi-node page caches: the topology guard and the "cache clearing configured for every server" health check no longer accept an `http` or `cloudflare` purge driver in place of shared `page_cache` storage, because a clear job only deletes files on its own node and an edge miss could serve withdrawn HTML from another origin. The edge driver still purges on top of shared storage; single-node installations are unchanged.
- Separate cached responses by request headers listed in the new `cache_vary_headers` option (empty by default, so stored names are unchanged) and invalidate their variants together.

- Paced queued Cloudflare and HTTP edge purges: purges are coalesced per zone into deduplicated provider-sized batches, sent through a token bucket shared by every queue worker, and slowed automatically on 429 or Retry-After responses with the learned rate remembered across restarts. An overdue or oversized backlog escalates to one full-zone purge when allowed, throttled drain jobs re-dispatch themselves instead of failing, a batch the provider refuses as a bad request is split down to the offending entry, which is dropped after repeated refusals with an error log and a Site Health warning that clears once the entry is purged again or a full-zone purge succeeds, or expires, and Site Health reports the learned rate and backlog.
- Stopped emitting the `Surrogate-Key` header on public responses by default (it carried page and site IDs and internal markers to visitors); `Cache-Tag` is unchanged and purges are unaffected. Set `CAPELL_HTML_CACHE_EXPOSE_SURROGATE_KEY=true` where a proxy strips it.
- Fixed stale refreshes of cached 404 pages whose refreshed response is declined without a recorded policy change: the stale 404 is now evicted and the row finishes as not applicable instead of failing the queued job on every retry.
- Added fail-closed required edge-purge configuration, non-mutating deployment readiness verification, and complete Cloudflare URL-plus-tag invalidation.
- Added a filesystem TTL backstop and a configurable per-host cap that prunes the oldest cached 404 files before accepting new entries.
- Moved model, route, site, and surrogate-key invalidation from in-process after-response callbacks to durable after-commit queue jobs.
- Replaced the synchronous database update on every cache hit with atomic cache counters and a delayed, batched telemetry flush job.
- Added a cache-hit middleware query-budget assertion so anonymous cache-hit decisions stay bounded while recording hit telemetry.
- Added hostile request path fixtures covering traversal, encoded traversal, null bytes, and overlong segments so unsafe URLs cannot be cached or served from the page-cache disk.

- Prepared package metadata and documentation for ongoing Capell 0.0.x package work.
- Narrowed model-event invalidation so non-route model creates and translation updates clear or stale only URLs indexed against that model instead of flushing the entire HTML cache.
- Added short-lived access-gate active-area lookup caching to keep anonymous cache-read decisions off the access gate table hot path.
- Added configurable public HTTP cache-control ages (`shared_max_age`, `browser_max_age`, and `stale_while_revalidate`) independently of the filesystem TTL backstop.
- Added a `CachePurger` contract with null and HTTP surrogate-key purge drivers, plus config for edge purge endpoint, token, method, header, and timeout.
- Added cache-hit telemetry for cached URLs, including hit counts, bytes served, last-hit timestamps, and dashboard coverage row output.
- Replaced per-model generic invalidation closures with a single wildcard Eloquent observer path while preserving explicit route-structure invalidation handlers.
- Added origin stale-while-revalidate so stale cache files can be served while a claimed refresh runs after the response.
- Tightened HTML cache health diagnostics so the critical check verifies the `frontend.cache` alias is present in the frontend route middleware registry and covers missing scheduled stale-processing command registration.

## 2026-06-03

- Replaced the stub `HtmlCacheHealthCheck` with real diagnostics matching its `critical` manifest claim: probes the `page_cache` disk is writable, the `frontend.cache` middleware is wired, the `cached_model_urls` and `stale_cached_urls` tables exist, and the scheduled stale-regeneration command is registered when invalidation mode is `scheduled`.
- De-duplicated the two cookie-stripping code paths into a single `CacheableResponseCookieStripper`, removing the drift risk between `HtmlCacheMiddleware` and `PreventSessionCookieOnCacheableRequests` that could leak a session/CSRF cookie onto a cacheable response.
- Rewrote the marketplace summary and composer/manifest descriptions to lead with the performance and public-output-safety outcomes.
- Noted that `Surrogate-Key` headers are emitted for external CDN consumption; this is now backed by the configurable HTTP purge driver.
