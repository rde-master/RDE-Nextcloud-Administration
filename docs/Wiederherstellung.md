# Datenbank wiederherstellen

Diese Anleitung und `restore.php` liegen neben den Sicherungen, damit beides auch ohne laufende Nextcloud da ist.

**Ohne das Backup-Passwort geht nichts.** Welches Passwort zu welcher Sicherung gehört, zeigt `php restore.php auflisten <Ordner>` (Spalte „Passwort“).

Immer gilt:

- Die Nextcloud muss dieselbe **Hauptversion** haben wie die Sicherung, zum Beispiel 35.
- Alles, was seit der Sicherung passiert ist, geht **in der Datenbank** verloren: Freigaben, Tags, Termine, Kontakte, Konten. Die Dateien bleiben erhalten. Was seitdem hinzukam oder verschoben wurde, zeigt Nextcloud aber erst nach `php occ files:scan --all` wieder an.
- Die aktuelle Datenbank wird vorher gesichert.
- Die Datenbank braucht bis zum Aufräumen etwa **doppelt so viel Platz**. Den freien Platz kann das Programm beim Anbieter nicht abfragen, bitte vorher im Kundenmenü nachsehen. Reicht er nicht, bricht das Einspielen ab, und die laufende Nextcloud bleibt unberührt.

## Fall 1: Nextcloud läuft noch

In der App unter **Datenbank-Backup** bei der gewünschten Sicherung **Wiederherstellen** wählen.

1. Backup-Passwort eingeben und bestätigen. Nextcloud fragt zusätzlich nach dem eigenen Passwort.
2. Warten, bis alles eingespielt ist. Das darf unterbrochen werden und geht danach weiter.
3. **Jetzt auf die Sicherung umstellen**. Danach ist unter Umständen eine neue Anmeldung nötig.
4. Per SSH im Nextcloud-Ordner `php occ files:scan --all` ausführen, damit neuere Dateien wieder erscheinen.
5. Kontrollieren. Dann entweder die alten Tabellen löschen oder den Tausch zurücknehmen.

## Fall 2: Nextcloud startet nicht mehr

Per SSH auf dem Server. `restore.php` braucht nur PHP ab 8.3. Bei manchen Anbietern heißt der Befehl anders, zum Beispiel `php83`.

```sh
php restore.php auflisten  /pfad/zu/den/sicherungen
php restore.php pruefen    nextcloud-db_2026-12-31_0130.rdebak
php restore.php einspielen nextcloud-db_2026-12-31_0130.rdebak --nextcloud=/pfad/zur/nextcloud
```

Das Skript schaltet während des Tauschs den Wartungsmodus ein. Nach der Kontrolle:

```sh
php restore.php einspielen --aufraeumen    --nextcloud=/pfad/zur/nextcloud   # alles gut
php restore.php einspielen --zuruecknehmen --nextcloud=/pfad/zur/nextcloud   # doch nicht
```

Wurde das Einspielen unterbrochen, denselben Befehl noch einmal ausführen. Mit `--abbrechen` statt des Dateinamens wird alles Vorläufige gelöscht.

Zeigt Nextcloud danach noch alte Daten, ist der Zwischenspeicher schuld. Er leert sich nach kurzer Zeit von selbst oder durch einen Neustart von PHP im Kundenmenü.

Zum Schluss im Nextcloud-Ordner ausführen, am besten bevor sich Sync-Programme wieder verbinden:

```sh
php occ maintenance:data-fingerprint   # Sync-Programme löschen dann keine neueren Dateien
php occ files:scan --all               # neuere Dateien erscheinen wieder
```

Sicherungen, die nach der eingespielten entstanden sind, stehen danach nicht mehr in der Liste der App. Die Dateien bleiben liegen und werden nicht automatisch gelöscht.

## Fall 3: Server komplett weg

1. Nextcloud in **derselben Version** neu installieren. Die Version zeigt `php restore.php auflisten <Ordner>`.
2. Sicherung in einen leeren Ordner **außerhalb** des Web-Verzeichnisses entpacken:
   ```sh
   php restore.php entpacken nextcloud-db_2026-12-31_0130.rdebak /pfad/zu/leerem/ordner
   ```
3. Die entpackte `config.php` nach `config/config.php` der neuen Nextcloud übernehmen. Darin anpassen: `dbhost`, `dbname`, `dbuser`, `dbpassword`, `datadirectory` und, falls geändert, `trusted_domains` und `overwrite.cli.url`. Wichtig sind vor allem `instanceid`, `secret` und `passwordsalt`: Ohne sie funktionieren Anmeldungen und verschlüsselte Einstellungen nicht.
4. Datenbank einspielen, wie in Fall 2.
5. Dateien aus dem WebDAV-Backup in den Datenordner zurückholen.
6. Nextcloud den neuen Stand bekannt machen:
   ```sh
   php occ files:scan --all
   php occ maintenance:data-fingerprint
   ```
   Der zweite Befehl sorgt dafür, dass Sync-Programme nachfragen, statt Dateien zu löschen.
7. Apps, die vorher installiert waren, bei Bedarf neu herunterladen.
8. Den Ordner aus Schritt 2 löschen. Er enthält alle Daten unverschlüsselt.

## Gut zu wissen

Verwendet eine App Fremdschlüssel in der Datenbank, heißen diese nach dem Einspielen anders. Die Verknüpfungen selbst bleiben gleich.

## Ohne dieses Programm

Das Dateiformat ist im Quellcode unter `docs/Dateiformat.md` beschrieben. `entpacken` erzeugt außerdem eine gewöhnliche `datenbank.sql`, die jedes MySQL- oder MariaDB-Werkzeug einspielen kann.
