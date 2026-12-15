#!/usr/bin/env bash
# Démarrage : prépare la base, installe ou met à niveau l'application, puis lance les services.
set -euo pipefail
source /opt/itil/deploy/lib.sh

install -d -m 1775 -o root -g www-data "$APP"
install -d -m 700 -o root -g root "$STATE"
check_dirs
install -d -m 750 -o www-data -g www-data "$APP"/{conf,data,log}
load_settings
db_client_file
trap 'rm -f "$DB_CNF"' EXIT

# --- Certificat TLS : celui de /certs s'il est fourni, sinon auto-signé (conservé dans le volume) ---
if [[ "$PUBLIC_URL" == https://* && "${BEHIND_PROXY:-0}" != 1 ]]; then
  install -d -m 700 /etc/itil/tls
  if [[ -s /certs/server.crt && -s /certs/server.key ]]; then
    cp /certs/server.crt /certs/server.key /etc/itil/tls/
    log "Certificat TLS fourni par l'administrateur"
  else
    host="${PUBLIC_URL#https://}"; host="${host%%:*}"
    self="$STATE/tls"
    install -d -o root -g root -m 700 "$self"
    [[ "$host" =~ ^[0-9.]+$ ]] && san="IP:$host" || san="DNS:$host"
    if [[ ! -s "$self/server.crt" || "$(cat "$self/host" 2>/dev/null)" != "$host" ]]; then
      openssl req -x509 -newkey rsa:2048 -nodes -days 825 -subj "/CN=$host" -addext "subjectAltName=$san" -addext "basicConstraints=critical,CA:FALSE" \
        -keyout "$self/server.key" -out "$self/server.crt" 2>/dev/null
      echo "$host" > "$self/host"
    fi
    cp "$self"/server.{crt,key} /etc/itil/tls/
    log "Certificat TLS auto-signé pour $host (déposez server.crt et server.key dans certs/ pour le remplacer)"
  fi
  chmod 600 /etc/itil/tls/server.key
fi

# --- Base de données ---
if [[ "$EMBEDDED_DB" == true ]]; then
  chown mysql:mysql /var/lib/mysql
  if [[ ! -d /var/lib/mysql/mysql ]]; then
    log "Initialisation de MariaDB"
    mariadb-install-db --user=mysql --datadir=/var/lib/mysql --skip-test-db --auth-root-authentication-method=socket > /dev/null
  fi
  mariadbd --user=mysql > /tmp/mariadb-start.log 2>&1 &
  db_pid=$!
  for _ in $(seq 60); do mariadb-admin --user=root ping > /dev/null 2>&1 && break; sleep 1; done
  mariadb-admin --user=root ping > /dev/null 2>&1 || { cat /tmp/mariadb-start.log >&2; die "MariaDB ne démarre pas"; }
  mariadb-upgrade --user=root --silent > /dev/null 2>&1 || true
  pwd_sql="${DB_PASSWORD//\\/\\\\}"; pwd_sql="${pwd_sql//\'/\'\'}"
  mariadb --user=root <<SQL
CREATE DATABASE IF NOT EXISTS \`$DB_NAME\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS '$DB_USER'@'localhost';
ALTER USER '$DB_USER'@'localhost' IDENTIFIED BY '$pwd_sql';
GRANT ALL PRIVILEGES ON \`$DB_NAME\`.* TO '$DB_USER'@'localhost';
SQL
else
  log "Attente de la base externe $DB_HOST"
  for _ in $(seq 60); do db -e 'SELECT 1' > /dev/null 2>&1 && break; sleep 2; done
  db -e 'SELECT 1' > /dev/null || die "Base externe injoignable"
fi
tables="$(db_tables)"
db_id="$DB_HOST/$DB_NAME/$DB_PREFIX"

# Lance les services. « rescue » : base seule, pour que « itilctl restore » reste possible après un échec,
# au lieu d'un conteneur qui redémarre en boucle.
start_services() {
  if [[ "$EMBEDDED_DB" == true ]]; then
    mariadb-admin --user=root shutdown
    wait "$db_pid" || true
  fi
  rm -f "$DB_CNF"
  if [[ "${1:-}" == rescue ]]; then START_APP=false; touch "$STATE/rescue"; else START_APP=true; rm -f "$STATE/rescue"; fi
  export START_APP
  unset ADMIN_PASSWORD DB_PASSWORD SMTP_PASSWORD AI_API_KEY
  exec /usr/bin/supervisord -c /etc/supervisor/itil.conf
}
rescue() {
  echo "[itil] ERREUR : $*" >&2
  echo "[itil] Application arrêtée, base seule disponible (mode secours). Journal : $STATE/setup.log" >&2
  start_services rescue
}

# --- Code : recopié à chaque nouvelle version, sans toucher aux données de l'instance ---
release="$(cat /opt/itil/RELEASE)"
installed="$(cat "$STAMP" 2>/dev/null || true)"
if [[ "$installed" != "$release" ]]; then
  if [[ -f "$CONFIG" && ! -f "$PENDING" && ! -f "$RESTORING" ]]; then
    log "Nouvelle version : sauvegarde préalable"
    # Après un échec, le conteneur redémarre : ne pas remplacer la bonne sauvegarde par un état à moitié migré
    if [[ "$(cat "$STATE/upgrade-pending" 2>/dev/null)" != "$release" ]]; then
      auto_backup pre-upgrade || rescue "Sauvegarde préalable impossible, mise à niveau annulée"
      echo "$release" > "$STATE/upgrade-pending"
    fi
  fi
  log "Déploiement du code"
  rm -f "$STAMP" # le code change : la version installée n'est validée qu'à la fin
  rsync -a --delete --chown=root:root --exclude='/conf/*' --exclude='/data/*' --exclude='/log/*' \
    --exclude='/extensions/*' --exclude='/env-*' --exclude='/.itil' "$SRC/" "$APP/"
  chown root:www-data "$APP"; chmod 1775 "$APP"
  for dir in conf data log extensions; do # fichiers de protection (.htaccess, web.config)
    rsync -a --ignore-existing --chown=root:root "$SRC/$dir/" "$APP/$dir/"
    chown www-data:www-data "$APP/$dir"
  done
fi
chown -R www-data:www-data "$APP/extensions"

if [[ -f "$RESTORING" ]]; then
  log "Une restauration a été interrompue : retour à l'état précédent"
  apply_archive "$(cat "$RESTORING")" || rescue "Retour à l'état précédent impossible, archive : $(cat "$RESTORING")"
  rm -f "$RESTORING"
elif [[ ! -f "$CONFIG" || -f "$PENDING" ]]; then
  # Une reprise efface la base : uniquement celle où l'installation interrompue avait commencé, vide au départ
  if [[ "$tables" != 0 && "$(cat "$PENDING" 2>/dev/null)" != "$db_id" ]]; then
    die "La base « $DB_NAME » n'est pas vide et n'a pas été créée par cette installation. Rien n'a été modifié : choisissez une base vide."
  fi
  if [[ "$tables" != 0 ]]; then log "Reprise après une installation interrompue"; 
    db -e "DROP DATABASE \`$DB_NAME\`; CREATE DATABASE \`$DB_NAME\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
  fi
  rm -f "$CONFIG"
  if [[ -z "${ADMIN_PASSWORD:-}" ]]; then
    ADMIN_PASSWORD="$(secret admin-password)"
    log "Mot de passe administrateur généré : docker exec <conteneur> cat $STATE/admin-password"
  fi
  export ADMIN_PASSWORD
  echo "$db_id" > "$PENDING"
  log "Installation de l'application (quelques minutes)"
  run_setup install || rescue "Installation échouée. Corrigez la cause puis : itilctl restart"
  configure
  rm -f "$PENDING"
  log "Installation terminée"
elif [[ "$installed" != "$release" ]]; then
  log "Mise à niveau de l'application"
  as_web php "$PHP_TOOLS/configure.php"
  run_setup upgrade || rescue "Mise à niveau échouée. Retour à la version précédente : itilctl rollback"
  configure
  rm -f "$STATE/upgrade-pending"
  log "Mise à niveau terminée"
else
  configure
fi

log "Service disponible sur $PUBLIC_URL"
start_services
