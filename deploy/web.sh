#!/usr/bin/env bash
set -eo pipefail
source /etc/apache2/envvars # ce fichier Debian lit des variables non définies
set -u
rm -f "$APACHE_PID_FILE"
defines=()
[[ "$PUBLIC_URL" == https://* && "${BEHIND_PROXY:-0}" != 1 ]] && defines+=(-D Tls)
[[ "${BEHIND_PROXY:-0}" == 1 ]] && defines+=(-D BehindProxy)
[[ "${ALLOW_SETUP_WIZARD:-0}" == 1 ]] && defines+=(-D SetupWizard)
[[ "$PUBLIC_URL" == https://* ]] && defines+=(-D SecureCookie)
if [[ "${TRUSTED_PROXY:-}" == reseau ]]; then # le proxy est un conteneur de la même composition
  TRUSTED_PROXY="$(python3 -c 'import socket, struct
for l in open("/proc/net/route").read().splitlines()[1:]:
    f = l.split()
    if f[1] != "00000000" and f[2] == "00000000" and f[0] != "lo":
        ip = lambda h: socket.inet_ntoa(struct.pack("<L", int(h, 16))); print(ip(f[1]) + "/" + ip(f[7])); break')"
fi
if [[ -z "${TRUSTED_PROXY:-}" ]]; then # par défaut : la passerelle Docker, seule source des connexions publiées
  gw="$(awk '$2 == "00000000" {print $3; exit}' /proc/net/route)"
  [[ -z "$gw" ]] || TRUSTED_PROXY="$((16#${gw:6:2})).$((16#${gw:4:2})).$((16#${gw:2:2})).$((16#${gw:0:2}))"
fi
export TRUSTED_PROXY="${TRUSTED_PROXY:-127.0.0.1}"
export PUBLIC_ORIGIN="${PUBLIC_URL%/}"
exec /usr/sbin/apache2 -D FOREGROUND "${defines[@]}"
