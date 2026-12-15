#!/usr/bin/env bash
# Installation en une commande d'ITIL-AGENTIC-MANAGER sur un serveur Linux.
#   curl -fsSL https://raw.githubusercontent.com/optimiumnexusllc/itil-agentic-manager/main/install.sh | sudo bash -s -- --url https://itil.mondomaine.fr
set -euo pipefail

REPO=https://github.com/optimiumnexusllc/itil-agentic-manager
DIR=/opt/itil-agentic-manager
URL="" SAMPLE=0 LANGUAGE="FR FR" HTTP_PORT=80 HTTPS_PORT=443 PROXY=0 INSTALL_DOCKER=0 AI=0 OS=0

usage() {
  cat <<'HELP'
Options :
  --url URL              adresse publique (défaut : https://<nom du serveur>)
  --dir RÉPERTOIRE       emplacement (défaut : /opt/itil-agentic-manager)
  --http-port N          port HTTP publié (défaut : 80)
  --https-port N         port HTTPS publié (défaut : 443)
  --behind-proxy         un proxy inverse termine TLS devant l'application
                         (HTTP publié sur 127.0.0.1 seulement, modifiable dans .env)
  --demo                 charger les données de démonstration
  --ai                   installer aussi l'IA locale (8 Go de mémoire)
  --os                   habiller aussi le serveur : démarrage, console, SSH, shell (Ubuntu, Debian)
  --language CODE        langue par défaut, par exemple "EN US" (défaut : "FR FR")
  --install-docker       installer Docker s'il est absent (script officiel get.docker.com)
  --build                construire l'image localement sans essayer l'image publiée
HELP
}
die() { echo "ERREUR : $*" >&2; exit 1; }
need() { [[ $# -ge 2 && -n "$2" ]] || die "valeur manquante pour $1"; }

while [[ $# -gt 0 ]]; do
  case "$1" in
    --url) need "$@"; URL="${2%/}"; shift ;;
    --dir) need "$@"; DIR="$2"; shift ;;
    --http-port) need "$@"; HTTP_PORT="$2"; shift ;;
    --https-port) need "$@"; HTTPS_PORT="$2"; shift ;;
    --language) need "$@"; LANGUAGE="$2"; shift ;;
    --behind-proxy) PROXY=1 ;;
    --demo) SAMPLE=1 ;;
    --ai) AI=1 ;;
    --os) OS=1 ;;
    --install-docker) INSTALL_DOCKER=1 ;;
    --build) export BUILD=1 ;;
    -h|--help) usage; exit 0 ;;
    *) usage >&2; die "option inconnue : $1" ;;
  esac
  shift
done

[[ "$(uname -s)" == Linux ]] || die "Linux requis"
[[ $EUID -eq 0 ]] || die "à lancer avec sudo ou en root"
[[ "$HTTP_PORT" =~ ^[0-9]+$ && "$HTTPS_PORT" =~ ^[0-9]+$ ]] || die "port invalide"
if [[ -z "$URL" ]]; then
  URL="https://$(hostname -f 2>/dev/null || hostname)"
  [[ "$HTTPS_PORT" == 443 ]] || URL="$URL:$HTTPS_PORT"
fi
[[ "$URL" =~ ^https?://[A-Za-z0-9._-]+(:[0-9]+)?$ ]] || die "URL invalide (attendu https://hote[:port]) : $URL"

# --- Prérequis ---
if ! command -v docker > /dev/null; then
  [[ "$INSTALL_DOCKER" == 1 ]] || die "Docker est absent. Installez-le, ou relancez avec --install-docker"
  echo "Installation de Docker (get.docker.com)…"
  script="$(mktemp)"
  curl -fsSL https://get.docker.com -o "$script"
  sh "$script"; rm -f "$script"
fi
docker info > /dev/null 2>&1 || systemctl enable --now docker > /dev/null 2>&1 || true
docker info > /dev/null 2>&1 || die "Le service Docker ne répond pas"
docker compose version > /dev/null 2>&1 || die "Le module « docker compose » (v2) est absent"
mem_kb="$(awk '/MemTotal/ {print $2}' /proc/meminfo)"
(( mem_kb >= 1900000 )) || echo "ATTENTION : moins de 2 Go de mémoire, l'installation peut échouer." >&2

# --- Sources ---
# shellcheck disable=SC2015
here="$(cd "$(dirname "${BASH_SOURCE[0]:-/}")" 2>/dev/null && pwd || true)"
if [[ -n "$here" && -f "$here/compose.yaml" && -f "$here/itilctl" ]]; then
  DIR="$here" # lancé depuis une copie du dépôt
elif [[ ! -f "$DIR/compose.yaml" ]]; then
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

# --- Configuration : créée une seule fois, jamais écrasée ---
if [[ -f .env ]]; then
  echo "Configuration existante conservée : $DIR/.env (les options de cette commande sont ignorées)"
else
  BIND=""; [[ "$PROXY" == 0 ]] || BIND="127.0.0.1:" # derrière un proxy, pas de HTTP clair sur le réseau
  random() { od -An -N"$1" -tx1 /dev/urandom | tr -d ' \n'; }
  (
    umask 077
    sed -e "s|^PUBLIC_URL=.*|PUBLIC_URL=$URL|" \
        -e "s|^HTTP_PORT=.*|HTTP_PORT=$BIND$HTTP_PORT|" -e "s|^HTTPS_PORT=.*|HTTPS_PORT=$HTTPS_PORT|" \
        -e "s|^BEHIND_PROXY=.*|BEHIND_PROXY=$PROXY|" -e "s|^SAMPLE_DATA=.*|SAMPLE_DATA=$SAMPLE|" \
        -e "s|^APP_LANGUAGE=.*|APP_LANGUAGE=$LANGUAGE|" \
        -e "s|^ADMIN_PASSWORD=.*|ADMIN_PASSWORD=Adm-$(random 10)|" \
        -e "s|^DB_PASSWORD=.*|DB_PASSWORD=$(random 20)|" .env.example > .env.tmp
  )
  mv .env.tmp .env
fi

./itilctl image
./itilctl up
[[ "$AI" == 0 ]] || ./itilctl ai on
if [[ "$OS" == 1 ]]; then
  case "$LANGUAGE" in FR*) ui=fr ;; *) ui=en ;; esac
  ./itilctl os on --lang "$ui" || echo "ATTENTION : habillage du serveur incomplet, l'application n'est pas concernée." >&2
fi

cat <<DONE

ITIL-AGENTIC-MANAGER est en service.
  Adresse       : $(sed -n 's/^PUBLIC_URL=//p' .env)
  Compte        : $(sed -n 's/^ADMIN_USER=//p' .env)
  Mot de passe  : voir ADMIN_PASSWORD dans $DIR/.env (lisible par root), à changer après connexion
  Exploitation  : $DIR/itilctl help
DONE
