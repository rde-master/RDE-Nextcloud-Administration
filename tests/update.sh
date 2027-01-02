#!/usr/bin/env bash
# Prüft tools/update.sh gegen eine eigene Wegwerf-Nextcloud und nachgestellte Releases.
set -euo pipefail
cd "$(dirname "$0")/.."
export TEST_PORT=8047 TEST_MAIL_PORT=8048
compose() { docker compose -p rde-nextcloud-administration-update -f tests/compose.yml -f tests/update.yml "$@"; }
run() { compose exec -T -u www-data nextcloud "$@"; }
occ() { run php occ "$@"; }
trap 'compose down -v >/dev/null 2>&1' EXIT

APP=rde_nextcloud_administration
DIR=/var/www/html/custom_apps/$APP
OLD=$(sed -n 's:.*<version>\(.*\)</version>.*:\1:p' "build/$APP/appinfo/info.xml")

compose up -d --quiet-pull 2>/dev/null
for _ in $(seq 120); do
	# Der Webserver antwortet erst, wenn das Startskript nichts mehr an der config.php ändert.
	grep -q '"installed":true' <<<"$(compose exec -T nextcloud curl -fs http://localhost/status.php 2>/dev/null)" && break
	sleep 1
done
compose cp "build/$APP" nextcloud:/tmp/app 2>/dev/null
compose cp tests/fixtures/releases.php nextcloud:/tmp/releases.php 2>/dev/null
compose exec -T nextcloud sh -c "cp -r /tmp/app $DIR && chown -R www-data: $DIR /tmp/app && install -d -o www-data /tmp/rel /tmp/rde && install -o www-data -m 755 $DIR/tools/update.sh /tmp/rde/ && printf '\n# alte Kopie\n' >> /tmp/rde/update.sh"
run sh -c 'printf "NEXTCLOUD=/var/www/html/\nPHP=php\nRELEASES=http://127.0.0.1:8099\n" > /tmp/rde/update.conf'
compose exec -d -u www-data nextcloud php -S 127.0.0.1:8099 /tmp/releases.php
occ app:enable $APP >/dev/null

# release <version> <Befehl, der das Paket verändert>
release() {
	run bash -euc "
		rm -rf /tmp/rel/* /tmp/new; mkdir /tmp/new; cp -r /tmp/app /tmp/new/$APP; cd /tmp/new/$APP
		sed -i 's:<version>.*</version>:<version>$1</version>:' appinfo/info.xml
		${2:-true}
		tar -czf /tmp/rel/$APP.tar.gz -C /tmp/new $APP
		cd /tmp/rel; sha256sum $APP.tar.gz > $APP.tar.gz.sha256; echo $1 > version"
}
# expect <Name> <Exitcode> <Text> <Version danach> [Angaben …]
expect() {
	local name=$1 code=$2 text=$3 version=$4 output actual=0
	shift 4
	output=$(run bash /tmp/rde/update.sh "$@" 2>&1) || actual=$?
	if [ "$actual" -ne "$code" ] || ! grep -qF "$text" <<<"$output"; then
		printf '✘ %s: Exitcode %s\n%s\n' "$name" "$actual" "$output"; exit 1
	fi
	run grep -qF "<version>$version</version>" $DIR/appinfo/info.xml || { echo "✘ $name: falsche Version"; exit 1; }
	grep -q '"maintenance":false,"needsDbUpgrade":false' <<<"$(occ status --output=json)" || { echo "✘ $name: Nextcloud nicht bereit"; occ status; exit 1; }
	grep -q rde:backup <<<"$(occ list rde)" || { echo "✘ $name: App läuft nicht"; exit 1; }
	run test ! -e /var/www/html/custom_apps/.rde_update || { echo "✘ $name: Reste im App-Ordner"; exit 1; }
	[ -z "${AUSGABE:-}" ] || printf '%s\n' "$output"
	echo "✓ $name"
}

release "$OLD"
expect 'Schon aktuell' 0 'nichts zu tun' "$OLD"
release 99.0.0
expect 'Nur prüfen' 0 'neueste Version: 99.0.0' "$OLD" --pruefen
expect 'Ohne eingerichtetes Backup kein Update' 1 'Ohne Sicherung kein Update' "$OLD"
run sh -c "echo x >> /tmp/rel/$APP.tar.gz"
expect 'Falsche Prüfsumme' 1 'Die Prüfsumme stimmt nicht' "$OLD" --ohne-sicherung
release 99.0.0 "sed -i 's/min-version=\"35\"/min-version=\"77\" /; s/max-version=\"35\"/max-version=\"78\"/' appinfo/info.xml"
expect 'Unpassende Nextcloud' 1 'braucht Nextcloud 77' "$OLD" --ohne-sicherung
release 99.0.0 "echo 'kaputt(' >> lib/AppInfo/Application.php"
expect 'Kaputte Version: zurück zur alten' 1 "läuft wieder mit Version $OLD" "$OLD" --ohne-sicherung
release 99.0.0 "n=Version990000Date20270101000000
	sed \"s/class Version[0-9A-Za-z]*/class \$n/; s/ISchemaWrapper {/ISchemaWrapper { throw new \\\\Exception('Absicht');/\" lib/Migration/Version000300*.php > lib/Migration/\$n.php"
expect 'Gescheitertes Datenbank-Upgrade: zurück zur alten' 1 "läuft wieder mit Version $OLD" "$OLD" --ohne-sicherung

run sh -c "mkdir custom_apps/.rde_update && echo 999999 > custom_apps/.rde_update/pid && mv $DIR custom_apps/.rde_update/alt"
occ maintenance:mode --on >/dev/null
expect 'Hart beendetes Update wird repariert' 1 "läuft wieder mit Version $OLD" "$OLD"

api() { curl -s --fail-with-body -o build/antwort.json -u admin:admin-Test-2027 -H 'OCS-APIRequest: true' -H 'Content-Type: application/json' -X "$1" "http://127.0.0.1:$TEST_PORT/index.php/apps/$APP/api/backup/$2" -d "$3" || { cat build/antwort.json; exit 1; }; }
compose exec -T -u www-data -e OC_PASS=konto-Test-2027 nextcloud php occ user:add --password-from-env backup >/dev/null
api PUT settings '{"account":"backup","path":"/Sicherungen","start":"01:30","retryUntil":"02:30","alarm":"02:45","recipients":[]}'
api POST password/confirm '{"password":"Update-Test-Passwort"}'
release 99.0.0
expect 'Update mit Sicherung' 0 'Fertig: Version 99.0.0 läuft.' 99.0.0
run sh -c 'echo OHNE_TAR=1 >> /tmp/rde/update.conf'
release 99.0.1
expect 'Update ohne tar' 0 'Fertig: Version 99.0.1 läuft.' 99.0.1
run sh -c 'ls data/backup/files/Sicherungen/*.rdebak' >/dev/null
run cmp "$DIR/tools/update.sh" /tmp/rde/update.sh
echo "✓ Sicherung liegt vor, update.sh ist erneuert"
