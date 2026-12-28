<?php

declare(strict_types=1);

return [
    'retry' => 'This page is being prepared. Please try again shortly.',
    'clear_failed' => 'Unable to clear the HTML cache. :error',
    'off_removed' => 'HTML Cache is off. Its stored pages and error pages have been removed.',
    'off_refused' => 'HTML Cache is off, so it stores no pages. Turn it on first: php artisan capell:extension-install capell-app/html-cache',
    'off_incomplete' => 'HTML Cache no longer stores pages and Capell no longer serves them, but some stored copies are left, so your web server or CDN may still show visitors an old page. :problems Fix this, then run php artisan capell:html-cache:clear.',
    'off_files_left' => 'These folders could not be deleted: :paths.',
    'off_edge_left' => 'The CDN could not be purged: :error',
    'refresh_summary' => 'Stale HTML cache URLs refreshed: :succeeded. Failed: :failed. Deferred: :deferred. Not applicable: :not_applicable. Attempted: :attempted.',
    'refresh_waits' => 'A queue job is clearing stored pages at this moment, so :count pages could not be made again yet. Waiting :seconds seconds, then trying them again.',
    'refresh_rejected' => 'A queue job keeps clearing stored pages, so some pages could not be made again. Nothing is broken: let the queue finish, then run php artisan capell:html-cache:clear --process.',
    'refresh_after_maintenance' => 'The site is in maintenance, so its stored pages are only marked as old. Run php artisan up: that removes the old pages, and they are made again in the background or at the next visit.',
    'upgrade_stored_pages' => 'Mark the stored pages to be made again',
    'refresh_failed' => 'Open the addresses above. If the site is in maintenance, end that first. Otherwise repair the page, or unpublish it if visitors no longer need it. Then run php artisan capell:html-cache:clear --process.',
    'private_routes_unchanged' => 'The private application routes are unchanged since the caches were last cleared. :purges edge purges owed.',
    'private_routes_retired' => 'The private application routes changed, so the HTML cache and static exports were cleared and a whole-site edge purge is owed. :purges edge purges owed. Public pages are rebuilt by visitors and warming; regenerate static exports.',
    'private_routes_delivery_failed' => 'The edge purge was not accepted. It stays owed and the schedule retries it.',
    'private_routes_purge_owed' => 'Not finished: whole-site edge purges still owed: :count. Private pages may still be served from the edge. The schedule keeps retrying; run the command again once the CDN accepts purges.',
    'private_routes_failed' => 'Retiring private application pages stopped part-way, so private pages may still be served. Anything already removed stays removed; fix the cause and run the command again.',
    'private_routes_incomplete' => 'Incomplete: :count cached paths could not be deleted, so private pages may still be served. The whole-site edge purge is still owed; fix each path below and run the command again.',
];
