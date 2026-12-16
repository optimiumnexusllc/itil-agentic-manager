#!/usr/bin/env bash
# Opérations d'administration, exécutées dans le conteneur (voir itilctl côté hôte).
set -euo pipefail
source /opt/itil/deploy/lib.sh
[[ $EUID -eq 0 ]] || die "à exécuter en root"
load_settings
db_client_file
trap 'rm -f "$DB_CNF"' EXIT
svc() { supervisorctl -c /etc/supervisor/itil.conf "$@"; }

case "${1:-}" in
  backup)
    [[ -n "${2:-}" ]] || die "Usage : itil-admin backup <archive.tar.gz>"
    make_backup "$2" || die "Sauvegarde échouée"
    ;;
  restore)
    archive="${2:-}"
    [[ -f "$archive" ]] || die "Archive introuvable : $archive"
    entries="$(tar -tzf "$archive")" || die "Archive illisible : $archive"
    for file in itop-dump.sql config-itop.php; do
      grep -qxE "(\./)?$file" <<< "$entries" || die "Archive non reconnue : $file absent"
    done
    log "Sauvegarde de l'état actuel"
    was_running=0; svc status web | grep RUNNING > /dev/null && was_running=1
    svc stop web scheduler > /dev/null
    check_dirs
    if ! auto_backup pre-restore; then
      [[ $was_running -eq 0 ]] || svc start web scheduler > /dev/null
      die "Sauvegarde de sécurité impossible, restauration annulée"
    fi
    echo "$AUTO_BACKUP" > "$RESTORING"
    log "Restauration de la base et reconstruction de l'application"
    if apply_archive "$archive"; then
      rm -f "$RESTORING" "$PENDING" "$STATE/upgrade-pending" "$STATE/rescue"
      svc start web scheduler > /dev/null
      log "Restauration terminée"
    else
      log "Échec : retour à l'état précédent"
      apply_archive "$AUTO_BACKUP" || die "Retour impossible. L'état précédent est dans $AUTO_BACKUP ; ne redémarrez pas le conteneur avant de l'avoir copié."
      rm -f "$RESTORING"
      [[ $was_running -eq 0 ]] || svc start web scheduler > /dev/null
      die "Restauration échouée ; l'état précédent a été rétabli"
    fi
    ;;
  extension) # archive tar lue sur l'entrée standard
    as_web tar -xf - -C "$APP/extensions"
    ;;
  rebuild)
    auto_backup pre-rebuild || die "Sauvegarde impossible, reconstruction annulée"
    svc stop web scheduler > /dev/null
    check_dirs
    chown -R www-data:www-data "$APP/extensions"
    rm -f "$STAMP" # une reconstruction interrompue est reprise au prochain démarrage
    rc=0; run_setup upgrade && configure || rc=1
    svc start web scheduler > /dev/null
    [[ $rc -eq 0 ]] || die "Reconstruction échouée (journal : $STATE/setup.log). Sauvegarde préalable : $AUTO_BACKUP"
    log "Reconstruction terminée"
    ;;
  reset-password)
    [[ -n "${2:-}" ]] || die "Usage : itil-admin reset-password <login> (nouveau mot de passe lu sur l'entrée standard)"
    as_web php "$PHP_TOOLS/reset-password.php" "$2"
    ;;
  collector) # crée un collecteur de découverte, jeton sur la dernière ligne
    as_web php "$PHP_TOOLS/discovery.php" collector "${2:-local}"
    ;;
  discovery)
    as_web php "$PHP_TOOLS/discovery.php" "${2:-}"
    ;;
  check)
    as_web php "$PHP_TOOLS/check.php"
    ;;
  apply) # réglages métier, JSON lu sur l'entrée standard ; les secrets « env:SECRET_… » viennent de l'environnement de la commande
    runuser -u www-data -- php "$PHP_TOOLS/apply.php"
    ;;
  *)
    die "Commandes : backup, restore, extension, rebuild, reset-password, check, apply"
    ;;
esac
