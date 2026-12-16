#!/usr/bin/env bash
# Fonctions communes à entrypoint.sh et admin.sh
APP=/var/www/itil
SRC=/opt/itil/app
PHP_TOOLS=/opt/itil/deploy/php
CONFIG="$APP/conf/production/config-itop.php"
# État de l'exploitation (secrets, certificat, sauvegardes automatiques) : répertoire de root dans le volume.
# $APP appartient à root avec le « sticky bit » : www-data ne peut ni le lire, ni le renommer, ni le remplacer.
STATE="$APP/.itil"
STAMP="$STATE/release"
PENDING="$STATE/install-pending"
RESTORING="$STATE/restore-pending" # chemin de l'archive à recharger si une restauration est interrompue

log() { echo "[itil] $(date '+%H:%M:%S') $*"; }
die() { echo "[itil] ERREUR : $*" >&2; exit 1; }
as_web() { runuser -u www-data -- "$@"; }

# www-data possède ces répertoires : un lien symbolique à leur place ferait écrire root ailleurs
check_dirs() {
  local dir
  for dir in conf conf/production data log extensions; do
    [[ ! -L "$APP/$dir" ]] || die "$APP/$dir est un lien symbolique : instance altérée, arrêt par sécurité"
  done
}

load_settings() {
  : "${PUBLIC_URL:=https://localhost}" "${APP_LANGUAGE:=FR FR}" "${TZ:=Europe/Paris}" "${ADMIN_USER:=admin}"
  : "${DB_HOST:=}" "${DB_NAME:=itil}" "${DB_USER:=itil}" "${DB_PASSWORD:=}" "${DB_PREFIX:=}" "${SAMPLE_DATA:=0}"
  PUBLIC_URL="${PUBLIC_URL%/}"
  [[ "$PUBLIC_URL" =~ ^https?://[A-Za-z0-9._-]+(:[0-9]+)?$ ]] \
    || die "PUBLIC_URL doit être de la forme https://hote[:port], sans chemin : $PUBLIC_URL"
  [[ "$DB_NAME" =~ ^[A-Za-z0-9_]+$ && "$DB_USER" =~ ^[A-Za-z0-9_.-]+$ && "$DB_PREFIX" =~ ^[A-Za-z0-9_]*$ ]] \
    || die "DB_NAME, DB_USER ou DB_PREFIX contient des caractères non autorisés"
  [[ -f "/usr/share/zoneinfo/$TZ" ]] || die "Fuseau horaire inconnu : $TZ"
  if [[ -z "$DB_HOST" ]]; then
    EMBEDDED_DB=true; DB_HOST=localhost
    # Sans mot de passe fourni, un secret est généré une fois puis conservé dans le volume
    [[ -n "$DB_PASSWORD" ]] || DB_PASSWORD="$(secret db-password)"
  elif [[ -z "${EMBEDDED_DB:-}" ]]; then
    EMBEDDED_DB=false
    [[ -n "$DB_PASSWORD" ]] || die "DB_PASSWORD est obligatoire avec une base externe"
  fi
  export PUBLIC_URL APP_LANGUAGE TZ ADMIN_USER DB_HOST DB_NAME DB_USER DB_PASSWORD DB_PREFIX SAMPLE_DATA EMBEDDED_DB
}

# Secret persistant, lisible par root uniquement
secret() {
  local file="$STATE/$1"
  [[ -s "$file" ]] || (umask 077; printf 'Aa1-%s' "$(openssl rand -hex 16)" > "$file")
  cat "$file"
}

# Options client écrites dans un fichier temporaire : le mot de passe n'apparaît pas dans la liste des processus
db_client_file() {
  DB_CNF="$(mktemp)"; chmod 600 "$DB_CNF"
  local pwd="${DB_PASSWORD//\\/\\\\}"; pwd="${pwd//\"/\\\"}"
  { echo "[client]"; echo "host=${DB_HOST%%:*}"; [[ "$DB_HOST" == *:* ]] && echo "port=${DB_HOST##*:}"
    echo "user=$DB_USER"; echo "password=\"$pwd\""
    if [[ "${DB_TLS:-0}" == 1 ]]; then
      echo "ssl"
      if [[ -n "${DB_TLS_CA:-}" ]]; then echo "ssl-ca=$DB_TLS_CA"; echo "ssl-verify-server-cert"
      else log "ATTENTION : DB_TLS sans DB_TLS_CA, l'identité du serveur de base n'est pas vérifiée" >&2; fi
    fi
  } > "$DB_CNF"
}
db() { mariadb --defaults-extra-file="$DB_CNF" "$@"; }

db_tables() { db -N -B -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$DB_NAME'"; }

run_setup() { # install|upgrade
  local mode="$1" response rc=0 args=()
  response="$(mktemp)" # mode 600
  as_web env SETUP_MODE="$mode" php "$PHP_TOOLS/response.php" > "$response" || { rm -f "$response"; return 1; }
  chown www-data "$response" # après l'écriture : le noyau interdit à root d'écrire dans /tmp sur le fichier d'un autre (fs.protected_regular)
  # Le fichier de réponses contient des mots de passe : supprimé quoi qu'il arrive
  [[ "$mode" == upgrade ]] && args+=(--use_itop_config)
  rm -f "$APP/data/.maintenance" "$APP/data/.readonly"
  (cd "$APP/setup/unattended-install" && as_web php unattended-install.php --param-file="$response" \
     --installation_xml="$APP/datamodels/2.x/installation.xml" "${args[@]}") > "$STATE/setup.log" 2>&1 || rc=$?
  rm -f "$response"
  # Certains arrêts du script amont rendent le code 0 : seule sa ligne finale fait foi
  grep '^installed!' "$STATE/setup.log" > /dev/null || rc=1
  if [[ $rc -ne 0 ]]; then
    tail -n 40 "$STATE/setup.log" >&2
    return 1
  fi
}

configure() {
  as_web php "$PHP_TOOLS/configure.php" && as_web php "$PHP_TOOLS/scheduler-account.php" && cp /opt/itil/RELEASE "$STAMP"
}

# Les fonctions ci-dessous sont appelées dans des conditions, où « set -e » est sans effet :
# chaque étape propage donc explicitement son échec.

make_backup() { # chemin de l'archive .tar.gz (même format que les sauvegardes natives)
  local out="$1" work rc=0
  work="$(mktemp -d)" || return 1
  fill_backup "$work" && pack_backup "$work" "$out" || rc=1
  rm -rf "$work" "$out.part"
  # Repris par la page de conformité ; sans effet sur la sauvegarde elle-même
  # shellcheck disable=SC2016 # développé par le shell lancé
  [[ $rc -ne 0 ]] || as_web sh -c 'mkdir -p "$1" && date "+%Y-%m-%d %H:%M" > "$1/last-backup"' sh "$APP/data/itil-suite" 2> /dev/null || true
  return $rc
}

fill_backup() {
  mariadb-dump --defaults-extra-file="$DB_CNF" --max-allowed-packet=1G --single-transaction --opt --default-character-set=utf8mb4 "$DB_NAME" > "$1/itop-dump.sql" || return 1
  tail -n 3 "$1/itop-dump.sql" | grep 'Dump completed' > /dev/null || { echo "Export de la base incomplet" >&2; return 1; }
  # Lecture avec les droits de www-data : un lien posé par lui ne donne accès à aucun fichier de root
  as_web cat "$CONFIG" > "$1/config-itop.php" || return 1
  if [[ -f "$APP/data/production.delta.xml" ]]; then as_web cat "$APP/data/production.delta.xml" > "$1/delta.xml" || return 1; fi
  if [[ -d "$APP/data/production-modules" ]]; then as_web tar -C "$APP/data" -cf - production-modules | tar -xf - -C "$1" --no-same-owner || return 1; fi
  if [[ -d "$APP/data/itil-suite" ]]; then # marque blanche, images et autorités de certification
    mkdir -p "$1/data" && as_web tar -C "$APP/data" -cf - itil-suite | tar -xf - -C "$1/data" --no-same-owner || return 1
  fi
  as_web tar -C "$APP" -cf - extensions | tar -xf - -C "$1" --no-same-owner
}

pack_backup() {
  # shellcheck disable=SC2174 # un répertoire existant garde ses droits
  mkdir -p -m 750 "$(dirname "$2")" && (umask 077; tar -czf "$2.part" -C "$1" .) && gzip -t "$2.part" && mv "$2.part" "$2"
}

apply_archive() { # remplace les données par celles de l'archive, puis reconstruit l'application ; services arrêtés
  local work rc=0
  work="$(mktemp -d)" || return 1
  tar -xzf "$1" -C "$work" --no-same-owner && load_backup "$work" || rc=1
  rm -rf "$work"
  return $rc
}

load_backup() {
  [[ -z "$(find "$1" -maxdepth 1 -type l)" ]] || { echo "Archive refusée : lien symbolique à la racine" >&2; return 1; }
  db -e "DROP DATABASE IF EXISTS \`$DB_NAME\`; CREATE DATABASE \`$DB_NAME\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;" || return 1
  # --sandbox : interdit les commandes système (\!) que pourrait contenir un export
  db --sandbox --max-allowed-packet=1G "$DB_NAME" < "$1/itop-dump.sql" || return 1
  chown -R www-data:www-data "$1" || return 1
  as_web install -m 640 "$1/config-itop.php" "$CONFIG.new" && as_web mv -f "$CONFIG.new" "$CONFIG" || return 1
  as_web rm -rf "$APP/data/production.delta.xml" "$APP/data/production-modules"
  if [[ -f "$1/delta.xml" ]]; then
    as_web install -m 640 "$1/delta.xml" "$APP/data/production.delta.xml" || return 1
  fi
  if [[ -d "$1/production-modules" ]]; then
    as_web rsync -a "$1/production-modules/" "$APP/data/production-modules/" || return 1
  fi
  as_web rm -rf "$APP/data/itil-suite" || return 1
  if [[ -d "$1/data/itil-suite" ]]; then
    as_web rsync -a "$1/data/itil-suite/" "$APP/data/itil-suite/" || return 1
  fi
  if [[ -d "$1/extensions" ]]; then # absent des sauvegardes natives d'iTop
    as_web rsync -a --delete --omit-dir-times --exclude='/.htaccess' --exclude='/web.config' --exclude='/readme.txt' "$1/extensions/" "$APP/extensions/" || return 1
  fi
  as_web php "$PHP_TOOLS/configure.php" && run_setup upgrade && configure
}

auto_backup() { # type (pre-upgrade, pre-restore, pre-rebuild) : sauvegarde puis garde les cinq dernières ; nom dans AUTO_BACKUP
  local dir="$STATE/backups/$1" old
  AUTO_BACKUP="$dir/$(date +%Y%m%d-%H%M%S).tar.gz"
  make_backup "$AUTO_BACKUP" || return 1
  find "$dir" -maxdepth 1 -name '*.tar.gz' -printf '%f\n' | sort -r | tail -n +6 | while read -r old; do rm -f "$dir/$old"; done
}
