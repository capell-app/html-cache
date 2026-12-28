<?php

declare(strict_types=1);

return [
    'retry' => 'Diese Seite wird gerade vorbereitet. Bitte versuchen Sie es in Kürze erneut.',
    'clear_failed' => 'Der HTML-Cache konnte nicht geleert werden. :error',
    'off_removed' => 'HTML Cache ist ausgeschaltet. Die gespeicherten Seiten und Fehlerseiten wurden entfernt.',
    'off_refused' => 'HTML Cache ist ausgeschaltet und speichert daher keine Seiten. Schalten Sie es zuerst ein: php artisan capell:extension-install capell-app/html-cache',
    'off_incomplete' => 'HTML Cache speichert keine Seiten mehr und Capell liefert sie nicht mehr aus, aber einige gespeicherte Kopien sind noch vorhanden. Ihr Webserver oder CDN zeigt Besuchern daher möglicherweise noch eine alte Seite. :problems Beheben Sie die Ursache und führen Sie dann php artisan capell:html-cache:clear aus.',
    'off_files_left' => 'Diese Ordner konnten nicht gelöscht werden: :paths.',
    'off_edge_left' => 'Das CDN konnte nicht geleert werden: :error',
    'refresh_summary' => 'Veraltete HTML-Cache-URLs aktualisiert: :succeeded. Fehlgeschlagen: :failed. Zurückgestellt: :deferred. Nicht anwendbar: :not_applicable. Versucht: :attempted.',
    'refresh_waits' => 'Ein Warteschlangen-Job leert gerade gespeicherte Seiten, daher konnten :count Seiten noch nicht neu erstellt werden. In :seconds Sekunden wird es erneut versucht.',
    'refresh_rejected' => 'Ein Warteschlangen-Job leert weiterhin gespeicherte Seiten, daher konnten einige Seiten nicht neu erstellt werden. Es ist nichts beschädigt: Lassen Sie die Warteschlange fertig werden und führen Sie dann php artisan capell:html-cache:clear --process aus.',
    'refresh_after_maintenance' => 'Die Website ist im Wartungsmodus, daher wurden die gespeicherten Seiten nur als veraltet markiert. Führen Sie php artisan up aus: Dadurch werden die alten Seiten entfernt und im Hintergrund oder beim nächsten Besuch neu erstellt.',
    'upgrade_stored_pages' => 'Gespeicherte Seiten zum Erneuern vormerken',
    'refresh_failed' => 'Öffnen Sie die oben genannten Adressen. Ist die Website im Wartungsmodus, beenden Sie ihn zuerst. Andernfalls reparieren Sie die Seite oder nehmen Sie sie offline, wenn Besucher sie nicht mehr brauchen. Führen Sie dann php artisan capell:html-cache:clear --process aus.',
    'private_routes_unchanged' => 'Die privaten Anwendungsrouten sind seit dem letzten Leeren der Caches unverändert. :purges Edge-Bereinigungen ausstehend.',
    'private_routes_retired' => 'Die privaten Anwendungsrouten haben sich geändert, daher wurden der HTML-Cache und die statischen Exporte geleert und eine Edge-Bereinigung der gesamten Website steht aus. :purges Edge-Bereinigungen ausstehend. Öffentliche Seiten werden durch Besuche und Vorwärmen neu erstellt; erzeugen Sie die statischen Exporte neu.',
    'private_routes_delivery_failed' => 'Die Edge-Bereinigung wurde nicht angenommen. Sie bleibt ausstehend und der Zeitplan wiederholt sie.',
    'private_routes_purge_owed' => 'Nicht abgeschlossen: :count Edge-Bereinigung(en) der ganzen Website stehen noch aus, daher können private Seiten noch vom Edge ausgeliefert werden. Der Zeitplan wiederholt sie; führen Sie den Befehl erneut aus, sobald das CDN Bereinigungen annimmt.',
    'private_routes_failed' => 'Das Ausmustern privater Anwendungsseiten wurde unterbrochen, private Seiten werden daher möglicherweise noch ausgeliefert. Bereits Entferntes bleibt entfernt; beheben Sie die Ursache und führen Sie den Befehl erneut aus.',
    'private_routes_incomplete' => 'Unvollständig: :count zwischengespeicherte Pfade konnten nicht gelöscht werden, private Seiten werden daher möglicherweise noch ausgeliefert. Die Edge-Bereinigung der gesamten Website steht weiter aus; beheben Sie jeden unten genannten Pfad und führen Sie den Befehl erneut aus.',
];
