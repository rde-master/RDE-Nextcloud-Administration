#!/usr/bin/env bash
# Testinstanz: instance.sh up | down | occ <befehl>
set -euo pipefail
cd "$(dirname "$0")"
compose() { docker compose -f compose.yml "$@"; }
occ() { compose exec -T -u www-data "${env[@]}" nextcloud php occ "$@"; }
env=()
case "${1:-}" in
up)
	compose up -d --quiet-pull
	for _ in $(seq 120); do
		if occ status --output=json 2>/dev/null | grep -q '"installed":true'; then ready=1; break; fi
		sleep 1
	done
	[ -n "${ready:-}" ] || { echo "Nextcloud ist nicht gestartet." >&2; compose logs --tail 40 >&2; exit 1; }
	occ app:enable rde_nextcloud_administration
	occ config:system:set auth.bruteforce.protection.enabled --type=boolean --value=false
	occ config:system:set ratelimit.protection.enabled --type=boolean --value=false
	occ app:disable firstrunwizard || true
	env=(-e OC_PASS=konto-Test-2027)
	for user in sortierer backup normal; do
		occ user:info "$user" >/dev/null 2>&1 || occ user:add --password-from-env "$user"
	done
	;;
down) compose down -v ;;
occ) shift; occ "$@" ;;
*) echo "Aufruf: $0 up | down | occ <befehl>" >&2; exit 2 ;;
esac
