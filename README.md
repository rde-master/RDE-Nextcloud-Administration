# RDE-Nextcloud-Administration

Nextcloud-App mit zwei Funktionen:

- **Datei-Sortierer:** PDFs aus Eingangsordnern ansehen, umbenennen, taggen und verschieben.
- **Datenbank-Backup:** Die Datenbank täglich verschlüsselt als normale Datei in Nextcloud ablegen.

**Stand:** in Entwicklung. Fertig sind Datei-Sortierer, Datenbank-Backup und [Wiederherstellung](docs/Wiederherstellung.md); es folgen Update-Skript und Installationsanleitung. Der Fortschritt steht in [Plan.md](Plan.md).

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
tests/instance.sh reload      # nach jedem neuen Paket
tests/instance.sh down        # löscht die Testinstanz samt Daten
```

## Lizenz

Der eigene Code steht unter [MIT](LICENSE). Das fertige Paket enthält gebündelte Bibliotheken mit eigenen Lizenzen; die Nextcloud-Oberflächenkomponenten stehen zum Teil unter AGPL-3.0 oder GPL-3.0. Für das fertige Paket gelten deshalb auch diese Bedingungen. Die Lizenzangaben liegen dem Paket im Ordner `js/` bei.
