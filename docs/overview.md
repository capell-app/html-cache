# HTML Cache

<!-- prettier-ignore-start -->

Visitors who are not signed in get a finished copy of each public page, kept on your server. A crowd arriving at once then does not make your site rebuild the same page again and again. It needs the site's scheduled tasks and background jobs running, which your developer or host sets up.

Signed-in people get the same stored copy, and the parts that belong to them, such as an account menu, are filled in per visit. Preview links show the live page. Change the opening hours and only the pages that display hours are refreshed. Refreshing happens at once or in batches every five minutes. Switching a site off, publishing a page that was hidden or changing who can see a protected area clears every stored page. Creating or restoring a page, or changing a site's domain, does the same.

Super Admins, and anyone you give the cache permissions to, get a Cached pages list. It shows each address, its language and when it was stored, with a clear button for each. A maintenance screen prepares holding pages for each site, ready to switch on while you work. Switch on the optional column in the pages list and it puts a tick beside each page that visitors get from a stored copy. Clicking the tick clears that page.

## What it does

HTML Cache serves eligible public pages from generated HTML and tracks which Capell records each cached URL used. That dependency map lets content changes clear or refresh only the affected public URLs while keeping personalised, gated, signed, or authoring output out of the shared cache.

## Setup requirements

Run the package migrations and make sure the `page_cache` filesystem is writable. What somebody saves, publishes, unpublishes or deletes is what the next visitor gets, with or without a queue worker. Keep a worker running all the same: it makes pages again ahead of the visitor, refreshes old copies in the background, retries a failed CDN purge and counts the hits.

HTML Cache has no settings screen; its runtime, bypass, cache-age, invalidation, and optional CDN purge behaviour comes from `capell-html-cache` configuration and environment values. Run `capell:html-cache:diagnose <url>` after setup or whenever a URL will not cache; the report gives the actual eligibility reasons and stale state.

For Cloudflare, follow the production rule, purge-token, and `CF-Cache-Status` checks in [HTML Cache Invalidation](cache-invalidation.md#cloudflare). The edge rule must respect Capell's origin `Cache-Control` headers; never force-cache private or authenticated responses.

## Where it shows up

- Dashboard widgets show overall state, cached/uncached URL coverage, hit totals, and the stale-refresh queue when those widgets are enabled for the dashboard.
- **Site Health** includes a site-scoped cache map. Select a model or resource to see every cached URL that depends on it.
- The Pages table can show whether a page is cached.
- **Settings > Site health > Maintenance cache** generates and activates static maintenance pages separately from the normal page cache.

Viewing cached URL details requires `capell-html-cache.view`; clearing a URL, from the cache map, the Pages list column or the prompt shown after saving, requires `capell-html-cache.clear` on that URL's site. Clearing every stored page from the admin needs global access. Where the built-in `editor` and `admin` roles already exist, a package migration gives them the view and clear permissions once, and later changes to those roles are kept. Anywhere else, grant the permissions from **Roles**. Maintenance controls require `capell-html-cache.maintenance.manage` or global access. Records and site maintenance actions are limited to the operator's assigned sites; only a global operator can toggle global maintenance mode.

## What can be cached

The default path caches anonymous `GET` HTML responses. Signed-in visitors read the stored copy, sent `private, no-store` so their session cookie is never shared; on a miss their page is rendered privately and never stored. It bypasses anonymous session requests outside the paths the application declared state-free and the page types a package declared the same for everyone (the Sitemap page is one); those visitors read the stored copy, but a visit with a session cookie never stores one. It also bypasses signed-in sessions carrying a flashed message, authorisation headers, signed URLs, Livewire and Inertia requests, unapproved query strings, responses marked `no-store`, and packages that declare sensitive or non-cacheable output. It also rejects HTML containing authoring markers. Eligible `404` HTML can be cached with its original status.

Cache files are public render output. Any page that varies by a custom cookie, request header, account, currency, locale selector, cart, or other visitor state must have the relevant path, cookie, or header in the configured bypass rules. Anything that differs for a signed-in visitor must come from a render hook fragment, which is rendered for each request, or be fetched after the page loads; set `cache_skip_authenticated` to `true` to render every signed-in request privately instead.

Access Gate protected requests and requests carrying its browser token bypass HTML Cache. When introducing another personalised extension, verify its cache-safety contribution and test an anonymous cache hit before launch.

## Invalidation, retries, and recovery

- **Instant** is the default. A content change takes the affected cache files away before the save answers, so no visitor gets the previous file after it.
- **Scheduled** marks affected URLs stale and deliberately keeps serving the previous good HTML while regeneration runs. In this mode the package registers `capell:html-cache:process-stale` every five minutes by default; Laravel's scheduler must be running.
- A failed scheduled refresh keeps the previous cache file. By default it retries after five minutes, reclaims processing rows after 15 minutes, and marks a row exhausted after five attempts. A later content change resets that retry budget.
- Site-domain changes use the clear path rather than scheduled regeneration even in scheduled mode, because the old URL may no longer be valid. That clear does not wait for a queue worker either.

Use the stale-queue widget to find failed or exhausted rows, then fix the public URL, rendering error, or cache-eligibility reason. Re-save the affected content to enqueue a fresh invalidation, run `capell:html-cache:process-stale` for an immediate scheduled-mode pass, or use **Clear URL** when the old file should be removed instead of preserved.

## Maintenance mode and data visibility

Generate a site's maintenance page before enabling its site toggle. Global maintenance generates pages for accessible enabled sites, puts the application into Laravel maintenance mode, and gives the activating global operator a bypass cookie; confirm another recovery route before using it remotely.

The package stores rendered public HTML plus full URLs, paths, site/language links, dependent model types and IDs, cache timestamps, aggregate hit counts, bytes served, and last-hit times. It does not record a visitor identity for cache-hit telemetry. Treat the cache map as operational metadata and grant its view permission accordingly.

---

For how to use HTML Cache, see the [admin guide](admin-guide.md).
For developers: see the [README](../README.md).

<!-- prettier-ignore-end -->
