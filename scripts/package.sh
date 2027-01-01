#!/usr/bin/env bash
# Baut das Release-Paket aus den fertigen Oberflächendateien: build/<app>.tar.gz und .sha256
set -euo pipefail
cd "$(dirname "$0")/.."
app=rde_nextcloud_administration
[ -n "$(ls js/*.mjs 2>/dev/null)" ] || { echo "Zuerst „npm run build“ ausführen." >&2; exit 1; }

node scripts/licenses.mjs

target="build/$app"
mkdir -p "$target"
# Nur den Inhalt leeren: Der Ordner selbst ist in der Testinstanz eingebunden.
find "$target" -mindepth 1 -delete
for entry in appinfo lib templates img js css tools docs LICENSE README.md CHANGELOG.md; do
	[ ! -e "$entry" ] || cp -R "$entry" "$target/"
done
rm -r "$target/tools/restore"
php scripts/build-restore.php "$target/tools/restore.php"
php -l "$target/tools/restore.php" >/dev/null
find "$target" \( -name '*.map' -o -name 'update.conf' \) -delete
chmod -R u=rwX,go=rX "$target"

tar --sort=name --owner=0 --group=0 --numeric-owner -C build -czf "build/$app.tar.gz" "$app"
(cd build && sha256sum "$app.tar.gz" > "$app.tar.gz.sha256" && cat "$app.tar.gz.sha256")
