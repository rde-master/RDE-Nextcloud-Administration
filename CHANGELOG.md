# Änderungen

Versionsnummern folgen [SemVer](https://semver.org/lang/de/).

## [1.1.1] – 2027-01-02

- Beiwerk von macOS (Dateien mit „._“ am Anfang) erscheint nicht mehr unter „Sortieren“ und „Ohne Tags“
- Ordnerkacheln sind auch bei vielen Ordnern lesbar
- Backup: Neues Passwort und neues Ziel gelten sofort. Bisher konnte „Jetzt sichern“ direkt danach scheitern oder noch das alte Passwort verwenden
- Vorschau: Beim Wechsel der Datei blitzt die vorige nicht mehr kurz auf

## [1.1.0] – 2027-01-02

- Neuer Bereich „Ohne Tags“: PDFs ohne Tags in einem Ordner finden und gemeinsam taggen, mit Rückgängig
- Sortieren: Zielordner als Kacheln statt als Auswahlliste, mit Unterordnern und Suche

## [1.0.0] – 2027-01-01

Erste Version.

- Grundgerüst mit Navigation, Rechten, Einstellungen und Systemprüfung
- Datei-Sortierer mit Vorschau, Tags, Ordnersuche, Rückgängig und Verlauf
- Verschlüsseltes Datenbank-Backup mit Zeitplan, Prüfung, Aufbewahrung und Meldungen
- Wiederherstellung in der App und mit `restore.php` per SSH, mit Zurücknehmen und Anleitung
- Update-Skript mit Rückfall auf die alte Version
- Installationsanleitung
