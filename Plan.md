# RDE-Nextcloud-Administration – Plan

Eine Nextcloud-App mit zwei Funktionen:

1. **Datei-Sortierer:** PDFs aus Eingangsordnern ansehen, umbenennen, taggen und verschieben.
2. **Datenbank-Backup:** Die Nextcloud-Datenbank täglich verschlüsselt als normale Datei in Nextcloud ablegen, damit das vorhandene WebDAV-Backup sie mitnimmt.

Stand: 01.01.2027

---

## 1. Auftrag an Claude Code

- Arbeite alle Phasen (Abschnitt 8) selbständig bis zum Release 1.0.0 ab.
- Lege in Phase 1 das Repo mit allen Dateien an, auch die `CLAUDE.md`. Übernimm dort die Regeln aus Abschnitt 2 und 7.
- Beginne eine Phase erst, wenn die Tests der vorherigen grün sind.
- Halte den Fortschritt in diesem Plan fest (Häkchen in Abschnitt 8).
- Greife nie auf die echte Nextcloud des Betreibers zu. Entwickle und teste nur gegen eine eigene Testinstanz im Container.
- Prüfe Nextcloud-Schnittstellen vor der Verwendung in der aktuellen Entwicklerdokumentation. Dieser Plan nennt sie nur zur Orientierung.

**Halte an und frage nach, wenn**

- eine Festlegung aus Abschnitt 2 technisch nicht umsetzbar ist,
- ein konsistentes Backup nur mit Abstrichen möglich wäre,
- eine nötige Entscheidung in diesem Plan fehlt.

---

## 2. Festlegungen

### Allgemein

| Thema | Entscheidung |
|---|---|
| Name | RDE-Nextcloud-Administration |
| App-ID | `rde_nextcloud_administration` |
| Nextcloud | 35 und neuere |
| Umgebung | Gehosteter Webspace (All-Inkl) mit SSH, nur PHP, keine Zusatzprogramme |
| Quellcode | GitHub, öffentlich |
| Lizenz | MIT für den eigenen Code, siehe Abschnitt 7 |
| Updates | Ein Skript per SSH, kein App-Store |
| Arbeitsweise | Claude Code arbeitet selbständig bis zum Release |

### Datei-Sortierer

| Thema | Entscheidung |
|---|---|
| Benutzer | Genau ein festgelegtes Konto |
| Eingang | Mehrere feste Eingangsordner, ohne Unterordner |
| Dateityp | Nur PDF |
| Dateiname | Freies Textfeld, vorbelegt mit dem alten Namen, Endung `.pdf` bleibt |
| Tags | Vorhandene wählen, neue anlegen |
| Zielordner | Alle Ordner mit Suche, neue anlegen |
| Nach „Sortieren“ | Nächste Datei öffnen, Rückgängig anbieten, Tags und Ordner merken, Verlauf speichern |
| Name schon vorhanden | Warnen und nachfragen, nie überschreiben |

### Datenbank-Backup

| Thema | Entscheidung |
|---|---|
| Ablage | Echte Datei in einem normalen Ordner des Backup-Kontos, **kein** externer Speicher |
| Sichtbarkeit | Ordner ist nur lesend für das eigene Konto freigegeben |
| WebDAV-Backup | Läuft täglich um 03:00 Uhr mit einem eigenen Backup-Konto |
| Inhalt | Datenbank und `config.php` |
| Verschlüsselung | Immer, mit Passwort |
| Aufbewahrung | 7 tägliche, 4 wöchentliche, 12 monatliche |
| Meldungen | E-Mail und Nextcloud-Meldung |
| Wiederherstellung | Knopf in der App **und** Skript per SSH |

---

## 3. Aufbau der Oberfläche

Ein Eintrag in der oberen Navigation. Links in der App stehen die Bereiche:

- **Sortieren** – nur für das festgelegte Konto
- **Ohne Tags** – nur für das festgelegte Konto: PDFs ohne Tags in einem Ordner finden und gemeinsam taggen
- **Verlauf** – nur für das festgelegte Konto
- **Datenbank-Backup** – nur für Admins
- **Einstellungen und Systemprüfung** – nur für Admins

Die Rechte prüft immer der Server. Ausblenden allein genügt nicht. Alle Texte sind auf Deutsch, hell und dunkel folgen der Nextcloud-Einstellung.

---

## 4. Funktion 1: Datei-Sortierer

### 4.1 Ansicht

```
┌───────────────────────────┬──────────────────────────────────┐
│ Eingang: [Scans ▾]  3/17  │                                  │
│                           │                                  │
│ Name                      │                                  │
│ [Rechnung Stadtwerke].pdf │                                  │
│                           │          PDF-Vorschau            │
│ Tags                      │     (blättern, zoomen, drehen)   │
│ [Rechnung ×] [2026 ×] [+] │                                  │
│                           │                                  │
│ Zielordner                │                                  │
│ [Suchen …              ]  │                                  │
│ [+ Neuer Ordner]          │                                  │
│                           │                                  │
│ [Überspringen][Sortieren] │                                  │
└───────────────────────────┴──────────────────────────────────┘
```

- Oben die Auswahl des Eingangsordners mit der Zahl offener Dateien, dazu „Alle Eingänge“.
- Auf schmalen Bildschirmen steht die Vorschau über dem Formular.
- „Sortieren“ ist erst aktiv, wenn Name und Zielordner gültig sind. Tags sind freiwillig.
- Alles ist per Tastatur bedienbar. `Strg/Cmd + Enter` sortiert.

### 4.2 Verhalten

**Eingang**
- Angezeigt werden nur PDFs, die direkt in den Eingangsordnern liegen, älteste zuerst.
- Eingangsordner werden über ihre Datei-ID gespeichert, damit sie ein Umbenennen überstehen. Fehlt ein Ordner, zeigt die App einen Hinweis.

**Vorschau**
- pdf.js wird mit der App ausgeliefert. Es gibt keinen Zugriff auf fremde Server.
- Ist ein PDF defekt oder mit Passwort geschützt, erscheint ein Hinweis. Sortieren bleibt möglich.

**Name**
- Ungültige Zeichen werden sofort gemeldet, nach den Regeln der jeweiligen Nextcloud.
- Die Endung steht fest neben dem Feld und lässt sich nicht ändern.

**Tags**
- Verwendet werden die normalen Nextcloud-Tags. Sie sind damit auch in „Dateien“ sichtbar.
- Beim Tippen erscheinen Vorschläge. Gibt es den Tag nicht, steht „Neuen Tag anlegen“ zur Wahl.
- Tags, die schon an der Datei hängen, sind vorausgewählt.
- Verbietet die Nextcloud das Anlegen von Tags, erklärt die App das verständlich.

**Zielordner**
- Die Suche findet alle Ordner, in die das Konto schreiben darf, und zeigt den vollständigen Pfad.
- „Neuer Ordner“ legt einen Unterordner im gewählten Ordner an, aber erst beim Klick auf „Sortieren“.

**Merken**
- Tags und Zielordner der letzten Datei sind bei der nächsten vorausgewählt. Ein Klick leert beides.
- Was gemerkt wurde, ist als „übernommen“ gekennzeichnet, damit nichts versehentlich falsch einsortiert wird.

### 4.3 Ablauf beim Sortieren

1. Prüfen: Gibt es die Datei noch, ist sie unverändert, sind die Rechte vorhanden?
2. Prüfen: Ist der Name im Ziel frei? Wenn nicht, erscheint ein Dialog mit „Name ändern“, „Nummer anhängen“ und „Abbrechen“.
3. Neuen Zielordner anlegen, falls gewünscht.
4. Datei in **einem** Schritt verschieben und umbenennen.
5. Tags setzen, und zwar an der Datei-ID **nach** dem Verschieben, weil sie sich zwischen Speichern ändern kann.
6. Verlauf schreiben.
7. Nächste Datei öffnen und „Rückgängig“ anbieten.

Scheitert Schritt 5, bleibt die Datei am neuen Ort. Die App meldet genau, welche Tags fehlen, und bietet einen neuen Versuch an.

### 4.4 Rückgängig und Verlauf

- Der Verlauf zeigt Zeitpunkt, alten und neuen Pfad, gesetzte Tags und den Status.
- Rückgängig geht direkt nach dem Sortieren und später aus dem Verlauf.
- Dabei wird die Datei zurückverschoben und umbenannt. Entfernt werden nur Tags, die dieser Vorgang gesetzt hat.
- Ein Ordner, den dieser Vorgang angelegt hat, wird nur gelöscht, wenn er leer ist.
- Wurde die Datei inzwischen verschoben oder ist der alte Name belegt, fragt die App nach, statt etwas zu überschreiben.

---

## 5. Funktion 2: Datenbank-Backup

### 5.1 Ablageort

- In den Einstellungen werden Konto und Ordner gewählt: Konto = Backup-Konto, Ordner = `Datenbank-Backup`.
- Damit der Betreiber die Dateien in seinem eigenen Konto sieht, gibt das Backup-Konto den Ordner **nur lesend** für ihn frei. Das ist eine normale Freigabe, kein externer Speicher.
- Die App schreibt über die Nextcloud-Dateischnittstelle. Die Datei ist dadurch sofort in „Dateien“ und per WebDAV sichtbar, ohne `occ files:scan`.

Dateiname: `nextcloud-db_2026-12-31_0130.rdebak`

### 5.2 Zeitplan

| Uhrzeit | Was passiert |
|---|---|
| 01:30 | Sicherung startet |
| bis 02:30 | Bei einem Fehler bis zu zwei neue Versuche |
| 02:45 | Gibt es keine geprüfte Sicherung von heute, geht eine Meldung raus |
| 03:00 | Das WebDAV-Backup läuft |

Die Zeiten sind einstellbar, Zeitzone ist die der Nextcloud. „Jetzt sichern“ gibt es zusätzlich als Knopf und als `occ`-Befehl.

**Besonderheit bei All-Inkl:** Cronjobs rufen dort nur eine Adresse über HTTP auf. In diesem Modus arbeitet Nextcloud pro Aufruf nur einen Hintergrundjob ab, der Startzeitpunkt ist also nicht verlässlich. Deshalb:

- Die App bekommt eine eigene Cron-Adresse mit geheimem Schlüssel. Ein eigener Cronjob ruft sie zwischen 01:30 und 02:45 alle 5 Minuten auf.
- Die Adresse kann nur eine fällige Sicherung oder Prüfung anstoßen. Sie gibt keine Daten zurück, ist gegen Dauerfeuer begrenzt, und der Schlüssel lässt sich neu erzeugen.
- Verlangt das Kundenmenü eine Adresse mit Dateiendung, liefert das Projekt eine kleine Startdatei zum Hochladen mit.
- Zusätzlich gibt es einen normalen Nextcloud-Hintergrundjob als zweiten Weg. Eine Sperre verhindert doppelte Läufe.

### 5.3 Ablauf einer Sicherung

1. Sperre setzen. Freien Platz, Kontingent und Erreichbarkeit des Zielordners prüfen.
2. Eigene Datenbankverbindung öffnen und eine **konsistente Momentaufnahme** starten. Nextcloud läuft dabei normal weiter.
3. Alle Tabellen mit dem Nextcloud-Präfix lesen, in Blöcken und ohne ganze Tabellen in den Speicher zu laden.
4. Daten komprimieren und **sofort** verschlüsseln. Unverschlüsselte Daten landen nie auf der Festplatte.
5. `config.php` in dieselbe verschlüsselte Datei aufnehmen, dazu ein Inhaltsverzeichnis mit Nextcloud-Version, Tabellen, Zeilenzahlen und Prüfsummen.
6. Fertige Datei in den Zielordner schreiben.
7. **Prüfen:** Datei zurücklesen, vollständig entschlüsseln und Prüfsummen vergleichen.
8. Erst danach gilt die Sicherung als erfolgreich, und alte Sicherungen werden aufgeräumt.

Unterstützt werden MySQL und MariaDB. Bei anderen Datenbanken meldet die App das klar und sichert nicht.

**Zeitlimit des Webservers:** Schritte 2 bis 5 müssen in einem Lauf fertig werden, sonst passt der Stand der Tabellen nicht zusammen. Schritt 7 darf in einem späteren Aufruf laufen. Die Systemprüfung misst die Dauer und warnt ab der Hälfte des Limits. Reicht die Zeit nicht, bricht die App ab und meldet das. Sie legt nie stillschweigend eine unstimmige Sicherung an.

### 5.4 Verschlüsselung

- Verwendet wird Libsodium aus PHP: Argon2id für den Schlüssel, `secretstream` (XChaCha20-Poly1305) für die Daten. Abgeschnittene oder veränderte Dateien fallen dadurch auf.
- Das Dateiformat wird im Repo dokumentiert, damit es sich auch ohne die App lesen lässt.
- Das Passwort erzeugt die App (empfohlen) oder der Admin gibt es ein, mindestens 16 Zeichen.
- Die Sicherung startet erst, wenn der Admin bestätigt, das Passwort außerhalb der Nextcloud gespeichert zu haben. Danach zeigt die App es nicht mehr an.
- Für den nächtlichen Lauf speichert die App es verschlüsselt in der Nextcloud. Das schützt die Dateien auf dem Backup-Ziel, aber nicht gegen jemanden, der den Server selbst übernommen hat.
- Bei einem Passwortwechsel gilt für ältere Dateien weiter das alte. Die App zeigt je Sicherung an, zu welchem Passwort sie gehört.

**Ohne das Passwort ist eine Sicherung nicht wiederherstellbar.** Dieser Satz steht gut sichtbar in der App.

### 5.5 Aufbewahrung

- Behalten wird jeweils die neueste Sicherung von 7 Tagen, 4 Wochen und 12 Monaten.
- Gelöscht werden nur Dateien, die die App selbst angelegt und an Name **und** Dateikopf erkannt hat.
- Aufgeräumt wird nur nach einer geprüften neuen Sicherung.
- Gelöschte Sicherungen sollen nicht im Papierkorb liegen bleiben, weil sie dort Speicher belegen.
- Einzelne Sicherungen lassen sich als „behalten“ markieren.

### 5.6 Meldungen

- Gemeldet werden Fehler, ausgebliebene Sicherungen und zu wenig Speicherplatz, per E-Mail und Nextcloud-Meldung.
- Je Problem kommt eine Meldung pro Tag und eine Entwarnung, sobald es wieder läuft.
- Empfänger sind einstellbar. Ein Knopf verschickt eine Testmeldung.
- **Grenze:** Läuft gar kein Cronjob mehr, kann die App nichts verschicken. Sie zeigt dann beim Öffnen oben eine rote Warnung.

### 5.7 Wiederherstellung

Beide Wege nutzen denselben Ablauf, der auch mit kurzen Zeitlimits funktioniert:

1. Datei auswählen, Passwort eingeben, Datei vollständig prüfen.
2. Nextcloud-Version vergleichen. Bei einer anderen Hauptversion wird abgebrochen.
3. Aktuelle Datenbank sichern.
4. Sicherung in **neue Tabellen mit vorläufigem Namen** einspielen, in kleinen Schritten. Der laufende Betrieb bleibt unberührt.
5. Tabellen und Zeilenzahlen prüfen.
6. Wartungsmodus an, Tabellen in einem Schritt austauschen, Zwischenspeicher leeren, Wartungsmodus aus.
7. Die alten Tabellen bleiben, bis der Admin sie nach einer Kontrolle löscht. Bis dahin lässt sich der Tausch zurücknehmen.

Der Stand der Wiederherstellung liegt in einer Datei, nicht in der Datenbank, die gerade ersetzt wird. Vorher wird geprüft, ob genug Datenbankplatz für die doppelten Tabellen da ist.

**In der App:** Nur für Admins, mit erneuter Eingabe des Nextcloud-Passworts und ausdrücklicher Bestätigung. Alles, was seit der Sicherung passiert ist, geht in der Datenbank verloren. Das steht im Dialog.

**Als Skript:** `restore.php`, eine einzelne Datei ohne Abhängigkeiten.
- Funktioniert auch, wenn Nextcloud nicht mehr startet, und nur auf der Kommandozeile, nie über den Browser.
- Befehle: `pruefen`, `auflisten`, `entpacken`, `einspielen`.
- Das Passwort wird abgefragt und nie als Parameter übergeben.
- Die `config.php` wird nur entpackt und nie automatisch überschrieben.
- Eine Kopie des Skripts und die Anleitung legt die App neben die Sicherungen, damit beides im WebDAV-Backup liegt.

Die Anleitung beschreibt auch den Fall „Server komplett weg“: Nextcloud gleicher Version installieren, `config.php` übernehmen und Zugangsdaten anpassen, Datenbank einspielen, Dateien aus dem WebDAV-Backup zurückholen, dann `occ files:scan --all` und `occ maintenance:data-fingerprint`.

---

## 6. Technik

- **Server:** PHP ab 8.3 (Nextcloud 35 unterstützt 8.3 bis 8.5), nur öffentliche Nextcloud-Schnittstellen (`OCP`). Wo das nicht reicht, etwa beim Papierkorb, die Stelle kapseln und begründen.
- **Oberfläche:** Vue mit den offiziellen Nextcloud-Komponenten, gebaut mit Vite. Fertige Dateien liegen im Release, auf dem Server wird nichts gebaut.
- **Versionen:** `min-version` ist 35. `max-version` ist immer die höchste **getestete** Version. Für jede neue Nextcloud-Version erscheint nach grünen Tests ein Release.
- **Eigene Tabellen:** Sortierverlauf, Sicherungen, Meldungsstatus.
- **Systemprüfung:** PHP-Version und Erweiterungen (Web und Kommandozeile), Datenbanktyp, Zeit- und Speicherlimit, freier Platz, Cron-Modus, Größe der Datenbank, Dauer der letzten Sicherung.

```
appinfo/        Beschreibung der App und Routen
lib/            PHP: Controller, Sortieren, Backup, Restore, Hintergrundjobs, occ-Befehle
src/            Vue-Oberfläche
tools/          restore.php, update.sh, cron-start.php
tests/          PHP-, Oberflächen- und Gesamttests
docs/           Installation, Wiederherstellung, Dateiformat
Plan.md  CLAUDE.md  README.md  CHANGELOG.md  LICENSE
```

### Update-Skript `update.sh`

1. Neueste Version auf GitHub ermitteln und mit der installierten vergleichen.
2. Paket laden und Prüfsumme vergleichen.
3. Datenbank sichern, alten App-Ordner beiseitelegen.
4. Neue Version einsetzen und `occ upgrade` ausführen.
5. Bei einem Fehler die alte Version zurücksetzen und verständlich melden.

Pfade und PHP-Befehl stehen in einer lokalen Datei auf dem Server, nicht im Repo. Das Skript prüft vorher, ob SSH-Benutzer und Webserver-Benutzer zusammenpassen.

---

## 7. Regeln für Sicherheit und Qualität

- Das Repo ist öffentlich: keine echten Domains, Kontonamen, Pfade, Passwörter oder Sicherungen, auch nicht in Tests und Bildern.
- Passwörter und Schlüssel erscheinen nie in Protokollen, Fehlermeldungen oder Prozesslisten.
- Jede Aktion prüft Rechte auf dem Server. Alle ändernden Aufrufe aus der Oberfläche nutzen den CSRF-Schutz von Nextcloud.
- Der Sortierer überschreibt und löscht nie Dateien.
- Versionsnummern nach SemVer. Ein Tag löst Tests, Paketbau, Prüfsumme und GitHub-Release aus.
- Der eigene Code steht unter MIT. Mitgelieferte Bibliotheken behalten ihre Lizenz; die Nextcloud-Oberflächenkomponenten stehen zum Teil unter AGPL. Lizenzen aller Abhängigkeiten prüfen, ihre Texte ins Release-Paket legen und in der README erklären, dass für das fertige Paket auch diese Bedingungen gelten.
- Dependabot ist aktiv, Abhängigkeiten bleiben auf das Nötige begrenzt.

---

## 8. Phasen

### Phase 1 – Grundgerüst
- [x] Repo, `CLAUDE.md`, Lizenz, Testinstanz mit Nextcloud 35 und MariaDB
- [x] App mit Navigation, Rechten, Einstellungen und Systemprüfung
- [x] Automatische Tests und Paketbau auf GitHub

**Fertig, wenn** die App sich in der Testinstanz installieren lässt und nur berechtigte Konten ihre Bereiche sehen.

### Phase 2 – Datei-Sortierer
- [x] Eingangsordner, Dateiliste, PDF-Vorschau
- [x] Name, Tags, Ordnersuche, neu anlegen
- [x] Sortieren mit Konfliktdialog, nächste Datei, Merken
- [x] Rückgängig und Verlauf

**Fertig, wenn** 20 Test-PDFs nacheinander sortiert und alle Vorgänge zurückgenommen werden können, ohne dass eine Datei verloren geht oder überschrieben wird.

### Phase 3 – Datenbank-Backup
- [x] Momentaufnahme, Komprimierung, Verschlüsselung, Prüfung
- [x] Ablage in Nextcloud, Zeitplan, Cron-Adresse, Sperre
- [x] Aufbewahrung, Meldungen, Übersicht

**Fertig, wenn** eine Sicherung sofort per WebDAV mit dem Backup-Konto ladbar ist und Fehlerfälle (voller Speicher, Abbruch, falsches Ziel) gemeldet werden.

### Phase 4 – Wiederherstellung
- [x] `restore.php` mit allen Befehlen
- [x] Wiederherstellung in der App mit Zurücknehmen
- [x] Anleitung für alle Fälle

**Fertig, wenn** der automatische Test besteht: Daten anlegen, sichern, Datenbank zerstören, mit beiden Wegen wiederherstellen, alle Tabellen vergleichen. Dabei auch Umlaute, Emojis, leere Werte und Binärdaten prüfen.

### Phase 5 – Release 1.0.0
- [x] `update.sh` mit Rückfall auf die alte Version
- [x] Installationsanleitung für All-Inkl, Bilder mit Beispieldaten
- [x] Vollständiger Testlauf, dann Release 1.0.0

---

## 9. Was der Betreiber selbst machen muss

**Vor dem Start**
- [x] Leeres öffentliches GitHub-Repo bereitstellen oder Claude Code das Anlegen erlauben

**Nach dem Release, zuerst auf der Testinstanz**
- [ ] App installieren und Systemprüfung ansehen
- [ ] Sortierkonto und Eingangsordner festlegen
- [ ] Backup-Konto und Ordner wählen, Ordner lesend für das eigene Konto freigeben
- [ ] Backup-Passwort im Passwortmanager speichern
- [ ] Cronjob im Kundenmenü anlegen und Testmeldung verschicken
- [ ] Eine Sicherung wiederherstellen und das Ergebnis kontrollieren
- [ ] Am nächsten Tag prüfen, ob die Datei im WebDAV-Backup angekommen ist

Erst danach auf der produktiven Nextcloud installieren. Sie muss vorher auf Version 35 sein.

---

## 10. Bewusst nicht enthalten

- Texterkennung, automatische Namensvorschläge und KI
- Andere Dateitypen als PDF
- Sicherung der Nutzerdateien, das übernimmt das WebDAV-Backup
- Veröffentlichung im Nextcloud-App-Store
