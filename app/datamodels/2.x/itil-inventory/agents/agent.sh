#!/bin/sh
# Agent d'inventaire d'ITIL-AGENTIC-MANAGER pour Linux et macOS.
# Relève le matériel, le système et les logiciels installés ; n'exécute rien à distance et n'ouvre aucun port.
#
#   sh agent.sh install <adresse> <clé d'installation> [certificat d'autorité]
#   sh agent.sh run | print | remove

# shellcheck disable=SC1090,SC1091,SC2031,SC2016
set -u
VERSION=1.0
DIR=/usr/local/lib/itil-agent
CONF=/etc/itil-agent.conf
PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
LC_ALL=C
export PATH LC_ALL

die() { echo "itil-agent : $1" >&2; exit 1; }
has() { command -v "$1" > /dev/null 2>&1; }
js() { printf '"%s"' "$(printf '%s' "$1" | tr '\n\r\t' '   ' | tr -d '\000-\037' | sed 's/\\/\\\\/g; s/"/\\"/g')"; }
num() { n=$(printf '%s' "$1" | tr -cd '0-9' | cut -c1-12); n=$(printf '%s' "$n" | sed 's/^0*//'); printf '%s' "${n:-0}"; }
# Lignes « nom <tab> version <tab> éditeur » vers un tableau JSON
rows() { awk -F '\t' 'function q(s) { gsub(/[\001-\037]/, " ", s); gsub(/\\/, "\\\\", s); gsub(/"/, "\\\"", s); return "\"" s "\"" } $1 != "" { printf "%s[%s,%s,%s]", (n++ ? "," : ""), q($1), q($2), q($3) }'; }

collect_linux() {
  # Lu à part : ce fichier définit aussi NAME, VERSION… qui écraseraient les nôtres
  osr() { (. /etc/os-release 2> /dev/null; eval "printf '%s' \"\${$1:-}\""); }
  d=/sys/class/dmi/id
  r() { cat "$d/$1" 2> /dev/null; }
  machine=$(cat /etc/machine-id 2> /dev/null || cat /var/lib/dbus/machine-id 2> /dev/null)
  virt=$(systemd-detect-virt 2> /dev/null) || virt=none
  cpu=$(sed -n 's/^model name[^:]*: *//p' /proc/cpuinfo | head -n 1)
  count=$(grep -c '^processor' /proc/cpuinfo)
  ram=$(awk '/^MemTotal/ { print int($2 / 1024) }' /proc/meminfo)
  ip=$(ip -4 route get 192.0.2.1 2> /dev/null | sed -n 's/.* src \([0-9.]*\).*/\1/p' | head -n 1)
  nics=$(for p in /sys/class/net/*; do
    i=${p##*/}
    case "$i" in (lo|ifb*|veth*|docker*|br-*|virbr*|tap*|fwbr*|fwpr*|fwln*|cali*|flannel*) continue ;; esac
    a=$(cat "$p/address" 2> /dev/null)
    [ ${#a} -eq 17 ] || continue
    printf '{"name":%s,"mac":"%s","ips":[%s]}\n' "$(js "$i")" "$a" "$(ip -4 -o addr show dev "$i" 2> /dev/null | awk '{ printf "%s\"%s\"", (n++ ? "," : ""), $4 }')"
  done | paste -sd, -)
  user=$(who 2> /dev/null | awk 'NR == 1 { print $1 }')
  name=$(hostname -f 2> /dev/null || hostname)
  os_name=$(osr NAME); os_name=${os_name:-Linux}; os_version=$(osr VERSION_ID); os_id=$(osr ID)
  serial=$(r product_serial); vendor=$(r sys_vendor); model=$(r product_name); chassis=$(r chassis_type)
  # Nom et version du paquet source : c'est sous ce nom que les correctifs de sécurité sont publiés
  if has dpkg-query; then
    # shellcheck disable=SC2016
    soft=$(dpkg-query -W -f '${db:Status-Abbrev}\t${source:Package}\t${source:Version}\n' 2> /dev/null | awk -F '\t' '$1 ~ /^.i/ { print $2 "\t" $3 "\t" }' | sort -u | rows)
  elif has rpm; then
    soft=$(rpm -qa --qf '%{SOURCERPM}\t%{EPOCHNUM}:%{VERSION}-%{RELEASE}\t%{VENDOR}\n' 2> /dev/null | awk -F '\t' '$1 ~ /\.src\.rpm$/ { n = $1; sub(/-[^-]*-[^-]*\.src\.rpm$/, "", n); print n "\t" $2 "\t" $3 }' | sort -u | rows)
  elif has apk; then
    soft=$(apk info -v 2> /dev/null | sed -n 's/^\(.*\)-\([0-9][^-]*-r[0-9]*\)$/\1\t\2\t/p' | sort -u | rows)
  else
    soft=
  fi
  platform=linux
}

collect_macos() {
  hw=$(system_profiler SPHardwareDataType 2> /dev/null)
  h() { printf '%s\n' "$hw" | sed -n "s/^ *$1: *//p" | head -n 1; }
  machine=$(ioreg -rd1 -c IOPlatformExpertDevice | sed -n 's/.*"IOPlatformUUID" = "\(.*\)"/\1/p')
  virt=none; [ "$(sysctl -n kern.hv_vmm_present 2> /dev/null)" = 1 ] && virt=vm
  cpu=$(sysctl -n machdep.cpu.brand_string 2> /dev/null); count=$(sysctl -n hw.ncpu); ram=$(($(sysctl -n hw.memsize) / 1048576))
  i=$(route -n get default 2> /dev/null | sed -n 's/.*interface: //p'); ip=$(ipconfig getifaddr "${i:-en0}" 2> /dev/null)
  nics=$(for i in $(ifconfig -l); do
    case "$i" in (en*) ;; (*) continue ;; esac
    a=$(ifconfig "$i" | sed -n 's/.*ether \([0-9a-f:]*\).*/\1/p')
    [ -n "$a" ] && printf '{"name":"%s","mac":"%s","ips":[%s]}\n' "$i" "$a" "$(ifconfig "$i" | awk '/inet / { printf "%s\"%s\"", (n++ ? "," : ""), $2 }')"
  done | paste -sd, -)
  user=$(stat -f %Su /dev/console 2> /dev/null); name=$(scutil --get LocalHostName 2> /dev/null || hostname)
  os_name=macOS; os_version=$(sw_vers -productVersion); os_id=macos
  serial=$(h 'Serial Number (system)'); vendor=Apple; model=$(h 'Model Name')
  case "$model" in (*Book*) chassis=9 ;; (*) chassis=3 ;; esac
  soft=$(for a in /Applications/*.app /Applications/*/*.app; do
    [ -f "$a/Contents/Info.plist" ] || continue
    v=$(defaults read "$a/Contents/Info" CFBundleShortVersionString 2> /dev/null) || v=
    b=${a##*/}; printf '%s\t%s\t%s\n' "${b%.app}" "$v" "$(defaults read "$a/Contents/Info" CFBundleIdentifier 2> /dev/null | cut -d. -f2)"
  done | sort -u | rows)
  platform=macos
}

report() {
  case "$(uname -s)" in (Linux) collect_linux ;; (Darwin) collect_macos ;; (*) die "système non pris en charge : $(uname -s)" ;; esac
  printf '{"action":"report","agent":"%s","platform":"%s","machine_id":%s,"ip":%s,"user":%s,"os":{"id":%s,"name":%s,"version":%s},' "$VERSION" "$platform" "$(js "${machine:-}")" "$(js "${ip:-}")" "$(js "${user:-}")" "$(js "$os_id")" "$(js "$os_name")" "$(js "$os_version")"
  printf '"hardware":{"name":%s,"serial":%s,"vendor":%s,"model":%s,"chassis":%s,"virt":%s,"cpu":%s,"cpu_count":%s,"ram_mb":%s,"interfaces":[%s]},' "$(js "$name")" "$(js "${serial:-}")" "$(js "${vendor:-}")" "$(js "${model:-}")" "$(num "${chassis:-0}")" "$(js "$virt")" "$(js "${cpu:-}")" "$(num "$count")" "$(num "$ram")" "$nics"
  printf '"software":[%s]}\n' "$soft"
}

# post <fichier> : le jeton passe par un fichier privé, jamais par la ligne de commande
post() {
  h=$(mktemp) && chmod 600 "$h"
  if has curl; then
    { printf 'header = "X-Token: %s"\n' "$TOKEN"; printf 'header = "Content-Type: application/json"\n'; [ -z "$CA" ] || printf 'cacert = "%s"\n' "$CA"; } > "$h"
    curl -sS --fail-with-body -m 300 --retry 3 -K "$h" --data-binary "@$1" "$URL" 2>&1 || curl -sS -m 300 -K "$h" --data-binary "@$1" "$URL" 2>&1; rc=$?
  elif has wget; then
    { printf 'header = X-Token: %s\n' "$TOKEN"; printf 'header = Content-Type: application/json\n'; [ -z "$CA" ] || printf 'ca_certificate = %s\n' "$CA"; } > "$h"
    wget --config="$h" -q -T 300 -O - --post-file="$1" "$URL"; rc=$?
  else
    rm -f "$h"; die "curl ou wget est nécessaire"
  fi
  rm -f "$h"; return $rc
}

load() { [ -r "$CONF" ] || die "configuration absente, lancez « install »"; . "$CONF"; CA=${CA:-}; }

run() {
  load; f=$(mktemp) && chmod 600 "$f"; report > "$f"
  out=$(post "$f"); rm -f "$f"
  case "$out" in (*'"ok":true'* | *'"ok": true'*) echo "itil-agent : relevé envoyé" ;; (*) die "envoi refusé : $(printf '%s' "$out" | cut -c1-300)" ;; esac
}

install_agent() {
  [ "$(id -u)" = 0 ] || die "à lancer en root"
  URL=${1:-}; TOKEN=${2:-}; CA=${3:-}
  case "$URL" in (https://*|http://127.*|http://localhost*) ;; (http://*) echo "itil-agent : attention, adresse sans chiffrement" >&2 ;; (*) die "adresse attendue : https://…" ;; esac
  printf '%s' "$TOKEN" | grep -Eq '^[0-9a-f]{48}$' || die "clé d'installation invalide"
  case "$URL$CA" in (*\'*) die "apostrophe interdite" ;; esac
  case "$(uname -s)" in (Linux) collect_linux ;; (Darwin) collect_macos ;; (*) die "système non pris en charge" ;; esac
  f=$(mktemp); printf '{"action":"enroll","machine_id":%s,"name":%s,"platform":"%s"}' "$(js "$machine")" "$(js "$name")" "$platform" > "$f"
  out=$(post "$f"); rm -f "$f"
  key=$(printf '%s' "$out" | sed -n 's/.*"token" *: *"\([0-9a-f]\{48\}\)".*/\1/p')
  [ -n "$key" ] || die "inscription refusée : $(printf '%s' "$out" | cut -c1-300)"
  mkdir -p "$DIR"; [ "$0" = "$DIR/agent.sh" ] || cp "$0" "$DIR/agent.sh"; chmod 755 "$DIR/agent.sh"
  (umask 077; printf "URL='%s'\nTOKEN='%s'\nCA='%s'\n" "$URL" "$key" "$CA" > "$CONF")
  if [ "$platform" = macos ]; then
    cat > /Library/LaunchDaemons/itil-agent.plist << PLIST
<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
<plist version="1.0"><dict><key>Label</key><string>itil-agent</string><key>ProgramArguments</key><array><string>/bin/sh</string><string>$DIR/agent.sh</string><string>run</string></array><key>StartInterval</key><integer>86400</integer></dict></plist>
PLIST
    launchctl unload /Library/LaunchDaemons/itil-agent.plist 2> /dev/null; launchctl load /Library/LaunchDaemons/itil-agent.plist
  elif [ -d /run/systemd/system ]; then
    printf '[Unit]\nDescription=Inventaire ITIL-AGENTIC-MANAGER\nWants=network-online.target\nAfter=network-online.target\n[Service]\nType=oneshot\nExecStart=/bin/sh %s/agent.sh run\nNice=15\nIOSchedulingClass=idle\n' "$DIR" > /etc/systemd/system/itil-agent.service
    printf '[Unit]\nDescription=Inventaire quotidien\n[Timer]\nOnCalendar=daily\nRandomizedDelaySec=6h\nPersistent=true\n[Install]\nWantedBy=timers.target\n' > /etc/systemd/system/itil-agent.timer
    systemctl daemon-reload && systemctl enable -q --now itil-agent.timer
  elif [ -d /etc/cron.daily ]; then
    # shellcheck disable=SC2016
    printf '#!/bin/sh\nsleep $(($(od -An -N2 -tu2 /dev/urandom) %% 7200))\nexec /bin/sh %s/agent.sh run\n' "$DIR" > /etc/cron.daily/itil-agent; chmod 755 /etc/cron.daily/itil-agent
  else
    echo "itil-agent : aucun planificateur trouvé, lancez « $DIR/agent.sh run » chaque jour" >&2
  fi
  run
}

remove() {
  [ "$(id -u)" = 0 ] || die "à lancer en root"
  systemctl disable -q --now itil-agent.timer 2> /dev/null; launchctl unload /Library/LaunchDaemons/itil-agent.plist 2> /dev/null
  rm -f /etc/systemd/system/itil-agent.service /etc/systemd/system/itil-agent.timer /etc/cron.daily/itil-agent /Library/LaunchDaemons/itil-agent.plist "$CONF" "$DIR/agent.sh"; rmdir "$DIR" 2> /dev/null
  echo "itil-agent : retiré"
}

case "${1:-}" in
  install) shift; install_agent "$@" ;;
  run) run ;;
  print) report ;;
  remove) remove ;;
  *) sed -n '2,7p' "$0" | sed 's/^# \{0,1\}//'; exit 2 ;;
esac
