#!/usr/bin/env bash
# Habille le système hôte (Ubuntu 22.04+, Debian 12+) aux couleurs d'ITIL-AGENTIC-MANAGER, ou le rend à son état d'origine.
#   sudo os/brand.sh install [--lang fr|en] [--dir RÉPERTOIRE] [--without boot,ssh,shell]
#   sudo os/brand.sh uninstall
#   sudo os/brand.sh status
#
# Les fichiers des paquets ne sont pas modifiés mais déviés (dpkg-divert, dpkg-statoverride) : les mises à jour
# automatiques continuent de passer et la désinstallation rétablit chaque fichier.
set -euo pipefail

HERE="$(cd "$(dirname "$(readlink -f "$0")")" && pwd)"
LIB=/usr/local/lib/itil-os
STATE=/var/lib/itil-os
GRUB_CFG=/etc/default/grub.d/90-itil.cfg
GRUB_THEME=/boot/grub/themes/itil
SPLASH=/usr/share/plymouth/themes/itil
NAME="ITIL-AGENTIC-MANAGER"
REPO=https://github.com/optimiumnexusllc/itil-agentic-manager
# Messages d'accueil et publicités remplacés par le tableau de bord. Les alertes utiles (disque, noyau) restent.
MOTD_OFF="00-header 10-help-text 10-uname 50-landscape-sysinfo 50-motd-news 88-esm-announce 90-updates-available 91-contract-ua-esm-status 91-release-upgrade 98-reboot-required"
DIVERTED="/etc/issue /etc/issue.net /etc/os-release /etc/lsb-release"

die() { echo "ERREUR : $*" >&2; exit 1; }
say() { echo "  $*"; }
has() { command -v "$1" > /dev/null 2>&1; }

divert() { # écarte un fichier de paquet, une seule fois
  [[ -e "$1" || -L "$1" ]] || return 0
  [[ "$(dpkg-divert --listpackage "$1")" != LOCAL ]] || return 0
  cp -a "$1" "$1.itil-orig"
  dpkg-divert --quiet --local --no-rename --divert "$1.itil-orig" --add "$1"
  rm -f "$1" # /etc/os-release est un lien : sans cela, on écrirait dans /usr/lib
}
undivert() {
  [[ "$(dpkg-divert --listpackage "$1")" == LOCAL && "$(dpkg-divert --truename "$1")" == "$1.itil-orig" ]] || return 0
  dpkg-divert --quiet --local --no-rename --remove "$1"
  mv -f "$1.itil-orig" "$1"
}

boot_space() { (( $(df -P -BM /boot | awk 'NR==2 {sub("M","",$4); print $4}') >= 150 )); }

# Le menu doit rester amorçable quoi qu'il arrive : nouvelle configuration vérifiée avant d'être gardée
refresh_grub() {
  has update-grub && [[ -f /boot/grub/grub.cfg ]] || return 0
  cp -p /boot/grub/grub.cfg "$STATE/grub.cfg.avant"
  if update-grub > "$STATE/update-grub.log" 2>&1 && grub-script-check /boot/grub/grub.cfg; then return 0; fi
  cp -p "$STATE/grub.cfg.avant" /boot/grub/grub.cfg
  return 1
}

install_grub() {
  if ! has update-grub || [[ ! -f /etc/default/grub ]]; then say "menu de démarrage : GRUB absent, ignoré"; return; fi
  install -d "$GRUB_THEME" /etc/default/grub.d
  install -m 644 "$HERE"/grub/*.png "$HERE"/grub/*.pf2 "$GRUB_THEME/"
  local help timeout
  if [[ "$UI" == en ]]; then help="Enter: start    e: edit    c: command line"; timeout="Starting automatically in %d s"
  else help="Entrée : démarrer    e : modifier    c : ligne de commande"; timeout="Démarrage automatique dans %d s"; fi
  sed -e "s|@HELP@|$help|" -e "s|@TIMEOUT@|$timeout|" "$HERE/grub/theme.txt.in" > "$GRUB_THEME/theme.txt"
  cat > "$GRUB_CFG" <<'CFG'
# Habillage ITIL-AGENTIC-MANAGER, posé par os/brand.sh et retiré par « os/brand.sh uninstall ».
# Le nom n'est donné qu'à la génération du menu : grub-install en tire le répertoire EFI, que Secure Boot attend inchangé.
GRUB_DISTRIBUTOR="$(. /usr/lib/os-release; echo "${NAME%% *}")"
case "$0" in
  *grub-mkconfig)
    # Un noyau choisi par son titre ne serait plus retrouvé : dans ce cas les titres d'origine restent
    itil_default="${GRUB_DEFAULT:-0}"
    [ "$itil_default" != saved ] || itil_default="$(sed -n 's/^saved_entry=//p' /boot/grub/grubenv 2> /dev/null)"
    case "$itil_default" in ''|[0-9]*|gnulinux-*|osprober-*) GRUB_DISTRIBUTOR="ITIL-AGENTIC-MANAGER" ;; esac ;;
esac
GRUB_TIMEOUT_STYLE=menu
GRUB_TIMEOUT=5
GRUB_RECORDFAIL_TIMEOUT=10
# Une console série déjà configurée reste utilisable
itil_graphic=1
case "${GRUB_TERMINAL:-} ${GRUB_TERMINAL_OUTPUT:-}" in
  *serial*) GRUB_TERMINAL_INPUT="console serial"; GRUB_TERMINAL_OUTPUT="gfxterm serial" ;;
  *console*) itil_graphic=0 ;; # serveur de nuage : le menu texte est renvoyé vers la console du fournisseur
  *) GRUB_TERMINAL_OUTPUT=gfxterm ;;
esac
if [ "$itil_graphic" = 1 ]; then
  GRUB_TERMINAL=
  GRUB_THEME=/boot/grub/themes/itil/theme.txt
  GRUB_GFXMODE=1920x1080,1280x1024,1280x720,1024x768,auto
  GRUB_GFXPAYLOAD_LINUX=keep
fi
for option in quiet splash; do
  case " ${GRUB_CMDLINE_LINUX_DEFAULT:-} " in *" $option "*) ;; *) GRUB_CMDLINE_LINUX_DEFAULT="${GRUB_CMDLINE_LINUX_DEFAULT:+$GRUB_CMDLINE_LINUX_DEFAULT }$option" ;; esac
done
CFG
  if refresh_grub; then
    if grep -q themes/itil /boot/grub/grub.cfg; then say "menu de démarrage : posé"; else say "menu de démarrage : nom posé, console texte déjà réglée sur ce serveur conservée"; fi
  else rm -rf "$GRUB_THEME" "$GRUB_CFG"; echo "  menu de démarrage : configuration refusée par GRUB, menu d'origine conservé ($STATE/update-grub.log)" >&2; FAILED=1; fi
}

default_splash() { # on|off
  if ! has plymouth-set-default-theme; then # Ubuntu : alternative, qui retrouve seule le thème précédent
    if [[ "$1" == on ]]; then
      update-alternatives --quiet --install /usr/share/plymouth/themes/default.plymouth default.plymouth "$SPLASH/itil.plymouth" 300
      update-alternatives --quiet --set default.plymouth "$SPLASH/itil.plymouth"
    else update-alternatives --quiet --remove default.plymouth "$SPLASH/itil.plymouth"; fi
  elif [[ "$1" == on ]]; then
    [[ -f "$STATE/plymouth-avant" ]] || plymouth-set-default-theme > "$STATE/plymouth-avant" 2> /dev/null || true
    plymouth-set-default-theme itil
  elif [[ -s "$STATE/plymouth-avant" ]]; then plymouth-set-default-theme "$(cat "$STATE/plymouth-avant")" || true; fi
}

install_splash() {
  if [[ ! -d /etc/initramfs-tools ]] || ! has update-initramfs; then say "écran de démarrage : initramfs-tools absent, ignoré"; return; fi
  if ! boot_space; then echo "  écran de démarrage : moins de 150 Mo libres dans /boot, ignoré" >&2; FAILED=1; return; fi
  if ! has plymouthd || [[ ! -e /usr/lib/$(uname -m)-linux-gnu/plymouth/label-pango.so && ! -e /usr/lib/$(uname -m)-linux-gnu/plymouth/label.so ]]; then
    DEBIAN_FRONTEND=noninteractive apt-get install -y -qq --no-install-recommends plymouth plymouth-label > "$STATE/apt.log" 2>&1 \
      || { echo "  écran de démarrage : installation de plymouth impossible ($STATE/apt.log)" >&2; FAILED=1; return; }
  fi
  install -d "$SPLASH"
  install -m 644 "$HERE"/plymouth/*.{png,script,plymouth} "$SPLASH/"
  local key
  for key in boot shutdown reboot updates password; do install -m 644 "$HERE/plymouth/labels/$key.$UI.png" "$SPLASH/label-$key.png"; done
  default_splash on
  echo "FRAMEBUFFER=y" > /etc/initramfs-tools/conf.d/itil-splash
  if update-initramfs -u > "$STATE/initramfs.log" 2>&1; then say "écran de démarrage et d'arrêt : posé"
  else
    # Rien ne doit gêner la prochaine mise à jour du noyau
    default_splash off; rm -rf "$SPLASH" /etc/initramfs-tools/conf.d/itil-splash; update-initramfs -u > /dev/null 2>&1 || true
    echo "  écran de démarrage : échec de update-initramfs, thème d'origine rétabli ($STATE/initramfs.log)" >&2; FAILED=1
  fi
}

install_console() {
  local f dir
  for f in $DIVERTED; do divert "$f"; done
  "$LIB/console/identity.sh"
  printf '// Suit les mises à niveau du système, voir %s\nDPkg::Post-Invoke { "test ! -x %s || %s"; };\n' "$LIB/console/identity.sh" "$LIB/console/identity.sh" "$LIB/console/identity.sh" > /etc/apt/apt.conf.d/90itil-identite
  # /etc/issue : agetty remplace \n (nom), \4 (adresse) et \l (console)
  {
    printf '\e[H\e[J\n'
    sed 's/^/  /' "$HERE/console/logo-16.ans"
    printf '\n  \e[1;97m%s\e[0m\n' "$NAME"
    if [[ "$UI" == en ]]; then printf '  \e[36m\\n\e[0m, web address: https://\\4\n  Type "itil" once logged in to see the service state.\n\n'
    else printf '  \e[36m\\n\e[0m, adresse web : https://\\4\n  Une fois connecté, « itil » affiche l'"'"'état du service.\n\n'; fi
  } > /etc/issue
  if [[ "$UI" == en ]]; then printf '%s\nAuthorized users only. Connections are logged.\n' "$NAME"
  else printf '%s\nAccès réservé aux personnes autorisées. Les connexions sont enregistrées.\n' "$NAME"; fi > /etc/issue.net

  for f in $MOTD_OFF; do
    f="/etc/update-motd.d/$f"
    [[ -f "$f" ]] || continue
    [[ -x "$f" ]] && ! dpkg-statoverride --list "$f" > /dev/null || continue # déjà réglé, par nous ou par l'administrateur
    echo "$(stat -c %a "$f") $f" >> "$STATE/motd"
    dpkg-statoverride --update --add root root 0644 "$f"
  done
  [[ ! -s /etc/motd || -e "$STATE/motd-fixe" ]] || { cp -p /etc/motd "$STATE/motd-fixe"; : > /etc/motd; }
  dir=/etc/update-motd.d; install -d "$dir"
  printf '#!/bin/sh\n# Tableau de bord affiché à la connexion\nexec /usr/local/bin/itil --motd\n' > "$dir/01-itil"; chmod 755 "$dir/01-itil"

  if has setvtrgb; then
    cat > /etc/systemd/system/itil-console.service <<UNIT
[Unit]
Description=Couleurs et taille de texte de la console
After=setvtrgb.service console-setup.service plymouth-quit-wait.service
Before=getty@tty1.service
ConditionPathExists=/dev/tty0

[Service]
Type=oneshot
RemainAfterExit=yes
ExecStart=$LIB/console/init.sh

[Install]
WantedBy=multi-user.target
UNIT
    systemctl enable --quiet itil-console.service 2> /dev/null || true
    [[ ! -d /run/systemd/system || ! -e /dev/tty0 ]] || systemctl restart itil-console.service 2> /dev/null || true
  fi
  say "identité, console et message d'accueil : posés"
}

install_ssh() {
  has sshd || [[ -x /usr/sbin/sshd ]] || { say "SSH : serveur absent, ignoré"; return; }
  local conf=/etc/ssh/sshd_config.d/60-itil.conf
  install -d /etc/ssh/sshd_config.d
  { echo "# Posé par os/brand.sh"; echo "Banner /etc/issue.net"
    ! /usr/sbin/sshd -T 2> /dev/null | grep -qi '^debianbanner' || echo "DebianBanner no"; } > "$conf"
  install -d -m 755 /run/sshd # requis par « sshd -t » quand le service n'a jamais démarré
  if /usr/sbin/sshd -t; then
    [[ ! -d /run/systemd/system ]] || systemctl try-reload-or-restart ssh.service 2> /dev/null || true
    say "bannière SSH : posée"
  else rm -f "$conf"; echo "  bannière SSH : configuration refusée par sshd, rien n'est changé" >&2; FAILED=1; fi
}

install_all() {
  has dpkg-divert || die "Ubuntu ou Debian requis"
  UI=fr DIR="$(readlink -f "$HERE/..")" WITHOUT="" FAILED=0
  # shellcheck disable=SC1091
  [[ ! -r /etc/itil-os.conf ]] || . /etc/itil-os.conf
  while [[ $# -gt 0 ]]; do
    case "$1" in
      --lang) [[ "${2:-}" =~ ^(fr|en)$ ]] || die "--lang fr ou en"; UI="$2"; shift ;;
      --dir) [[ "${2:-}" =~ ^/[A-Za-z0-9._/-]+$ ]] || die "--dir attend un chemin absolu sans espace"; DIR="$2"; shift ;;
      --without) [[ "${2:-}" =~ ^((boot|ssh|shell)(,|$))+$ ]] || die "--without boot,ssh,shell"; WITHOUT="$2"; shift ;;
      *) die "option inconnue : $1" ;;
    esac
    shift
  done
  echo "Habillage du système"
  install -d -m 755 "$LIB/console" "$STATE"
  install -m 644 "$HERE"/console/{logo-256.ans,logo-16.ans,vtrgb} "$LIB/console/"
  install -m 755 "$HERE/console/init.sh" "$HERE/console/identity.sh" "$LIB/console/"
  install -m 755 "$HERE/bin/itil" /usr/local/bin/itil
  printf '# Réglages de la commande itil, écrits par os/brand.sh\nDIR=%q\nUI=%s\nWITHOUT=%s\n' "$DIR" "$UI" "$WITHOUT" > /etc/itil-os.conf
  install_console
  if [[ ",$WITHOUT," != *,shell,* ]]; then install -m 644 "$HERE/console/profile.sh" /etc/profile.d/itil.sh; say "invite de commandes : posée (prochaine connexion)"; else rm -f /etc/profile.d/itil.sh; fi
  [[ ",$WITHOUT," == *,ssh,* ]] || install_ssh
  [[ ",$WITHOUT," == *,boot,* ]] || { install_splash; install_grub; }
  [[ $FAILED == 0 ]] || die "habillage incomplet, voir ci-dessus. Le système reste dans un état sain."
  echo "Terminé. Pour tout rétablir : $HERE/brand.sh uninstall"
}

uninstall_all() {
  echo "Rétablissement du système"
  install -d "$STATE"
  local f mode
  for f in $DIVERTED; do undivert "$f"; done
  if [[ -f "$STATE/motd" ]]; then
    while read -r mode f; do
      dpkg-statoverride --list "$f" > /dev/null && dpkg-statoverride --remove "$f"
      [[ ! -f "$f" ]] || chmod "$mode" "$f"
    done < "$STATE/motd"
  fi
  [[ ! -f "$STATE/motd-fixe" ]] || cp -p "$STATE/motd-fixe" /etc/motd
  systemctl disable --quiet itil-console.service 2> /dev/null || true
  rm -f /etc/systemd/system/itil-console.service /etc/update-motd.d/01-itil /etc/profile.d/itil.sh /usr/local/bin/itil /etc/itil-os.conf /etc/apt/apt.conf.d/90itil-identite
  if [[ -f /etc/ssh/sshd_config.d/60-itil.conf ]]; then
    rm -f /etc/ssh/sshd_config.d/60-itil.conf
    [[ ! -d /run/systemd/system ]] || systemctl try-reload-or-restart ssh.service 2> /dev/null || true
  fi
  if [[ -d "$SPLASH" || -f "$STATE/initramfs-a-refaire" ]]; then
    touch "$STATE/initramfs-a-refaire" # effacé avec le répertoire d'état, donc seulement en cas de succès
    [[ ! -d "$SPLASH" ]] || default_splash off
    rm -rf "$SPLASH" /etc/initramfs-tools/conf.d/itil-splash
    update-initramfs -u > "$STATE/initramfs.log" 2>&1 || die "échec de update-initramfs, voir $STATE/initramfs.log, puis relancer"
  fi
  if [[ -f "$GRUB_CFG" ]]; then
    rm -rf "$GRUB_CFG" "$GRUB_THEME"
    refresh_grub || die "échec de update-grub, voir $STATE/update-grub.log"
  fi
  rm -rf "$LIB" "$STATE"
  echo "Terminé. Plymouth, s'il a été ajouté, reste installé."
}

status() {
  [[ -f /etc/itil-os.conf ]] || { echo "Système non habillé."; return; }
  local ok=0 f
  check() { if eval "$2"; then echo "  ok      $1"; else echo "  absent  $1"; ok=1; fi; }
  for f in $DIVERTED; do [[ ! -e "$f.itil-orig" && ! -L "$f.itil-orig" ]] || check "$f" "[[ -f $f ]]"; done
  check "message d'accueil" "[[ -x /etc/update-motd.d/01-itil ]]"
  # shellcheck disable=SC1091
  . /etc/itil-os.conf
  [[ ",$WITHOUT," == *,shell,* ]] || check "invite de commandes" "[[ -f /etc/profile.d/itil.sh ]]"
  [[ ",$WITHOUT," == *,ssh,* ]] || check "bannière SSH" "[[ -f /etc/ssh/sshd_config.d/60-itil.conf ]]"
  if [[ ",$WITHOUT," != *,boot,* ]]; then
    [[ ! -d /etc/initramfs-tools ]] || check "écran de démarrage" "[[ \$(readlink -f /usr/share/plymouth/themes/default.plymouth) == $SPLASH/itil.plymouth ]] || grep -qs '^Theme=itil' /etc/plymouth/plymouthd.conf"
    [[ ! -f /etc/default/grub ]] || check "menu de démarrage" "[[ -f $GRUB_CFG ]] && grep -qsE 'themes/itil|ITIL-AGENTIC' /boot/grub/grub.cfg"
  fi
  return "$ok"
}

[[ $EUID -eq 0 ]] || die "à lancer avec sudo ou en root"
case "${1:-}" in
  install) shift; install_all "$@" ;;
  uninstall) uninstall_all ;;
  status) status ;;
  *) sed -n '2,5p' "$0" | sed 's/^# \?//'; exit 2 ;;
esac
