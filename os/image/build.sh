#!/usr/bin/env bash
# Construit une image disque amorçable (BIOS et UEFI) : Ubuntu minimal, Docker, ITIL-AGENTIC-MANAGER et son habillage.
# À lancer en root sur Ubuntu ou Debian. Voir docs/SYSTEME.md.
set -euo pipefail

HERE="$(cd "$(dirname "$(readlink -f "$0")")" && pwd)"; REPO="$(readlink -f "$HERE/../..")"
SUITE=noble MIRROR=http://archive.ubuntu.com/ubuntu OUT=itil-agentic-manager.qcow2 SIZE=12G UI=fr KEYBOARD="" KEY="" HOST=itil APPLICATION=1 KERNEL=(linux-image-virtual)
while [[ $# -gt 0 ]]; do
  case "$1" in
    --out) OUT="${2:?}"; shift ;;
    --size) SIZE="${2:?}"; shift ;;
    --lang) UI="${2:?}"; shift ;;
    --keyboard) KEYBOARD="${2:?}"; shift ;;
    --hostname) HOST="${2:?}"; shift ;;
    --ssh-key) KEY="$(cat "${2:?}")"; shift ;;
    --mirror) MIRROR="${2:?}"; shift ;;
    --system-only) APPLICATION=0 ;;
    --hardware) KERNEL=(linux-image-generic linux-firmware) ;;
    *) cat <<'HELP'
Options :
  --out FICHIER      image produite, .qcow2 (défaut), .vmdk, .vhdx ou .img
  --size TAILLE      taille du disque, agrandie au premier démarrage s'il est plus grand (défaut : 12G)
  --lang fr|en       langue de l'habillage
  --keyboard CODE    disposition du clavier (défaut : fr en français, us en anglais)
  --hostname NOM     nom de la machine (défaut : itil)
  --ssh-key FICHIER  clé publique autorisée pour le compte « itil »
  --mirror URL       miroir Ubuntu
  --hardware         noyau et microcodes pour une machine physique (image plus lourde)
  --system-only      ne pas installer l'application au premier démarrage
HELP
      [[ "$1" == --help || "$1" == -h ]] && exit 0 || exit 2 ;;
  esac
  shift
done
die() { echo "ERREUR : $*" >&2; exit 1; }
[[ $EUID -eq 0 ]] || die "à lancer en root"
[[ -n "$KEYBOARD" ]] || { [[ "$UI" == fr ]] && KEYBOARD=fr || KEYBOARD=us; }
[[ "$KEYBOARD" =~ ^[a-z]{2,6}$ && "$UI" =~ ^(fr|en)$ && "$HOST" =~ ^[a-z0-9][a-z0-9-]{0,62}$ && "$SIZE" =~ ^[0-9]+G$ ]] || die "option invalide"
case "$OUT" in *.qcow2) FORMAT=qcow2 ;; *.vmdk) FORMAT=vmdk ;; *.vhdx) FORMAT=vhdx ;; *.img) FORMAT=raw ;; *) die "extension attendue : .qcow2, .vmdk, .vhdx ou .img" ;; esac
for tool in debootstrap parted mkfs.ext4 mkfs.vfat mcopy losetup rsync qemu-img; do
  command -v "$tool" > /dev/null || die "$tool est absent : apt-get install debootstrap parted e2fsprogs dosfstools mtools rsync qemu-utils"
done

WORK="$(mktemp -d -p "${TMPDIR:-/var/tmp}" itil-image.XXXXXX)"; M="$WORK/racine" RAW="$WORK/disque.img" LOOP="" EFI="" ROOT="" by_uuid=""
mkdir "$M"
cleanup() {
  local rc=$?
  set +e
  [[ $rc -eq 0 ]] || echo "ÉCHEC, code $rc" >&2
  [[ -z "$by_uuid" || ! -L "$by_uuid" ]] || rm -f "$by_uuid" # posé dans le /dev de cette machine
  if mountpoint -q "$M"; then umount -R "$M" || umount -Rl "$M"; fi
  for device in "$EFI" "$ROOT" "$LOOP"; do [[ -z "$device" ]] || losetup -d "$device"; done
  # Rien n'est effacé tant qu'un montage subsiste
  if ! mountpoint -q "$M"; then rm -f "$RAW" "$WORK/debootstrap.log" "$WORK/grub.cfg" "$WORK/grub-probe"; rmdir "$M" "$WORK"; fi
  exit "$rc"
}
trap cleanup EXIT
trap 'echo "Ligne $LINENO : $BASH_COMMAND" >&2' ERR
in_image() { chroot "$M" env -i PATH=/usr/sbin:/usr/bin:/sbin:/bin HOME=/root LC_ALL=C.UTF-8 DEBIAN_FRONTEND=noninteractive ${http_proxy:+http_proxy="$http_proxy"} "$@"; }

echo "1/5 Disque"
truncate -s "$SIZE" "$RAW"
parted -s "$RAW" mklabel gpt mkpart bios 1MiB 2MiB set 1 bios_grub on mkpart efi fat32 2MiB 130MiB set 2 esp on mkpart racine ext4 130MiB 100%
LOOP="$(losetup -f --show "$RAW")"
# Partitions montées par décalage : les nœuds /dev/loopXpY n'existent pas partout
part() { parted -ms "$RAW" unit B print | awk -F: -v n="$1" '$1==n {gsub("B",""); print $2, $4}'; }
read -r efi_at efi_size <<< "$(part 2)"; read -r root_at root_size <<< "$(part 3)"
EFI="$(losetup -f --show -o "$efi_at" --sizelimit "$efi_size" "$RAW")"; ROOT="$(losetup -f --show -o "$root_at" --sizelimit "$root_size" "$RAW")"
mkfs.vfat -F 32 -n ITIL-EFI "$EFI" > /dev/null; mkfs.ext4 -q -L itil-racine "$ROOT"
mount "$ROOT" "$M"

echo "2/5 Système de base ($SUITE)"
debootstrap --variant=minbase --include=ca-certificates,locales "$SUITE" "$M" "$MIRROR" > "$WORK/debootstrap.log" 2>&1 || { tail -5 "$WORK/debootstrap.log"; exit 1; }
mkdir -p "$M/boot/efi"
mount --bind /dev "$M/dev"; mount -t proc proc "$M/proc"; mount -t sysfs sys "$M/sys"; mount -t tmpfs tmpfs "$M/run"
cat > "$M/etc/apt/sources.list" <<APT
deb $MIRROR $SUITE main universe
deb $MIRROR $SUITE-updates main universe
deb $MIRROR $SUITE-security main universe
APT
cat > "$M/etc/fstab" <<FSTAB
UUID=$(blkid -s UUID -o value "$ROOT") / ext4 errors=remount-ro 0 1
UUID=$(blkid -s UUID -o value "$EFI") /boot/efi vfat umask=0077 0 1
FSTAB
echo "$HOST" > "$M/etc/hostname"; printf '127.0.0.1 localhost\n127.0.1.1 %s\n::1 localhost\n' "$HOST" > "$M/etc/hosts"

echo "3/5 Noyau, réseau, Docker"
printf '#!/bin/sh\nexit 101\n' > "$M/usr/sbin/policy-rc.d"; chmod 755 "$M/usr/sbin/policy-rc.d"
cp --remove-destination /etc/resolv.conf "$M/etc/resolv.conf"
# Les dépôts sont parfois incohérents quelques minutes, le temps d'une synchronisation : nouvel essai
packages() { in_image apt-get update -qq && in_image apt-get install -y -qq --no-install-recommends "${KERNEL[@]}" initramfs-tools grub-pc-bin grub-efi-amd64-signed shim-signed grub2-common \
  systemd-sysv systemd-resolved systemd-timesyncd dbus udev kbd console-setup netplan.io iproute2 iputils-ping sudo openssh-server bash-completion less nano curl git \
  cloud-guest-utils unattended-upgrades docker.io docker-compose-v2 plymouth plymouth-label > "$M/var/log/itil-image.log" 2>&1; }
for i in 1 2 3 4 5 6; do
  packages && break
  [[ $i != 6 ]] || { tail -20 "$M/var/log/itil-image.log"; exit 1; }
  rm -rf "$M"/var/lib/apt/lists/*; sleep $((i * 30))
done
case "$UI" in fr) loc=fr_FR.UTF-8 ;; *) loc=en_US.UTF-8 ;; esac
printf 'XKBMODEL="pc105"\nXKBLAYOUT="%s"\nXKBVARIANT=""\nXKBOPTIONS=""\nBACKSPACE="guess"\n' "$KEYBOARD" > "$M/etc/default/keyboard"
in_image locale-gen "$loc" > /dev/null; echo "LANG=$loc" > "$M/etc/default/locale"
printf 'network:\n  version: 2\n  ethernets:\n    toutes:\n      match: { name: "e*" }\n      dhcp4: true\n      dhcp6: true\n      optional: true\n' > "$M/etc/netplan/60-itil.yaml"; chmod 600 "$M/etc/netplan/60-itil.yaml"
in_image useradd -m -s /bin/bash -G sudo,adm -c "Administrateur" itil # sans mot de passe : tiré au sort au premier démarrage
if [[ -n "$KEY" ]]; then
  install -d -m 700 "$M/home/itil/.ssh"; echo "$KEY" > "$M/home/itil/.ssh/authorized_keys"; chmod 600 "$M/home/itil/.ssh/authorized_keys"
  in_image chown -R itil:itil /home/itil/.ssh
fi

echo "4/5 Application et habillage"
if git -C "$REPO" rev-parse --is-inside-work-tree > /dev/null 2>&1; then
  git -c safe.directory="$REPO" clone -q --depth 1 "file://$REPO" "$M/opt/itil-agentic-manager"
  git -C "$M/opt/itil-agentic-manager" remote set-url origin https://github.com/optimiumnexusllc/itil-agentic-manager
else rsync -a --exclude /.env --exclude '/.env.[!e]*' --exclude /backups --exclude '/certs/*' "$REPO/" "$M/opt/itil-agentic-manager/"; fi
mode=""; [[ $APPLICATION == 1 ]] || mode=" --system-only"
install -m 755 "$HERE/firstboot.sh" "$M/usr/local/sbin/itil-firstboot"
cat > "$M/etc/systemd/system/itil-firstboot.service" <<UNIT
[Unit]
Description=Premier démarrage d'ITIL-AGENTIC-MANAGER
After=network-online.target docker.service
Wants=network-online.target
ConditionPathExists=!/var/lib/itil-firstboot/fait

[Service]
# « exec » et non « oneshot » : l'installation dure plusieurs minutes, le démarrage ne l'attend pas
Type=exec
ExecStart=/usr/local/sbin/itil-firstboot$mode

[Install]
WantedBy=multi-user.target
UNIT
in_image systemctl enable --quiet itil-firstboot.service
# Amorçage BIOS et UEFI sur le même disque
in_image grub-install --target=i386-pc --modules="part_gpt ext2" "$LOOP" > "$M/var/log/itil-grub.log" 2>&1 || { cat "$M/var/log/itil-grub.log"; exit 1; }
# Chargeurs signés, pour Secure Boot : chemin qu'ils attendent (EFI/ubuntu) et chemin par défaut des cartes mères (EFI/BOOT)
cp -r "$M/usr/lib/grub/x86_64-efi" "$M/boot/grub/"
printf "search.fs_uuid %s root\nset prefix=(\$root)'/boot/grub'\nconfigfile \$prefix/grub.cfg\n" "$(blkid -s UUID -o value "$ROOT")" > "$WORK/grub.cfg"
shim="$(find "$M/usr/lib/shim" -name 'shimx64.efi.signed.latest' -o -name 'shimx64.efi.signed' | sort | tail -n 1)"; signed="$M/usr/lib/grub/x86_64-efi-signed/grubx64.efi.signed"
sync; ESP="$RAW@@$efi_at" # par le fichier : mtools interroge mal un périphérique
mmd -i "$ESP" ::/EFI ::/EFI/BOOT ::/EFI/ubuntu
mcopy -i "$ESP" "$(readlink -f "$shim")" ::/EFI/BOOT/BOOTX64.EFI; mcopy -i "$ESP" "$(readlink -f "$shim")" ::/EFI/ubuntu/shimx64.efi
for dir in BOOT ubuntu; do
  mcopy -i "$ESP" "$signed" "::/EFI/$dir/grubx64.efi"; mcopy -i "$ESP" "$M/usr/lib/shim/mmx64.efi" "::/EFI/$dir/mmx64.efi"
  mcopy -i "$ESP" "$WORK/grub.cfg" "::/EFI/$dir/grub.cfg"
done
rm -f "$WORK/grub.cfg"
[[ -f "$M/etc/default/grub" ]] || cp "$M/usr/share/grub/default/grub" "$M/etc/default/grub"
# La racine est montée par décalage, ce que grub-probe ne sait pas décrire : ses réponses sont fournies, puis le vrai outil reprend sa place
cat > "$WORK/grub-probe" <<PROBE
#!/bin/sh
for arg; do case "\$arg" in --target=*) target="\${arg#*=}" ;; esac; done
[ "\$1" != -t ] || target="\$2"
case "\$target" in
  device) echo /dev/disk/by-uuid/$(blkid -s UUID -o value "$ROOT") ;;
  fs_uuid) echo $(blkid -s UUID -o value "$ROOT") ;;
  fs) echo ext2 ;;
  partmap) echo gpt ;;
  *) ;;
esac
PROBE
chmod 755 "$WORK/grub-probe"; mount --bind "$WORK/grub-probe" "$M/usr/sbin/grub-probe"
mkdir -p "$M/dev/disk/by-uuid"; by_uuid="$M/dev/disk/by-uuid/$(blkid -s UUID -o value "$ROOT")"
[[ ! -e "$by_uuid" ]] && ln -s "$ROOT" "$by_uuid" || by_uuid=""
in_image update-grub >> "$M/var/log/itil-grub.log" 2>&1 || { tail -5 "$M/var/log/itil-grub.log"; exit 1; }
in_image /opt/itil-agentic-manager/os/brand.sh install --lang "$UI"
[[ -z "$by_uuid" ]] || rm -f "$by_uuid"
by_uuid=""
umount "$M/usr/sbin/grub-probe"; rm -f "$WORK/grub-probe"

echo "5/5 Nettoyage"
# Chaque machine issue de l'image doit tirer ses propres identifiants et clés
rm -f "$M"/etc/ssh/ssh_host_*; : > "$M/etc/machine-id"; rm -f "$M/var/lib/dbus/machine-id"
cat > "$M/etc/systemd/system/itil-cles-ssh.service" <<'UNIT'
[Unit]
Description=Clés SSH propres à cette machine
DefaultDependencies=no
After=sysinit.target
Before=ssh.service ssh.socket
ConditionPathExists=!/etc/ssh/ssh_host_ed25519_key

[Service]
Type=oneshot
ExecStart=/usr/bin/ssh-keygen -A

[Install]
WantedBy=multi-user.target
UNIT
in_image systemctl enable --quiet itil-cles-ssh.service
in_image apt-get clean; rm -rf "$M"/var/lib/apt/lists/*; rm -f "$M/usr/sbin/policy-rc.d"
ln -sf ../run/systemd/resolve/stub-resolv.conf "$M/etc/resolv.conf"
fstrim "$M" 2> /dev/null || true
umount -R "$M"; losetup -d "$EFI" "$ROOT" "$LOOP"; LOOP="" EFI="" ROOT=""
options=(); [[ $FORMAT != qcow2 ]] || options=(-c)
qemu-img convert "${options[@]}" -O "$FORMAT" "$RAW" "$OUT"
echo "Image prête : $OUT ($(du -h "$OUT" | cut -f1))"
