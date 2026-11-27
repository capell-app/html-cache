<?php

declare(strict_types=1);

return [
    'retry' => 'Diese Seite wird gerade vorbereitet. Bitte versuchen Sie es in Kürze erneut.',
    'clear_failed' => 'Der HTML-Cache konnte nicht geleert werden. :error',
    'refresh_summary' => 'Veraltete HTML-Cache-URLs aktualisiert: :succeeded. Fehlgeschlagen: :failed. Zurückgestellt: :deferred. Nicht anwendbar: :not_applicable. Versucht: :attempted.',
    'private_routes_unchanged' => 'Die privaten Anwendungsrouten sind seit dem letzten Leeren der Caches unverändert. :purges Edge-Bereinigungen ausstehend.',
    'private_routes_retired' => 'Die privaten Anwendungsrouten haben sich geändert, daher wurden der HTML-Cache und die statischen Exporte geleert und eine Edge-Bereinigung der gesamten Website steht aus. :purges Edge-Bereinigungen ausstehend. Öffentliche Seiten werden durch Besuche und Vorwärmen neu erstellt; erzeugen Sie die statischen Exporte neu.',
    'private_routes_delivery_failed' => 'Die Edge-Bereinigung wurde nicht angenommen. Sie bleibt ausstehend und der Zeitplan wiederholt sie.',
    'private_routes_purge_owed' => 'Nicht abgeschlossen: :count Edge-Bereinigung(en) der ganzen Website stehen noch aus, daher können private Seiten noch vom Edge ausgeliefert werden. Der Zeitplan wiederholt sie; führen Sie den Befehl erneut aus, sobald das CDN Bereinigungen annimmt.',
    'private_routes_failed' => 'Das Ausmustern privater Anwendungsseiten wurde unterbrochen, private Seiten werden daher möglicherweise noch ausgeliefert. Bereits Entferntes bleibt entfernt; beheben Sie die Ursache und führen Sie den Befehl erneut aus.',
    'private_routes_incomplete' => 'Unvollständig: :count zwischengespeicherte Pfade konnten nicht gelöscht werden, private Seiten werden daher möglicherweise noch ausgeliefert. Die Edge-Bereinigung der gesamten Website steht weiter aus; beheben Sie jeden unten genannten Pfad und führen Sie den Befehl erneut aus.',
];
