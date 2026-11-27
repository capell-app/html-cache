<?php

declare(strict_types=1);

return [
    'retry' => 'This page is being prepared. Please try again shortly.',
    'clear_failed' => 'Unable to clear the HTML cache. :error',
    'refresh_summary' => 'Stale HTML cache URLs refreshed: :succeeded. Failed: :failed. Deferred: :deferred. Not applicable: :not_applicable. Attempted: :attempted.',
    'private_routes_unchanged' => 'The private application routes are unchanged since the caches were last cleared. :purges edge purges owed.',
    'private_routes_retired' => 'The private application routes changed, so the HTML cache and static exports were cleared and a whole-site edge purge is owed. :purges edge purges owed. Public pages are rebuilt by visitors and warming; regenerate static exports.',
    'private_routes_delivery_failed' => 'The edge purge was not accepted. It stays owed and the schedule retries it.',
    'private_routes_purge_owed' => 'Not finished: :count whole-site edge purge(s) are still owed, so private pages may still be served from the edge. The schedule keeps retrying; run the command again once the CDN accepts purges.',
    'private_routes_failed' => 'Retiring private application pages stopped part-way, so private pages may still be served. Anything already removed stays removed; fix the cause and run the command again.',
    'private_routes_incomplete' => 'Incomplete: :count cached paths could not be deleted, so private pages may still be served. The whole-site edge purge is still owed; fix each path below and run the command again.',
];
