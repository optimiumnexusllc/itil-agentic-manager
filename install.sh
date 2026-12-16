#!/usr/bin/env bash
# Installation en une commande d'ITIL-AGENTIC-MANAGER sur un serveur Linux.
#   curl -fsSL https://raw.githubusercontent.com/optimiumnexusllc/itil-agentic-manager/main/install.sh | sudo bash -s -- --all --url https://itil.mondomaine.fr
# Relancer la commande reprend une installation interrompue et applique les options données.
set -euo pipefail

REPO=https://github.com/optimiumnexusllc/itil-agentic-manager
KEYS="PUBLIC_URL HTTP_PORT HTTPS_PORT BEHIND_PROXY SAMPLE_DATA APP_LANGUAGE" # valeurs qu'une option peut changer dans .env

usage() {
  cat <<'HELP'
Sans option, dans un terminal : quelques questions, puis l'installation.

Essentiel :
  --all                  tout installer : Docker, découverte du réseau, sauvegardes et surveillance
                         planifiées, et l'IA locale si le serveur a 8 Go de mémoire
  --url URL              adresse publique (défaut : https://<nom du serveur>)
  --letsencrypt EMAIL    certificat reconnu, obtenu et renouvelé seul (nom public, ports 80 et 443 ouverts)
  --config FICHIER       réponses dans un fichier, sans question (modèle : deploy/industrialisation/reponses.exemple.conf)
  --settings FICHIER     réglages métier à appliquer (modèle : deploy/industrialisation/reglages.exemple.json)
  --check                contrôler le serveur sans rien installer

Composants :
  --install-docker       installer Docker s'il est absent
  --ai                   IA locale (8 Go de mémoire)
  --discovery            découverte du réseau depuis ce serveur
  --schedule             sauvegarde chaque nuit et surveillance toutes les cinq minutes
  --auto-update          mise à jour chaque dimanche, annulée d'elle-même en cas d'échec
  --backup-copy DEST     copier chaque sauvegarde : répertoire monté, ou hôte:chemin par SSH
  --os                   habiller aussi le serveur : démarrage, console, SSH, shell (Ubuntu, Debian)

Autres :
  --dir RÉPERTOIRE       emplacement (défaut : /opt/itil-agentic-manager)
  --http-port N          port HTTP publié (défaut : 80)
  --https-port N         port HTTPS publié (défaut : 443)
  --behind-proxy         un proxy inverse termine TLS devant l'application
                         (HTTP publié sur 127.0.0.1 seulement, modifiable dans .env)
  --demo                 charger les données de démonstration
  --language CODE        langue par défaut, par exemple "EN US" (défaut : "FR FR")
  --offline              installer depuis un lot hors ligne (« itilctl bundle »), sans Internet
  --build                construire l'image localement sans essayer l'image publiée
HELP
}
die() { echo "ERREUR : $*" >&2; exit 1; }
warn() { echo "ATTENTION : $*" >&2; }
need() { [[ $# -ge 2 && -n "$2" ]] || die "valeur manquante pour $1"; }
random() { od -An -N"$1" -tx1 /dev/urandom | tr -d ' \n'; }
yes() { case "${1,,}" in 1|o|oui|y|yes|true|on) return 0 ;; *) return 1 ;; esac; }

declare -A SET=() # réglages demandés par les options ou le fichier de réponses, destinés à .env

# Lu ligne à ligne, jamais exécuté
read_config() {
  local line key value where
  where="$(dirname "$1")"
  [[ -r "$1" ]] || die "fichier de réponses illisible : $1"
  while IFS= read -r line || [[ -n "$line" ]]; do
    line="${line%$'\r'}"
    [[ "$line" =~ ^[[:space:]]*(#|$) ]] && continue
    [[ "$line" =~ ^([A-Z][A-Z0-9_]*)=(.*)$ ]] || die "ligne incomprise dans $1 : ${line%%=*}"
    key="${BASH_REMATCH[1]}" value="${BASH_REMATCH[2]}"
    case "$key" in
      INSTALL_ALL) yes "$value" && ALL=1 ;;
      INSTALL_DOCKER) yes "$value" && INSTALL_DOCKER=1 ;;
      INSTALL_AI) if yes "$value"; then AI=1; else AI=0; fi ;;
      INSTALL_DISCOVERY) if yes "$value"; then DISCOVERY=1; else DISCOVERY=0; fi ;;
      INSTALL_SCHEDULE) if yes "$value"; then SCHEDULE=1; else SCHEDULE=0; fi ;;
      INSTALL_AUTO_UPDATE) yes "$value" && UPDATES=1 ;;
      INSTALL_OS) yes "$value" && OS=1 ;;
      INSTALL_DIR) [[ -z "$value" ]] || DIR="$value" ;;
      INSTALL_SETTINGS) [[ -z "$value" ]] || SETTINGS="$(cd "$where" && readlink -f "$value")" ;;
      LETSENCRYPT_EMAIL) LETSENCRYPT="$value" ;;
      PUBLIC_URL) SET[PUBLIC_URL]="${value%/}" ;;
      *) SET[$key]="$value"; EXTRA+=("$key") ;;
    esac
  done < "$1"
  return 0 # une dernière ligne « INSTALL_…=non » n'est pas une erreur
}

ask() { # question, défaut -> réponse
  local answer
  read -r -p "$1 [$2] : " answer < /dev/tty
  printf '%s' "${answer:-$2}"
}
wizard() {
  local host mail gb
  host="$(hostname -f 2> /dev/null || hostname)"; gb="$(memory_gb)"
  echo; echo "Installation d'ITIL-AGENTIC-MANAGER. Entrée garde la valeur proposée."; echo
  SET[PUBLIC_URL]="$(ask "Adresse qu'utiliseront les navigateurs" "https://$host")"
  mail="$(ask "Certificat Let's Encrypt : votre e-mail, ou non (certificat auto-signé)" non)"
  [[ "$mail" != *@* ]] || LETSENCRYPT="$mail"
  ALL=1
  if (( gb >= 8 )); then yes "$(ask "IA locale (agents, assistant)" oui)" && AI=1 || AI=0; else AI=0; echo "IA locale écartée : $gb Go de mémoire, il en faut 8. Ajout possible ensuite : itilctl ai on"; fi
  yes "$(ask "Découverte du réseau depuis ce serveur" oui)" && DISCOVERY=1 || DISCOVERY=0
  yes "$(ask "Mises à jour automatiques le dimanche" non)" && UPDATES=1 || UPDATES=0
  SET[BACKUP_COPY]="$(ask "Copie des sauvegardes (répertoire monté, ou hôte:chemin)" "")"; [[ -z "${SET[BACKUP_COPY]}" ]] || EXTRA+=(BACKUP_COPY)
  yes "$(ask "Données de démonstration" non)" && SET[SAMPLE_DATA]=1
  echo
}

memory_gb() { awk '/MemTotal/ {print int($2/1048576 + 0.5)}' /proc/meminfo; }
busy() { # le port est-il pris par autre chose que nous ?
  command -v ss > /dev/null || return 1
  ss -Hltn "sport = :$1" 2> /dev/null | grep -q . || return 1
  ! docker ps --filter "publish=$1" --format '{{.Label "com.docker.compose.project.working_dir"}}' 2> /dev/null | grep -qxF "$DIR"
}
port_of() { local p="${1##*:}"; echo "$p"; }

# Tout est contrôlé avant la première modification, et chaque défaut est dit en une fois
preflight() {
  local bad=0 gb free where host ips here
  fail() { echo "  ✗ $*"; bad=1; }
  good() { echo "  ✓ $*"; }
  echo "Contrôle du serveur"
  case "$(uname -m)" in x86_64|aarch64) good "processeur $(uname -m)" ;; *) fail "processeur $(uname -m) : il faut x86_64 ou aarch64" ;; esac
  gb="$(memory_gb)"
  if (( gb >= 2 )); then good "mémoire : $gb Go"; else fail "mémoire : $gb Go, il en faut 2"; fi
  [[ "$AI" != 1 ]] || (( gb >= 7 )) || echo "  ! l'IA locale demande 8 Go : elle sera lente ou échouera"
  where="$DIR"; while [[ ! -d "$where" ]]; do where="$(dirname "$where")"; done
  free="$(df -P -BG "$where" | awk 'NR==2 {sub("G","",$4); print $4}')"
  local want=8; [[ "$AI" != 1 ]] || want=20
  if [[ -f "$DIR/.env" ]]; then good "disque : $free Go libres, installation existante"; elif (( free >= want )); then good "disque : $free Go libres"; else fail "disque : $free Go libres, il en faut $want"; fi
  local http https; http="$(port_of "${SET[HTTP_PORT]:-80}")" https="$(port_of "${SET[HTTPS_PORT]:-443}")"
  if [[ -n "$LETSENCRYPT" ]]; then http=80 https=443; fi
  for p in "$http" "$https"; do
    [[ "$p" != "$https" || "${SET[BEHIND_PROXY]:-0}" != 1 || -n "$LETSENCRYPT" ]] || continue
    if [[ ! -f "$DIR/.env" ]] && busy "$p"; then fail "port $p déjà utilisé (ss -ltnp) : libérez-le, ou choisissez --http-port et --https-port"; else good "port $p disponible"; fi
  done
  if [[ -n "$LETSENCRYPT" ]]; then
    host="${SET[PUBLIC_URL]#https://}"; host="${host%%:*}"
    ips="$(getent ahosts "$host" | awk '{print $1}' | sort -u | paste -sd' ')"
    if [[ ! "$host" =~ \.[A-Za-z]{2,}$ || "$host" =~ \.(local|lan|internal|home|corp|test)$ ]]; then fail "$host n'est pas un nom public : Let's Encrypt ne peut pas le certifier"
    elif [[ -z "$ips" ]]; then fail "$host n'est pas encore connu du DNS"
    else good "$host -> $ips"; fi
  fi
  if command -v docker > /dev/null; then
    if docker compose version > /dev/null 2>&1; then good "Docker et compose"; else fail "Docker est là sans le module « docker compose » v2 : installez docker-compose-plugin"; fi
  elif [[ "$INSTALL_DOCKER" == 1 && "$OFFLINE" == 0 ]]; then good "Docker sera installé"
  else fail "Docker est absent : relancez avec --install-docker ou --all"; fi
  if [[ "$OFFLINE" == 0 ]]; then
    local sites=(https://github.com)
    # Image construite sur place, ou venue d'un autre registre : ghcr.io n'est pas nécessaire
    [[ "${BUILD:-0}" == 1 || -n "${SET[IMAGE]:-}" ]] || grep -qs '^IMAGE=.' "$DIR/.env" || sites+=(https://ghcr.io)
    for here in "${sites[@]}"; do
      if curl -sS -o /dev/null -m 15 "$here" 2> /dev/null; then good "$here joignable"; else fail "$here injoignable (pare-feu, proxy ?) : voir l'installation hors ligne, itilctl bundle"; fi
    done
  fi
  [[ $bad == 0 ]] || die "corrigez les points marqués ✗, puis relancez la même commande. Rien n'a été modifié."
}

known_keys() {
  local key
  for key in "${EXTRA[@]}"; do
    [[ "$key" == SECRET_* ]] || grep -qE "^#? ?$key=" "$DIR/.env.example" || die "réglage inconnu dans le fichier de réponses : $key (voir .env.example)"
  done
}

install_docker() {
  echo "Installation de Docker…"
  local id="" like="" script codename=""
  # shellcheck disable=SC1091
  id="$(. /etc/os-release; echo "$ID")" like="$(. /etc/os-release; echo "${ID_LIKE:-}")"
  if [[ "$id" =~ ^(rocky|almalinux|ol|centos|rhel)$ || "$like" == *rhel* ]]; then
    # Le script de Docker refuse Rocky, Alma et Oracle Linux, compatibles avec le dépôt CentOS
    dnf -y -q install dnf-plugins-core
    dnf config-manager --add-repo https://download.docker.com/linux/centos/docker-ce.repo > /dev/null
    dnf -y -q install --allowerasing docker-ce docker-ce-cli containerd.io docker-buildx-plugin docker-compose-plugin
  else
    script="$(mktemp)"
    curl -fsSL https://get.docker.com -o "$script"
    sh "$script"; rm -f "$script"
  fi
  systemctl enable --now docker > /dev/null 2>&1 || service docker start > /dev/null 2>&1 || true
}

main() {
  DIR=/opt/itil-agentic-manager ALL=0 INSTALL_DOCKER=0 AI="" DISCOVERY="" SCHEDULE="" UPDATES=0 OS=0 OFFLINE=0 CHECK=0 LETSENCRYPT="" SETTINGS=""
  EXTRA=()
  local given=$# key
  while [[ $# -gt 0 ]]; do
    case "$1" in
      --url) need "$@"; SET[PUBLIC_URL]="${2%/}"; shift ;;
      --dir) need "$@"; DIR="$2"; shift ;;
      --http-port) need "$@"; SET[HTTP_PORT]="$2"; shift ;;
      --https-port) need "$@"; SET[HTTPS_PORT]="$2"; shift ;;
      --language) need "$@"; SET[APP_LANGUAGE]="$2"; shift ;;
      --letsencrypt) need "$@"; LETSENCRYPT="$2"; shift ;;
      --config) need "$@"; read_config "$2"; shift ;;
      --settings) need "$@"; SETTINGS="$(readlink -f "$2")"; shift ;;
      --backup-copy) need "$@"; SET[BACKUP_COPY]="$2"; EXTRA+=(BACKUP_COPY); SCHEDULE=1; shift ;;
      --behind-proxy) SET[BEHIND_PROXY]=1 ;;
      --demo) SET[SAMPLE_DATA]=1 ;;
      --all) ALL=1 ;;
      --ai) AI=1 ;;
      --discovery) DISCOVERY=1 ;;
      --schedule) SCHEDULE=1 ;;
      --auto-update) UPDATES=1; SCHEDULE=1 ;;
      --os) OS=1 ;;
      --install-docker) INSTALL_DOCKER=1 ;;
      --offline) OFFLINE=1 ;;
      --check) CHECK=1 ;;
      --build) export BUILD=1 ;;
      -h|--help) usage; exit 0 ;;
      *) usage >&2; die "option inconnue : $1" ;;
    esac
    shift
  done

  [[ "$(uname -s)" == Linux ]] || die "Linux requis"
  [[ $EUID -eq 0 ]] || die "à lancer avec sudo ou en root"
  # shellcheck disable=SC2015
  local here; here="$(cd "$(dirname "${BASH_SOURCE[0]:-/}")" 2> /dev/null && pwd || true)"
  if [[ -n "$here" && -f "$here/compose.yaml" && -f "$here/itilctl" ]]; then DIR="$here"; fi # lancé depuis une copie du dépôt
  if [[ $given == 0 && ! -f "$DIR/.env" ]] && { : < /dev/tty; } 2> /dev/null; then wizard; fi

  if [[ $ALL == 1 ]]; then
    INSTALL_DOCKER=1; : "${DISCOVERY:=1}" "${SCHEDULE:=1}"
    if [[ -z "$AI" ]]; then if (( $(memory_gb) >= 8 )) && [[ $OFFLINE == 0 ]]; then AI=1; else AI=0; echo "IA locale non installée : il faut 8 Go de mémoire et Internet. Ensuite : itilctl ai on"; fi; fi
  fi
  : "${AI:=0}" "${DISCOVERY:=0}" "${SCHEDULE:=0}"
  [[ "$UPDATES" == 0 ]] || SCHEDULE=1

  local first=1; [[ ! -f "$DIR/.env" ]] || first=0
  if [[ $first == 1 && -z "${SET[PUBLIC_URL]:-}" ]]; then
    SET[PUBLIC_URL]="https://$(hostname -f 2> /dev/null || hostname)"
    [[ -z "${SET[HTTPS_PORT]:-}" || "${SET[HTTPS_PORT]}" == 443 ]] || SET[PUBLIC_URL]+=":${SET[HTTPS_PORT]}"
  fi
  [[ -n "${SET[PUBLIC_URL]:-}" ]] || SET[PUBLIC_URL]="$(sed -n 's/^PUBLIC_URL=//p' "$DIR/.env" 2> /dev/null)"
  [[ "${SET[PUBLIC_URL]}" =~ ^https?://[A-Za-z0-9._-]+(:[0-9]+)?$ ]] || die "URL invalide (attendu https://hote[:port]) : ${SET[PUBLIC_URL]}"
  for p in "${SET[HTTP_PORT]:-80}" "${SET[HTTPS_PORT]:-443}"; do [[ "$p" =~ ^([0-9.]+:)?[0-9]+$ ]] || die "port invalide : $p"; done
  [[ -z "$LETSENCRYPT" || "$LETSENCRYPT" =~ ^[^[:space:]@]+@[^[:space:]@]+\.[A-Za-z]{2,}$ ]] || die "adresse e-mail invalide : $LETSENCRYPT"
  [[ -z "$SETTINGS" || -r "$SETTINGS" ]] || die "fichier de réglages illisible : $SETTINGS"

  [[ ! -f "$DIR/.env.example" ]] || known_keys # sinon, dès le téléchargement
  preflight
  [[ $CHECK == 0 ]] || { echo "Ce serveur convient."; exit 0; }

  command -v docker > /dev/null || install_docker
  docker info > /dev/null 2>&1 || systemctl enable --now docker > /dev/null 2>&1 || true
  docker info > /dev/null 2>&1 || die "Le service Docker ne répond pas"
  docker compose version > /dev/null 2>&1 || die "Le module « docker compose » (v2) est absent"

  if [[ ! -f "$DIR/compose.yaml" ]]; then
    [[ ! -e "$DIR" || -z "$(ls -A "$DIR")" ]] || die "$DIR existe et n'est pas vide"
    echo "Téléchargement dans $DIR…"
    if command -v git > /dev/null; then
      git clone -q --depth 1 "$REPO" "$DIR"
    else
      install -d "$DIR"
      curl -fsSL "$REPO/archive/refs/heads/main.tar.gz" | tar -xz -C "$DIR" --strip-components=1
    fi
  fi
  cd "$DIR"

  known_keys

  # --- Configuration : les secrets sont tirés une fois ; ensuite, seules les options données changent ---
  if [[ $first == 1 ]]; then
    (umask 077; sed -e "s|^ADMIN_PASSWORD=.*|ADMIN_PASSWORD=Adm-$(random 10)|" -e "s|^DB_PASSWORD=.*|DB_PASSWORD=$(random 20)|" .env.example > .env.tmp)
    # Derrière un proxy, pas de HTTP en clair sur le réseau
    if [[ "${SET[BEHIND_PROXY]:-0}" == 1 && "${SET[HTTP_PORT]:-80}" != *:* ]]; then SET[HTTP_PORT]="127.0.0.1:${SET[HTTP_PORT]:-80}"; fi
    mv .env.tmp .env
  else
    echo "Installation existante : secrets et réglages conservés, options appliquées."
  fi
  for key in $KEYS "${EXTRA[@]}"; do
    [[ -v "SET[$key]" ]] || continue
    if [[ $first == 0 && "$key" =~ ^(ADMIN_USER|ADMIN_PASSWORD|DB_PASSWORD|SAMPLE_DATA)$ ]]; then continue; fi # sans effet, ou dangereux, après l'installation
    # Certificat automatique en service : les ports publics sont les siens
    if [[ "$key" =~ ^(HTTP_PORT|HTTPS_PORT|BEHIND_PROXY)$ ]] && grep -q '^TLS_HOST=.' .env; then warn "$key ignoré : certificat automatique en service (itilctl tls off)"; continue; fi
    ./itilctl set "$key" "${SET[$key]}"
    if [[ "$key" == PUBLIC_URL ]] && grep -q '^TLS_HOST=.' .env; then ./itilctl set TLS_HOST "${SET[$key]#*://}"; fi
  done

  if [[ $OFFLINE == 1 ]]; then ./itilctl load ../images.tar
  elif [[ $first == 0 && "${BUILD:-0}" != 1 ]] && docker image inspect "$(docker compose config --images itil | head -n 1)" > /dev/null 2>&1; then
    echo "Version en place conservée. Pour en changer, avec sauvegarde préalable : itilctl update"
  else ./itilctl image; fi
  [[ -z "$LETSENCRYPT" ]] || ./itilctl tls letsencrypt "$LETSENCRYPT" --no-start
  ./itilctl up
  ln -sf "$DIR/itilctl" /usr/local/bin/itilctl

  # Un composant facultatif qui échoue n'arrête pas les autres : il est signalé à la fin
  local problems=()
  optional() { local label="$1"; shift; echo; echo "== $label"; "$@" || problems+=("$label : relancer « $* »"); }
  [[ $DISCOVERY == 0 ]] || optional "Découverte du réseau" ./itilctl discovery on
  [[ -z "$SETTINGS" ]] || optional "Réglages métier" ./itilctl apply "$SETTINGS"
  [[ $AI == 0 ]] || optional "IA locale" ./itilctl ai on
  if [[ $SCHEDULE == 1 ]]; then
    local extra=(); [[ $UPDATES == 0 ]] || extra=(--update)
    optional "Sauvegardes et surveillance planifiées" ./itilctl schedule on "${extra[@]}"
    [[ $first == 0 ]] || optional "Première sauvegarde" ./itilctl backup --daily
  fi
  if [[ $OS == 1 ]]; then
    local ui=fr; [[ "$(sed -n 's/^APP_LANGUAGE=//p' .env)" == FR* ]] || ui=en
    optional "Habillage du serveur" ./itilctl os on --lang "$ui"
  fi

  echo; echo "== Vérification"
  ./itilctl check || problems+=("Un contrôle est en défaut, voir ci-dessus")
  cat <<DONE

ITIL-AGENTIC-MANAGER est en service.
  Adresse       : $(sed -n 's/^PUBLIC_URL=//p' .env)
  Compte        : $(sed -n 's/^ADMIN_USER=//p' .env)
  Mot de passe  : sudo sed -n 's/^ADMIN_PASSWORD=//p' $DIR/.env   (à changer après connexion)
  Exploitation  : sudo itilctl help
DONE
  if [[ ${#problems[@]} -gt 0 ]]; then
    echo; echo "À reprendre :"; printf '  - %s\n' "${problems[@]}"; exit 3
  fi
}

# Tout est dans une fonction : un téléchargement coupé n'exécute rien
main "$@"
