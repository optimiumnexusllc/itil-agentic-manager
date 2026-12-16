#!/usr/bin/env bash
# Premier démarrage de l'image système : identité propre à la machine, disque étendu, puis installation de l'application.
set -uo pipefail
DIR=/opt/itil-agentic-manager DONE=/var/lib/itil-firstboot/fait
touch /run/itil-firstboot
trap 'rm -f /run/itil-firstboot' EXIT

root="$(findmnt -no SOURCE /)"
disk="/dev/$(lsblk -no PKNAME "$root" | head -n 1)"
if growpart "$disk" "$(cat "/sys/class/block/${root##*/}/partition")"; then resize2fs "$root"; fi

if [[ ! -f /var/lib/itil-firstboot/compte.fait ]]; then
  # Aucun mot de passe commun à toutes les images : il est tiré au sort ici et affiché sur la console de la machine
  password="$(LC_ALL=C tr -dc 'a-hjkmnp-z2-9' < /dev/urandom | head -c 12)"
  if [[ -n "$password" ]] && echo "itil:$password" | chpasswd; then
    install -d /var/lib/itil-firstboot
    (umask 077; getent shadow itil | cut -d: -f2 | sha256sum > /var/lib/itil-firstboot/acces-initial)
    # Avec une clé SSH, un mot de passe expiré bloquerait la connexion par clé
    [[ -s /home/itil/.ssh/authorized_keys ]] || chage -d 0 itil
    cat /etc/issue > /etc/issue.sans-acces
    chmod 600 /etc/issue # lu par root sur la console, par personne d'autre
    if grep -q '^UI=en' /etc/itil-os.conf; then
      printf '  First login: \e[1;97mitil\e[0m / \e[1;33m%s\e[0m (to be changed)\n\n' "$password" >> /etc/issue
    else
      printf '  Première connexion : \e[1;97mitil\e[0m / \e[1;33m%s\e[0m (à changer)\n\n' "$password" >> /etc/issue
    fi
    touch /var/lib/itil-firstboot/compte.fait
    systemctl --no-block restart getty@tty1.service
  fi
fi

[[ "${1:-}" != --system-only ]] || { touch "$DONE"; exit 0; }
for _ in $(seq 60); do ip -4 route show default | grep -q . && break; sleep 2; done
ip="$(ip -4 -o route get 1.1.1.1 2> /dev/null | sed -n 's/.* src \([0-9.]*\).*/\1/p')"
[[ -n "$ip" ]] || { echo "Pas de réseau : nouvel essai au prochain démarrage, ou « systemctl restart itil-firstboot »."; exit 1; }
cd "$DIR" || exit 1
if [[ -r /etc/itil-install.conf ]]; then # déposé par cloud-init ou à la construction de l'image
  grep -q '^PUBLIC_URL=.' /etc/itil-install.conf || set -- --url "https://$ip"
  ./install.sh --config /etc/itil-install.conf "$@"; rc=$?
else
  ./install.sh --url "https://$ip" --schedule; rc=$?
fi
# 3 : application en service, un composant facultatif à reprendre
case $rc in 0|3) touch "$DONE" ;; *) exit $rc ;; esac
