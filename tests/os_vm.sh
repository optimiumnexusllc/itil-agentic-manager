#!/usr/bin/env bash
# Construit l'image système, la démarre en BIOS puis en UEFI avec Secure Boot, contrôle l'habillage, le retire et redémarre.
# En root, avec qemu-system-x86, ovmf et openssh-client. KVM conseillé. Captures d'écran dans $SHOTS.
# shellcheck disable=SC2054,SC2016 # virgules des options de QEMU ; commandes évaluées dans la machine testée
set -euo pipefail
cd "$(dirname "$0")/.."
work="$(mktemp -d)"; SHOTS="${SHOTS:-$work/ecrans}"; mkdir -p "$SHOTS"; pid=""
cleanup() { [[ -z "$pid" ]] || kill "$pid" 2> /dev/null || true; mountpoint -q "$work/racine" && umount "$work/racine"; rm -f "$work"/* 2> /dev/null || true; rmdir "$work"/* "$work" 2> /dev/null || true; }
trap cleanup EXIT
ok() { echo "  ok  $*"; }; ko() { echo "  ÉCHEC  $*" >&2; exit 1; }
ssh-keygen -q -t ed25519 -N '' -f "$work/cle"
os/image/build.sh --ssh-key "$work/cle.pub" --system-only --size 8G --out "$work/os.img"
# Accès root pour les contrôles : la racine est montée par son décalage, avant le premier démarrage
read -r at size <<< "$(parted -ms "$work/os.img" unit B print | awk -F: '$1==3 {gsub("B",""); print $2, $4}')"
mkdir "$work/racine"; mount -o "loop,offset=$at,sizelimit=$size" "$work/os.img" "$work/racine"
echo 'itil ALL=(ALL) NOPASSWD: ALL' > "$work/racine/etc/sudoers.d/essai"; chmod 440 "$work/racine/etc/sudoers.d/essai"
[[ -z "$(ls "$work"/racine/etc/ssh/ssh_host_* 2> /dev/null)" && ! -s "$work/racine/etc/machine-id" ]] && ok "ni clé SSH ni identifiant de machine dans l'image" || ko "identifiants communs à toutes les images"
umount "$work/racine"
[[ -z "$(losetup -a | grep itil-image || true)" ]] && ok "aucune boucle oubliée" || ko "boucle oubliée"

run() { ssh -q -o ConnectTimeout=5 -o BatchMode=yes -o StrictHostKeyChecking=no -o UserKnownHostsFile=/dev/null -i "$work/cle" -p 2299 itil@127.0.0.1 "$@"; }
monitor() { python3 - "$work/qmp" "$@" <<'PY'
import json, socket, sys
s = socket.socket(socket.AF_UNIX); s.connect(sys.argv[1]); f = s.makefile("rw"); f.readline()
def q(c, **a):
    f.write(json.dumps({"execute": c, "arguments": a}) + "\n"); f.flush()
    while "return" not in (r := json.loads(f.readline())) and "error" not in r: pass
q("qmp_capabilities")
q("screendump", filename=sys.argv[3], format="png") if sys.argv[2] == "shot" else q(sys.argv[2])
PY
}
boot() { # bios|uefi
  local args=(-m 2048 -smp 2 -drive "file=$work/os.img,format=raw,if=virtio,cache=unsafe" -device VGA,edid=on,xres=1280,yres=720 -display none -qmp "unix:$work/qmp,server,nowait"
    -nic user,model=virtio-net-pci,hostfwd=tcp:127.0.0.1:2299-:22 -device virtio-rng-pci)
  if [[ -w /dev/kvm ]]; then args+=(-accel kvm -cpu host); else args+=(-accel "tcg,thread=multi" -cpu max); fi
  if [[ "$1" == uefi ]]; then
    cp /usr/share/OVMF/OVMF_VARS_4M.ms.fd "$work/vars.fd"
    args+=(-machine q35,smm=on -global driver=cfi.pflash01,property=secure,value=on -drive if=pflash,format=raw,unit=0,readonly=on,file=/usr/share/OVMF/OVMF_CODE_4M.ms.fd -drive "if=pflash,format=raw,unit=1,file=$work/vars.fd")
  fi
  qemu-system-x86_64 "${args[@]}" & pid=$!
  for i in $(seq 1 200); do
    sleep 1; (( i > 40 )) || monitor shot "$SHOTS/$2-$(printf %02d "$i").png" 2> /dev/null || true
    (( i < 15 )) || { run true 2> /dev/null && break; } # le menu GRUB ne dure que cinq secondes
  done
  run true || ko "la machine ne démarre pas en $1"
  for _ in $(seq 60); do [[ "$(run systemctl is-system-running || true)" =~ ^(running|degraded)$ ]] && break; sleep 2; done
  [[ "$(run systemctl is-system-running || true)" == running ]] || { run systemctl --failed; ko "services en échec"; }
  ok "démarrage $1, aucun service en échec"
}
stop() { monitor system_powerdown; wait "$pid" || true; pid=""; }

boot bios bios
[[ "$(run 'stat -c %a /etc/issue; sudo grep -c "Première connexion" /etc/issue' | tr '\n' ' ')" == "600 1 " ]] && ok "mot de passe propre à la machine, lisible par root seul" || ko "mot de passe de première connexion"
run 'echo "itil:$(head -c 9 /dev/urandom | base64)" | sudo chpasswd; sudo itil --motd > /dev/null; ! sudo grep -q "Première connexion" /etc/issue' && ok "mot de passe retiré de l'écran une fois changé" || ko "mot de passe encore affiché"
run 'sudo journalctl -b | grep -i "ordering cycle"' && ko "cycle entre services" || ok "aucun cycle entre services"
run '(. /etc/default/grub; for x in /etc/default/grub.d/*.cfg; do . "$x"; done; echo "$GRUB_DISTRIBUTOR") | grep -qx Ubuntu' && ok "répertoire EFI d'origine conservé pour les mises à jour de GRUB" || ko "GRUB_DISTRIBUTOR"
run 'sudo grep -q "theme=.*themes/itil" /boot/grub/grub.cfg && sudo grep -q "menuentry .ITIL-AGENTIC-MANAGER" /boot/grub/grub.cfg' && ok "menu GRUB" || ko "menu GRUB"
run 'sudo lsinitramfs /boot/initrd.img' | grep -q themes/itil/itil.script && ok "écran de démarrage dans l'initramfs" || ko "splash absent de l'initramfs"
run 'findmnt -no SOURCE /; cat /proc/cmdline' | grep -q 'root=UUID=' && ok "disque désigné par son identifiant" || ko "racine mal désignée"
run 'grep -q Mémoire /run/motd.dynamic' && ok "tableau de bord à la connexion" || ko "tableau de bord"
stop
boot uefi uefi
run 'od -An -tu1 /sys/firmware/efi/efivars/SecureBoot-* | grep -q "1$"' && ok "Secure Boot actif" || ko "Secure Boot inactif"
monitor shot "$SHOTS/console.png"
stop

boot bios avant-retrait
run 'sudo /opt/itil-agentic-manager/os/brand.sh uninstall'
run '! sudo grep -q themes/itil /boot/grub/grub.cfg && grep -q ^NAME=.Ubuntu /etc/os-release && ! sudo lsinitramfs /boot/initrd.img | grep -q themes/itil' && ok "habillage retiré, menu et initramfs compris" || ko "restes après le retrait"
stop
boot bios retrait
run 'sudo grep -q "Première connexion" /etc/issue' && ko "le premier démarrage a été rejoué" || ok "premier démarrage non rejoué"
echo "Système validé."
