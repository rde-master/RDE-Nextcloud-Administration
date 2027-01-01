# Installation

Geschrieben für gehosteten Webspace bei All-Inkl. Bei anderen Anbietern heißen nur die Menüpunkte anders.

**Zuerst auf einer Testinstanz ausprobieren**, danach auf der produktiven Nextcloud.

## Voraussetzungen

- Nextcloud 35 mit MySQL oder MariaDB, PHP 8.3 bis 8.5
- SSH-Zugang. Bei All-Inkl ab dem Tarif Premium, einzuschalten im KAS des Hauptaccounts unter **Tools → SSH-Zugänge**. Dort lässt sich auch die PHP-Version der Kommandozeile wählen.
- Ein Cronjob. Ob er enthalten ist, hängt vom Tarif ab.
- Ein eigenes Nextcloud-Konto für die Sicherungen, das **Backup-Konto**

## 1. App installieren

Per SSH anmelden und in den Ordner der Nextcloud wechseln. Dort liegt die Datei `occ`.

```sh
cd /pfad/zur/nextcloud
php -v                  # muss 8.3, 8.4 oder 8.5 zeigen
php occ status
```

Zeigt `php -v` eine andere Version, die Version im KAS umstellen oder überall den passenden Befehl verwenden, oft `php84`. Meldet `occ`, dass es ein anderer Benutzer ausführen muss, gehören die Dateien nicht dem SSH-Benutzer. Dann zuerst die Besitzrechte im KAS angleichen oder den Support fragen.

Aus dem [neuesten Release](https://github.com/rde-master/RDE-Nextcloud-Administration/releases/latest) beide Dateien in den Ordner `apps` laden, prüfen und entpacken:

```sh
cd apps
adresse=https://github.com/rde-master/RDE-Nextcloud-Administration/releases/latest/download
curl -fLO $adresse/rde_nextcloud_administration.tar.gz
curl -fLO $adresse/rde_nextcloud_administration.tar.gz.sha256
sha256sum -c rde_nextcloud_administration.tar.gz.sha256     # muss „OK“ melden
tar -xzf rde_nextcloud_administration.tar.gz
rm rde_nextcloud_administration.tar.gz*
cd ..
php occ app:enable rde_nextcloud_administration
php occ rde:systemcheck
```

Fehlt einer der Befehle, das Paket am eigenen Rechner prüfen und entpacken und den Ordner `rde_nextcloud_administration` per FTP nach `apps` laden.

## 2. Einstellungen

Als Admin in Nextcloud die App **RDE-Administration** öffnen, dann **Einstellungen und Systemprüfung**:

1. In der Systemprüfung darf kein „Fehler“ stehen.
2. **Sortierkonto** wählen und speichern. Nur dieses Konto sieht den Datei-Sortierer.
3. **Eingangsordner** wählen und speichern.

![Einstellungen und Systemprüfung](bilder/einstellungen.png)

## 3. Datenbank-Backup

Im Bereich **Datenbank-Backup**:

1. **Backup-Konto**, Ordner, Zeiten und Empfänger der Meldungen eintragen und speichern. Es gilt die angezeigte Zeitzone. Steht dort UTC, startet die Sicherung nach deutscher Zeit eine Stunde später als eingetragen, im Sommer zwei. Deutsche Zeit stellt dieser Befehl ein:
   ```sh
   php occ config:system:set default_timezone --value=Europe/Berlin
   ```
2. **Neues Passwort erzeugen** und **außerhalb der Nextcloud** speichern, etwa im Passwortmanager. Ohne das Passwort ist keine Sicherung wiederherstellbar.
3. **Testmeldung senden** und prüfen, ob sie ankommt.
4. **Jetzt sichern**. Die Sicherung muss danach „Geprüft“ zeigen.

![Datenbank-Backup](bilder/backup.png)

Damit die Sicherungen auch im eigenen Konto sichtbar sind, mit dem Backup-Konto anmelden und den Ordner **nur lesend** für das eigene Konto freigeben.

## 4. Cronjob

Im KAS unter **Tools → Cronjobs** einen Cronjob **zusätzlich** zu dem der Nextcloud anlegen:

- Adresse: die **Cron-Adresse** aus dem Bereich Datenbank-Backup. Sie ist geheim.
- Zeit: alle 5 Minuten zwischen Start und Meldung, im Normalfall von 01:30 bis 02:45 Uhr. Geht nur ein fester Abstand, dann rund um die Uhr alle 5 Minuten. Das schadet nicht, denn die Adresse erledigt nur, was gerade fällig ist.

Nimmt das Kundenmenü nur Adressen mit Dateiendung an: `tools/cron-start.php` aus dem App-Ordner kopieren, in der Kopie die Cron-Adresse eintragen, sie unter einem eigenen Namen auf den Webspace laden und deren Adresse verwenden.

Am nächsten Tag nachsehen, ob eine neue geprüfte Sicherung in der Liste steht und ob die Datei im WebDAV-Backup angekommen ist.

## 5. Wiederherstellung üben

Einmal auf der Testinstanz durchspielen, bevor es ernst wird: [Wiederherstellung.md](Wiederherstellung.md).

## Aktualisieren

Einmalig einen Ordner **außerhalb** der Web-Verzeichnisse anlegen:

```sh
mkdir ~/rde-update
cp /pfad/zur/nextcloud/apps/rde_nextcloud_administration/tools/update.sh ~/rde-update/
cp /pfad/zur/nextcloud/apps/rde_nextcloud_administration/tools/update.conf.example ~/rde-update/update.conf
```

In `update.conf` den Ordner der Nextcloud und den PHP-Befehl eintragen. Danach genügt:

```sh
bash ~/rde-update/update.sh --pruefen    # nur nachsehen
bash ~/rde-update/update.sh              # aktualisieren
```

Das Skript vergleicht die Prüfsumme, sichert die Datenbank und setzt dann die neue Version ein. Geht dabei etwas schief, kommt die alte Version zurück. Die Nextcloud ist dabei kurz im Wartungsmodus. `occ upgrade` kann dabei auch andere Apps aus dem App-Store aktualisieren, wenn es für sie Updates gibt.

**Vor einem Wechsel auf eine neue Nextcloud-Hauptversion** prüfen, ob es die App schon dafür gibt. Nextcloud schaltet sie sonst ab, und es entstehen keine Sicherungen mehr.

## Mit Termix

Für [Termix](https://github.com/Termix-SSH/Termix) gibt es beide Abläufe als fertige Snippets: [rde-nextcloud-admin-snippets.json](termix/rde-nextcloud-admin-snippets.json) herunterladen und unter **Snippets → Import** einlesen. Sie landen im Ordner „RDE Nextcloud Admin“. Vor dem Ausführen in den Ordner der Nextcloud wechseln.

## Entfernen

```sh
php occ app:disable rde_nextcloud_administration
```

Danach den Cronjob und den App-Ordner löschen. Die Sicherungen bleiben liegen.
