# RDE-Nextcloud-Administration

Nextcloud-App (`rde_nextcloud_administration`). Auftrag, Festlegungen und Fortschritt: [Plan.md](Plan.md). Abschnitt 2 des Plans ist verbindlich.

## Arbeitsweise

- Phasen aus Plan.md der Reihe nach. Eine Phase beginnt erst, wenn die Tests der vorherigen grün sind. Häkchen in Abschnitt 8 setzen.
- Nie auf die echte Nextcloud des Betreibers zugreifen, nur auf die Testinstanz (`tests/instance.sh up`, Port 8045).
- Nextcloud-Schnittstellen vor der Verwendung in der Doku oder im Quellcode der Zielversion prüfen.
- Anhalten und fragen, wenn eine Festlegung nicht umsetzbar ist, ein konsistentes Backup nur mit Abstrichen ginge oder eine Entscheidung fehlt.

## Festlegungen

- Nextcloud ab 35, PHP 8.3 bis 8.5. `max-version` ist die höchste getestete Version.
- Ziel ist gehosteter Webspace mit SSH: nur PHP, keine Zusatzprogramme, auf dem Server wird nichts gebaut.
- Sortierer: genau ein Konto, nur PDF, mehrere Eingangsordner ohne Unterordner, nie überschreiben.
- Backup: nur MySQL und MariaDB, Datenbank und `config.php`, immer verschlüsselt, echte Datei im Backup-Konto, kein externer Speicher. Aufbewahrung 7 Tage, 4 Wochen, 12 Monate.
- Wiederherstellung in der App und als Skript per SSH.
- Alle Texte auf Deutsch.

## Sicherheit und Qualität

- Das Repo ist öffentlich: keine echten Domains, Kontonamen, Pfade, Passwörter oder Sicherungen, auch nicht in Tests und Bildern.
- Passwörter und Schlüssel nie in Protokollen, Fehlermeldungen oder Prozesslisten.
- Jede Aktion prüft Rechte auf dem Server. Ändernde Aufrufe aus der Oberfläche nutzen den CSRF-Schutz, also dort kein `NoCSRFRequired`.
- Admin-Aufrufe: kein `NoAdminRequired`. Sortier-Aufrufe: `NoAdminRequired` **und** `SortAccountRequired`.
- Der Sortierer überschreibt und löscht nie Dateien.
- Nur `OCP`. Ausnahmen kapseln und im Code begründen.
- SemVer. Ein Tag `v*` löst Tests, Paketbau, Prüfsumme und Release aus. Die Version steht in `appinfo/info.xml` und `package.json`.
- Eigener Code MIT. Lizenzen neuer Abhängigkeiten prüfen; Abhängigkeiten auf das Nötige begrenzen.

## Prüfen

Befehle stehen in der README. Die Gesamttests laufen gegen das gebaute Paket, nach Änderungen also zuerst `npm run build && scripts/package.sh`.
