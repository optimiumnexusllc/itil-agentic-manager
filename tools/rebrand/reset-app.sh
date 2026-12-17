#!/usr/bin/env bash
# Reconstruit app/ à partir d'une archive iTop officielle, puis applique le rebranding.
# Usage : tools/rebrand/reset-app.sh /chemin/iTop-x.y.z.zip
set -euo pipefail
[[ -f "${1:-}" ]] || { echo "Usage : $0 <archive iTop .zip>" >&2; exit 2; }
root="$(cd "$(dirname "$0")/../.." && pwd)"
tmp="$(mktemp -d)"; trap 'rm -rf "$tmp"' EXIT
unzip -q "$1" -d "$tmp"
[[ -f "$tmp/web/approot.inc.php" ]] || { echo "Archive non reconnue : web/approot.inc.php absent" >&2; exit 1; }
find "$tmp/web" -type f -exec chmod 644 {} +
find "$tmp/web" -name '*.sh' -exec chmod 755 {} +
find "$root/suite" -name __pycache__ -prune -exec rm -rf {} + # restes d'un essai local : ils fausseraient le manifeste
php "$root/tools/rebrand/rebrand.php" "$tmp/web"
# app/ n'est remplacé qu'une fois le rebranding réussi
rm -rf "$root/app"
cp -a "$tmp/web" "$root/app"
echo "app/ reconstruit. Contrôler avec : git diff --stat"
