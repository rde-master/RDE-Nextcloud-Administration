# RDE-Nextcloud-Administration

Nextcloud-App mit drei Funktionen:

- **Datei-Sortierer:** PDFs aus Eingangsordnern ansehen, umbenennen, taggen und verschieben.
- **Ohne Tags:** PDFs ohne Tags in einem Ordner finden und gemeinsam taggen.
- **Datenbank-Backup:** Die Datenbank täglich verschlüsselt als normale Datei in Nextcloud ablegen.

![Datei-Sortierer](docs/bilder/sortieren.png)

- [Installieren und aktualisieren](docs/Installation.md)
- [Datenbank wiederherstellen](docs/Wiederherstellung.md)
- [Dateiformat der Sicherungen](docs/Dateiformat.md)
- [Änderungen](CHANGELOG.md)

## Voraussetzungen

Nextcloud 35, PHP 8.3 bis 8.5, MySQL oder MariaDB.

## Entwickeln

Nötig sind Docker, Node 24, PHP und Composer.

```sh
composer install && npm ci
composer lint && composer test && npm test
npm run build && scripts/package.sh
tests/instance.sh up          # Testinstanz auf http://localhost:8045
npm run test:e2e
tests/update.sh               # prüft das Update-Skript in einer eigenen Instanz
BILDER=1 npx playwright test  # erneuert die Bilder der Anleitung
tests/instance.sh reload      # nach jedem neuen Paket
tests/instance.sh down        # löscht die Testinstanz samt Daten
```

## Lizenz

Der eigene Code steht unter [MIT](LICENSE). Das fertige Paket enthält gebündelte Bibliotheken mit eigenen Lizenzen; die Nextcloud-Oberflächenkomponenten stehen zum Teil unter AGPL-3.0 oder GPL-3.0. Für das fertige Paket gelten deshalb auch diese Bedingungen. Die Lizenzangaben liegen dem Paket im Ordner `js/` bei.
