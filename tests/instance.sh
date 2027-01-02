#!/usr/bin/env bash
# Testinstanz: instance.sh up | reload | down | occ <befehl>
set -euo pipefail
cd "$(dirname "$0")"
compose() { docker compose -f compose.yml "$@"; }
occ() { compose exec -T -u www-data "${env[@]}" nextcloud php occ "$@"; }
env=()
case "${1:-}" in
up)
	compose up -d --quiet-pull
	# Erst wenn der Webserver antwortet, ist das Startskript fertig. Vorher schreibt es noch in die config.php
	# und kann dabei die Einstellungen von unten überschreiben.
	for _ in $(seq 120); do
		if grep -q '"installed":true' <<<"$(compose exec -T nextcloud curl -fs http://localhost/status.php 2>/dev/null)"; then ready=1; break; fi
		sleep 1
	done
	[ -n "${ready:-}" ] || { echo "Nextcloud ist nicht gestartet." >&2; compose logs --tail 40 >&2; exit 1; }
	occ app:enable rde_nextcloud_administration
	occ config:system:set auth.bruteforce.protection.enabled --type=boolean --value=false
	occ config:system:set ratelimit.protection.enabled --type=boolean --value=false
	occ app:disable firstrunwizard || true
	occ config:system:set mail_smtpmode --value=smtp
	occ config:system:set mail_smtphost --value=mail
	occ config:system:set mail_smtpport --value=1025
	occ config:system:set mail_from_address --value=nextcloud
	occ config:system:set mail_domain --value=example.org
	env=(-e OC_PASS=konto-Test-2027)
	for user in sortierer backup normal; do
		occ user:info "$user" >/dev/null 2>&1 || occ user:add --password-from-env "$user"
	done
	occ user:setting admin settings email admin@example.org
	;;
reload)
	# Nach einem neuen Paket: PHP-Zwischenspeicher leeren und die Datenbank der App angleichen.
	compose exec -T nextcloud apache2ctl graceful 2>/dev/null
	occ upgrade --no-interaction >/dev/null || [ $? -eq 3 ]
	;;
down) compose down -v ;;
occ) shift; occ "$@" ;;
*) echo "Aufruf: $0 up | reload | down | occ <befehl>" >&2; exit 2 ;;
esac
