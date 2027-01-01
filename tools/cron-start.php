<?php

/**
 * Startdatei für Cronjobs, die nur Adressen mit Dateiendung annehmen.
 *
 * 1. In der App unter „Datenbank-Backup“ die Cron-Adresse kopieren und unten einsetzen.
 * 2. Die Datei unter einem eigenen Namen auf den Webspace laden.
 * 3. Im Kundenmenü des Anbieters die Adresse dieser Datei als Cronjob eintragen.
 */

declare(strict_types=1);

$address = 'HIER DIE CRON-ADRESSE EINSETZEN';

header('Cache-Control: no-store');
if (!str_starts_with($address, 'https://') && !str_starts_with($address, 'http://')) {
	http_response_code(500);
	exit("In dieser Datei fehlt noch die Cron-Adresse.\n");
}
$context = stream_context_create(['http' => ['timeout' => 3600, 'ignore_errors' => true, 'follow_location' => 0]]);
$result = @file_get_contents($address, false, $context);
http_response_code($result !== false && str_contains($http_response_header[0] ?? '', ' 204') ? 204 : 502);
