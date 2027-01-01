#!/usr/bin/env bash
# Aktualisiert die App RDE-Nextcloud-Administration. Aufruf per SSH:
#   bash update.sh                    neueste Version einsetzen
#   bash update.sh --pruefen          nur nachsehen
#   bash update.sh --ohne-sicherung   ohne vorherige Sicherung der Datenbank
# Einstellungen stehen in update.conf daneben, Vorlage: update.conf.example
# shellcheck disable=SC1111 # deutsche Anführungszeichen in Meldungen
set -euo pipefail

APP=rde_nextcloud_administration
RELEASES=https://github.com/rde-master/RDE-Nextcloud-Administration/releases

say() { printf '%s\n' "$*"; }
fail() { printf 'Fehler: %s\n' "$*" >&2; exit 1; }
php() { command "$PHP" "$@"; }
occ() { php "$NEXTCLOUD/occ" --no-ansi --no-interaction "$@"; }

# PHP statt curl, weil es auf jedem Webspace vorhanden ist.
# latest: gibt die Versionsnummer aus. Sonst: lädt die Adresse in eine Datei.
download() {
	php -r '
		[, $url, $file] = $argv;
		$curl = curl_init($url);
		$out = $file === "latest" ? null : fopen($file, "xb");
		curl_setopt_array($curl, [CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 5, CURLOPT_FAILONERROR => true,
			CURLOPT_CONNECTTIMEOUT => 20, CURLOPT_TIMEOUT => 600, CURLOPT_USERAGENT => "update.sh"]
			+ ($out === null ? [CURLOPT_NOBODY => true] : [CURLOPT_FILE => $out]));
		if (curl_exec($curl) === false) {
			fwrite(STDERR, curl_error($curl) . "\n");
			exit(1);
		}
		if ($out === null) {
			// GitHub leitet von /latest auf /tag/v1.2.3 weiter.
			if (!preg_match("~/tag/v(\d+\.\d+\.\d+)$~", curl_getinfo($curl, CURLINFO_EFFECTIVE_URL), $match)) {
				fwrite(STDERR, "Es gibt noch kein Release.\n");
				exit(1);
			}
			echo $match[1];
		}' "$1" "$2"
}

# Nicht jeder Webspace bietet tar an.
unpack() {
	if [ -z "${OHNE_TAR:-}" ] && command -v tar >/dev/null; then
		tar -xzf "$1" -C "$2" --no-same-owner
	else
		php -r '(new PharData($argv[1]))->extractTo($argv[2]);' "$1" "$2" && chmod -R u=rwX,go=rX "$2"
	fi
}

# Liest die Version aus der info.xml eines App-Ordners.
app_version() {
	php -r '$xml = simplexml_load_file($argv[1] . "/appinfo/info.xml"); $xml || exit(1); echo $xml->version;' "$1"
}

# Passt das neue Paket zu dieser Nextcloud und diesem PHP?
compatible() {
	php -r '
		$need = simplexml_load_file($argv[1] . "/appinfo/info.xml")->dependencies;
		$cut = fn ($version, $like) => implode(".", array_slice(explode(".", $version), 0, count(explode(".", $like))));
		foreach (["Nextcloud" => [$need->nextcloud, $argv[2]], "PHP" => [$need->php, PHP_VERSION]] as $name => [$range, $have]) {
			$min = (string)$range["min-version"];
			$max = (string)$range["max-version"];
			if (($min !== "" && version_compare($cut($have, $min), $min, "<")) || ($max !== "" && version_compare($cut($have, $max), $max, ">"))) {
				echo "Die neue Version braucht $name $min bis $max, hier läuft $have.";
				exit;
			}
		}' "$1" "$2"
}

# Läuft bei jedem Ende des Skripts, auch bei Abbruch oder getrennter SSH-Verbindung.
cleanup() {
	local code=$?
	trap - EXIT
	trap '' INT TERM HUP
	set +e
	[ -n "${work:-}" ] || exit "$code"
	if [ -n "${swapping:-}" ]; then
		say "Das Update ist fehlgeschlagen. Die alte Version wird zurückgesetzt …" >&2
		if restore_old; then
			say "Die Nextcloud läuft wieder mit Version $installed." >&2
		else
			say "Das Zurücksetzen hat nicht vollständig geklappt. Bitte von Hand prüfen:" >&2
			say "  Alte Version:  $work/alt (gehört nach $target)" >&2
			say "  Wartungsmodus: $PHP $NEXTCLOUD/occ maintenance:mode --off" >&2
			exit 1
		fi
		code=1
	fi
	rm -rf "$work"
	exit "$code"
}

restore_old() {
	if [ -d "$work/alt" ]; then
		rm -rf "$work/gescheitert"
		[ ! -e "$target" ] || mv "$target" "$work/gescheitert" || return 1
		mv "$work/alt" "$target" || return 1
	fi
	occ maintenance:mode --off >/dev/null 2>&1 || return 1
	# Damit ein späterer Versuch das Upgrade wiederholt und Nextcloud die alte Version nicht für ein Downgrade hält.
	occ config:app:set "$APP" installed_version --value="$installed" >/dev/null 2>&1 || return 1
	occ app:enable "$APP" >/dev/null || return 1
	[ "$(app_version "$target")" = "$installed" ] && healthy
}

# Startet die App wirklich und ist Nextcloud bereit?
healthy() {
	grep -q '"maintenance":false,"needsDbUpgrade":false' <<<"$(occ status --output=json)" && grep -q 'rde:backup' <<<"$(occ list rde 2>/dev/null)"
}

# Setzt die alte Version zurück, wenn ein früherer Lauf hart beendet wurde, zum Beispiel durch einen Neustart des Servers.
recover() {
	local folder
	for folder in "$NEXTCLOUD"/*/.rde_update; do
		[ -d "$folder" ] || continue
		if kill -0 "$(cat "$folder/pid" 2>/dev/null || echo x)" 2>/dev/null; then
			fail "Es läuft schon ein Update."
		fi
		if [ -d "$folder/alt" ]; then
			installed=$(app_version "$folder/alt") || fail "Die alte Version in $folder/alt ist nicht lesbar."
			target=$(dirname "$folder")/$APP
			work=$folder
			swapping=1
			trap cleanup EXIT
			fail "Ein früheres Update wurde mittendrin beendet. Danach bitte noch einmal starten."
		fi
		rm -rf "$folder"
	done
}

main() {
	local only_check='' backup=1 argument here
	for argument in "$@"; do
		case "$argument" in
		--pruefen) only_check=1 ;;
		--ohne-sicherung) backup='' ;;
		*) fail "Unbekannte Angabe „$argument“. Möglich sind --pruefen und --ohne-sicherung." ;;
		esac
	done

	here=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)
	NEXTCLOUD='' PHP=php
	[ -f "$here/update.conf" ] || fail "Neben update.sh fehlt die Datei update.conf. Vorlage: update.conf.example"
	# shellcheck source=/dev/null
	. "$here/update.conf"
	NEXTCLOUD=${NEXTCLOUD%/}
	[ -f "$NEXTCLOUD/occ" ] || fail "In „$NEXTCLOUD“ liegt keine Nextcloud. Bitte NEXTCLOUD in update.conf prüfen."
	command -v "$PHP" >/dev/null || fail "Den Befehl „$PHP“ gibt es nicht. Bitte PHP in update.conf prüfen."
	php -r 'exit(PHP_VERSION_ID >= 80300 && PHP_SAPI === "cli" && extension_loaded("curl") && extension_loaded("simplexml") ? 0 : 1);' \
		|| fail "„$PHP“ ist kein PHP ab 8.3 für die Kommandozeile oder es fehlen die Erweiterungen curl und simplexml."

	# Der Webserver muss die neuen Dateien lesen und Nextcloud sie später ersetzen können.
	local owner
	owner=$(php -r 'echo fileowner($argv[1]);' "$NEXTCLOUD/config/config.php") || fail "Die config.php ist nicht lesbar."
	[ "$owner" = "$(id -u)" ] || fail "Die Nextcloud gehört einem anderen Benutzer als dem, der hier angemeldet ist ($(id -un)). Bitte mit dem Benutzer der Nextcloud anmelden."

	recover
	local status version
	status=$(occ status --output=json) || fail "occ startet nicht. Bitte zuerst die Nextcloud prüfen."
	grep -q '"maintenance":false' <<<"$status" || fail "Die Nextcloud ist im Wartungsmodus."
	grep -q '"needsDbUpgrade":false' <<<"$status" || fail "Für die Nextcloud steht noch ein Upgrade aus. Bitte zuerst „occ upgrade“ ausführen."
	version=$(php -r 'echo json_decode($argv[1], true)["versionstring"];' "$status")

	target=$(occ app:getpath "$APP") || fail "Die App ist nicht installiert. Die Erstinstallation steht in docs/Installation.md."
	installed=$(app_version "$target") || fail "Die installierte Version ist nicht lesbar."
	local latest
	latest=$(download "$RELEASES/latest" latest) || fail "Die neueste Version war nicht zu ermitteln."
	say "Installiert: $installed, neueste Version: $latest"
	if php -r 'exit(version_compare($argv[1], $argv[2], ">=") ? 0 : 1);' "$installed" "$latest"; then
		say "Es gibt nichts zu tun."
		return
	fi
	[ -z "$only_check" ] || return 0

	# Der Punkt am Anfang verbirgt den Ordner vor Nextcloud. Im selben Ordner ist das Verschieben ein einziger Schritt.
	local folder
	folder=$(dirname "$target")/.rde_update
	[ -w "$(dirname "$target")" ] && [ -w "$target" ] || fail "Der App-Ordner ist nicht beschreibbar: $target"
	mkdir "$folder" 2>/dev/null || fail "Es läuft schon ein Update, oder ein Rest davon liegt noch in $folder."
	echo $$ >"$folder/pid"
	work=$folder
	trap cleanup EXIT
	trap 'exit 130' INT TERM HUP

	say "Das Paket wird geladen …"
	local package=$work/$APP.tar.gz
	download "$RELEASES/download/v$latest/$APP.tar.gz" "$package" || fail "Das Paket war nicht zu laden."
	download "$RELEASES/download/v$latest/$APP.tar.gz.sha256" "$package.sha256" || fail "Die Prüfsumme war nicht zu laden."
	[ "$(cut -d' ' -f1 "$package.sha256")" = "$(php -r 'echo hash_file("sha256", $argv[1]);' "$package")" ] \
		|| fail "Die Prüfsumme stimmt nicht. Es wurde nichts geändert."
	mkdir "$work/neu"
	unpack "$package" "$work/neu" || fail "Das Paket ließ sich nicht entpacken."
	[ "$(app_version "$work/neu/$APP")" = "$latest" ] || fail "Das Paket enthält eine andere Version als angegeben."
	local problem
	problem=$(compatible "$work/neu/$APP" "$version") || fail "Die Voraussetzungen ließen sich nicht prüfen."
	[ -z "$problem" ] || fail "$problem"

	if [ -n "$backup" ]; then
		say "Die Datenbank wird gesichert …"
		occ rde:backup || fail "Ohne Sicherung kein Update. Ist das Datenbank-Backup noch nicht eingerichtet, geht es mit --ohne-sicherung."
	fi

	say "Version $latest wird eingesetzt …"
	swapping=1
	occ maintenance:mode --on >/dev/null
	mv "$target" "$work/alt"
	mv "$work/neu/$APP" "$target"
	local code=0
	occ upgrade >"$work/upgrade.log" 2>&1 || code=$?
	# 3 heißt: nichts zu tun.
	if [ "$code" -ne 0 ] && [ "$code" -ne 3 ]; then
		cp "$work/upgrade.log" "$here/update-fehler.log" && chmod 600 "$here/update-fehler.log"
		fail "„occ upgrade“ ist gescheitert. Die Meldungen stehen in $here/update-fehler.log"
	fi
	occ maintenance:mode --off >/dev/null
	[ "$(occ config:app:get "$APP" installed_version)" = "$latest" ] || fail "Nextcloud hat die neue Version nicht übernommen."
	healthy || fail "Die neue Version startet nicht."
	# Erst umbenennen: Wird das Löschen unterbrochen, darf der nächste Lauf den Rest nicht für die alte Version halten.
	mv "$work/alt" "$work/ersetzt"
	swapping=''

	# Auch eine Kopie dieses Skripts außerhalb der App bleibt so aktuell.
	if [ "$here" != "$target/tools" ] && ! cmp -s "$target/tools/update.sh" "$here/update.sh"; then
		if ! { cp "$target/tools/update.sh" "$here/.update.sh.neu" && mv "$here/.update.sh.neu" "$here/update.sh"; }; then
			say "Hinweis: update.sh selbst ließ sich nicht erneuern."
		fi
	fi
	# Liegt update.conf im App-Ordner, zieht sie mit um.
	if [ -f "$work/ersetzt/tools/update.conf" ]; then
		cp -p "$work/ersetzt/tools/update.conf" "$target/tools/update.conf"
	fi
	say "Fertig: Version $latest läuft."
}

main "$@"
exit
