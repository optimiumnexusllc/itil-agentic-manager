#!/usr/bin/env bash
set -eo pipefail
source /etc/apache2/envvars # ce fichier Debian lit des variables non définies
set -u
rm -f "$APACHE_PID_FILE"
defines=()
[[ "$PUBLIC_URL" == https://* && "${BEHIND_PROXY:-0}" != 1 ]] && defines+=(-D Tls)
[[ "${BEHIND_PROXY:-0}" == 1 ]] && defines+=(-D BehindProxy)
[[ "${ALLOW_SETUP_WIZARD:-0}" == 1 ]] && defines+=(-D SetupWizard)
export PUBLIC_ORIGIN="${PUBLIC_URL%/}"
exec /usr/sbin/apache2 -D FOREGROUND "${defines[@]}"
