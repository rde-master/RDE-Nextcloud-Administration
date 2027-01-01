# Dateiformat `.rdebak`, Version 1

Alle Zahlen sind vorzeichenlos, 32 Bit, höchstwertiges Byte zuerst.

## Hülle

| Inhalt | Länge |
|---|---|
| `RDEBAK1\n` | 8 |
| Länge des Kopfes | 4 |
| Kopf, JSON in UTF-8 | wie angegeben, höchstens 65536 |
| Kopf des `secretstream` | 24 |
| Blöcke: je Länge (4) und verschlüsselte Daten | bis zum Dateiende |

Der JSON-Kopf ist lesbar: `format` (1), `created`, `nextcloud`, `passwordId`, `kdf` (`argon2id13`), `salt` (Base64, 16 Byte), `ops`, `memory` (Byte), `cipher`, `compression`.

**Schlüssel:** `crypto_pwhash` aus libsodium mit Argon2id v1.3, 32 Byte, mit `salt`, `ops` und `memory` aus dem Kopf.

**Verschlüsselung:** `crypto_secretstream_xchacha20poly1305`. Beim ersten Block sind alle Bytes vom Dateianfang bis zum Ende des JSON-Kopfes die zusätzlichen Daten (AD), bei allen weiteren ist AD leer. Der letzte Block trägt `TAG_FINAL`, danach endet die Datei. Ein Block enthält höchstens 262144 Byte Klartext.

Die entschlüsselten Blöcke ergeben aneinandergereiht einen gzip-Datenstrom.

## Datensätze

Der entpackte Datenstrom besteht aus Datensätzen: Typ (1 Byte), Länge (4), Inhalt.

| Typ | Inhalt |
|---|---|
| `M` | JSON: Angaben zur Nextcloud, einmal am Anfang |
| `T` | JSON: `name` ohne Präfix, `columns`, `create` (Ausgabe von `SHOW CREATE TABLE`) |
| `R` | Zeilen der zuletzt begonnenen Tabelle, beliebig oft |
| `E` | JSON: Ende der Tabelle mit `name`, `rows`, `sha256` |
| `C` | `config.php`, unverändert |
| `Z` | JSON: Inhaltsverzeichnis, einmal am Ende: die Angaben aus `M`, dazu `tables` (je `name`, `rows`, `sha256`) und `config` (SHA-256) |

Eine Zeile enthält ihre Werte in der Reihenfolge von `columns`. Jeder Wert ist entweder `00` für `NULL` oder `01`, Länge (4) und Inhalt. Zeitstempel gelten in UTC. `sha256` einer Tabelle ist die Prüfsumme über den Inhalt aller ihrer `R`-Datensätze.
