#!/usr/bin/env bash
# Test de bout en bout : installation, connexion, tâches planifiées, sauvegarde, restauration, mise à niveau.
# À lancer depuis une copie jetable du dépôt (crée .env et des volumes, supprimés à la fin sauf KEEP=1).
set -euo pipefail
cd "$(dirname "$0")/.."
[[ ! -f .env ]] || { echo "Un .env existe déjà : lancer ce test depuis une copie jetable du dépôt." >&2; exit 2; }
export COMPOSE_PROJECT_NAME=itil-e2e
URL=https://localhost:18443
work="$(mktemp -d)"
cleanup() {
  rc=$?
  [[ $rc -eq 0 ]] || docker compose logs --tail 80 itil || true
  [[ "${KEEP:-0}" == 1 ]] || { docker compose down -v > /dev/null 2>&1 || true; rm -f .env; }
  rm -rf "$work"
}
trap cleanup EXIT

ok() { echo "  ok  $*"; }
ko() { echo "  ÉCHEC  $*" >&2; exit 1; }
in_app() { docker compose exec -T itil "$@"; }
fixture() { in_app runuser -u www-data -- php /tmp/fixture.php "$@"; }
load_fixture() { docker compose cp -q tests/fixture.php itil:/tmp/fixture.php 2>/dev/null || docker compose cp tests/fixture.php itil:/tmp/fixture.php > /dev/null 2>&1; in_app chmod 644 /tmp/fixture.php; }
code() { curl -sk -o /dev/null -w '%{http_code}' "$1"; }
login() { # mot de passe -> vrai si la console s'affiche
  rm -f "$work/jar"
  curl -skL -c "$work/jar" -b "$work/jar" --data-urlencode auth_user=admin --data-urlencode "auth_pwd=$1" \
    --data-urlencode login_mode=form --data-urlencode loginop=login "$URL/pages/UI.php" > "$work/page.html"
  grep -q 'ibo-navigation-menu' "$work/page.html"
}

echo "Installation"
# shellcheck disable=SC2086
./install.sh --url "$URL" --http-port 18080 --https-port 18443 --demo ${E2E_INSTALL_ARGS:-} > "$work/install.log" 2>&1 || { tail -40 "$work/install.log"; exit 1; }
[[ "$(stat -c %a .env)" == 600 ]] && ok ".env protégé" || ko "droits de .env"
password="$(sed -n 's/^ADMIN_PASSWORD=//p' .env)"
load_fixture

echo "Accès"
curl -fsk "$URL/webservices/status.php" | grep -q RUNNING && ok "API d'état" || ko "API d'état"
[[ "$(curl -s -o /dev/null -w '%{redirect_url}' http://localhost:18080/pages/UI.php)" == "$URL/pages/UI.php" ]] && ok "HTTP redirigé vers HTTPS" || ko "redirection HTTPS"
login "$password" && ok "connexion administrateur" || ko "connexion administrateur"
grep -q 'ITIL-AGENTIC-MANAGER' "$work/page.html" && ok "marque affichée" || ko "marque absente"
login mauvais-mot-de-passe && ko "un mauvais mot de passe est accepté"
grep 'name="auth_pwd"' "$work/page.html" > /dev/null && ok "mauvais mot de passe refusé" || ko "formulaire de connexion absent"
for path in conf/production/config-itop.php .itil/ data/ log/setup.log setup/wizard.php extensions/ datamodels/2.x/version.xml; do
  [[ "$(code "$URL/$path")" == 403 ]] || ko "$path devrait être interdit"
done
ok "chemins sensibles fermés"

curl -sk -D - -o /dev/null "$URL/pages/UI.php" | grep -i '^set-cookie:.*secure' > /dev/null && ok "cookie de session réservé à HTTPS" || ko "cookie sans attribut Secure"

echo "Tâches planifiées"
for _ in $(seq 40); do
  runs="$(in_app mariadb -N -B itil -e 'SELECT COALESCE(SUM(total_exec_count),0) FROM priv_backgroundtask' 2>/dev/null || echo 0)"
  [[ "${runs%%.*}" -gt 0 ]] && break; sleep 5
done
[[ "${runs%%.*}" -gt 0 ]] && ok "ordonnanceur actif" || ko "aucune tâche exécutée"

echo "Suite : marque blanche, échéances, annuaire, agents IA, demandes, notifications, découverte"
printf '%s\n' SMTP_HOST=host.docker.internal SMTP_PORT=2525 MAIL_FROM=itil@suite.test > "$work/smtp"
sed -i '/^SMTP_HOST=/d; /^SMTP_PORT=/d; /^MAIL_FROM=/d' .env && cat "$work/smtp" >> .env
./itilctl restart > "$work/smtp.log" 2>&1 || { tail -40 "$work/smtp.log"; exit 1; }
python3 -B tests/suite_test.py "$URL" "$(docker compose ps -q itil)" "$password"
load_fixture

echo "Collecteur de découverte"
./itilctl discovery on > "$work/discovery.log" 2>&1 || { cat "$work/discovery.log"; exit 1; }
for _ in $(seq 20); do docker compose logs decouverte 2>&1 | grep -q 'exploration :' && break; sleep 3; done
docker compose logs decouverte 2>&1 | grep 'exploration :' > /dev/null && ok "collecteur relié à l'application" || { docker compose logs --tail 20 decouverte; ko "collecteur muet"; }
./itilctl discovery off > "$work/discovery.log" 2>&1
grep -qE '^COMPOSE_PROFILES=$' .env && [[ -z "$(docker compose ps -q decouverte)" ]] && ok "collecteur arrêté" || { cat "$work/discovery.log"; grep PROFILES .env; docker compose ps -a; ko "collecteur toujours actif"; }
./itilctl restart > /dev/null 2>&1; load_fixture
in_app grep -q "'email_transport_smtp.port' => 2527" /var/www/itil/conf/production/config-itop.php && ok "messagerie réglée dans l'interface conservée au redémarrage" || ko "messagerie écrasée par .env"

echo "Suite : messagerie entrante, supervision, connexion unique, parc, matériel, automatisation, parcours, services, rapports, conformité"
IMAGE="$(docker compose config --images | head -1)" python3 -B tests/plus_test.py "$URL" "$(docker compose ps -q itil)" "$password"
load_fixture

echo "Sauvegarde et restauration"
fixture create E2E-Temoin
in_app sh -c 'mkdir /var/www/itil/extensions/temoin && echo ok > /var/www/itil/extensions/temoin/fichier.txt'
./itilctl backup "$work/backup.tar.gz" > /dev/null
fixture delete E2E-Temoin
in_app rm -rf /var/www/itil/extensions/temoin /var/www/itil/data/itil-suite/brand.json
[[ "$(fixture check E2E-Temoin)" == absent ]] || ko "suppression du témoin"
./itilctl restore "$work/backup.tar.gz" --yes > "$work/restore.log" 2>&1 || { tail -40 "$work/restore.log"; exit 1; }
[[ "$(fixture check E2E-Temoin)" == present ]] && ok "données et pièce jointe de 20 Mo restaurées" || ko "données non restaurées"
in_app test -s /var/www/itil/extensions/temoin/fichier.txt && ok "extensions restaurées" || ko "extensions non restaurées"
curl -sk "$URL/pages/UI.php" | grep 'Hélios Desk' > /dev/null && ok "marque blanche restaurée" || ko "marque blanche perdue"
login "$password" && ok "connexion après restauration" || ko "connexion après restauration"

echo "Restauration d'une archive défectueuse"
mkdir "$work/bad" && tar -xzf "$work/backup.tar.gz" -C "$work/bad"
echo 'CECI N EST PAS DU SQL;' > "$work/bad/itop-dump.sql"
tar -czf "$work/bad.tar.gz" -C "$work/bad" .
./itilctl restore "$work/bad.tar.gz" --yes > "$work/bad.log" 2>&1 && ko "une archive défectueuse est acceptée" || ok "archive refusée"
grep 'état précédent a été rétabli' "$work/bad.log" > /dev/null && ok "retour arrière automatique" || { cat "$work/bad.log"; ko "pas de retour arrière"; }
[[ "$(fixture check E2E-Temoin)" == present ]] && login "$password" && ok "service et données intacts" || ko "service ou données altérés"

echo "Archives piégées"
tar -xzf "$work/backup.tar.gz" -C "$work/bad"
{ printf '%s\n' '\! touch /var/www/itil/.itil/PIEGE'; tar -xzOf "$work/backup.tar.gz" ./itop-dump.sql; } > "$work/bad/itop-dump.sql"
head -1 "$work/bad/itop-dump.sql" | in_app mariadb && in_app rm /var/www/itil/.itil/PIEGE || ko "le piège devrait fonctionner sans protection"
tar -czf "$work/bad.tar.gz" -C "$work/bad" .
./itilctl restore "$work/bad.tar.gz" --yes > "$work/bad.log" 2>&1 || true
in_app test ! -e /var/www/itil/.itil/PIEGE && ok "commande système dans un export neutralisée" || ko "commande exécutée"
rm "$work/bad/config-itop.php"; ln -s /etc/shadow "$work/bad/config-itop.php"
tar -czf "$work/bad.tar.gz" -C "$work/bad" .
./itilctl restore "$work/bad.tar.gz" --yes > "$work/bad.log" 2>&1 && ko "lien symbolique accepté" || ok "lien symbolique refusé"

echo "Restauration interrompue"
last="$(in_app sh -c 'ls /var/www/itil/.itil/backups/pre-restore/*.tar.gz | tail -1' | tr -d '\r')"
in_app sh -c "echo '$last' > /var/www/itil/.itil/restore-pending; mariadb -e 'DROP DATABASE itil'"
./itilctl restart > "$work/interrupted.log" 2>&1 || { tail -40 "$work/interrupted.log"; exit 1; }
load_fixture
[[ "$(fixture check E2E-Temoin)" == present ]] && ok "état précédent rétabli au démarrage" || ko "données perdues"

echo "Mode secours"
in_app sh -c 'echo x > /var/www/itil/.itil/release; mariadb itil -e "RENAME TABLE priv_extension_install TO cassee"'
./itilctl restart > "$work/rescue.log" 2>&1 && ko "un échec de mise à niveau passe inaperçu" || ok "échec signalé"
good="$(in_app sh -c 'ls /var/www/itil/.itil/backups/pre-restore/*.tar.gz | tail -1' | tr -d '\r')"
docker compose cp "itil:$good" "$work/good.tar.gz" > /dev/null 2>&1
./itilctl restore "$work/good.tar.gz" --yes > "$work/rescue.log" 2>&1 || { tail -40 "$work/rescue.log"; exit 1; }
load_fixture
[[ "$(fixture check E2E-Temoin)" == present ]] && login "$password" && ok "restauration depuis le mode secours" || ko "restauration impossible"

echo "Mise à niveau"
in_app sh -c 'echo version-precedente > /var/www/itil/.itil/release'
./itilctl restart > "$work/upgrade.log" 2>&1 || { tail -40 "$work/upgrade.log"; exit 1; }
load_fixture
docker compose logs itil 2>&1 | grep 'Mise à niveau terminée' > /dev/null && ok "mise à niveau exécutée" || ko "mise à niveau non exécutée"
in_app sh -c 'ls /var/www/itil/.itil/backups/pre-upgrade/*.tar.gz' > /dev/null && ok "sauvegarde préalable créée" || ko "sauvegarde préalable absente"
[[ "$(fixture check E2E-Temoin)" == present ]] && ok "données conservées" || ko "données perdues"
login "$password" && ok "connexion après mise à niveau" || ko "connexion après mise à niveau"

echo "Mot de passe"
printf 'Nouveau-Pass-2026!\n' | ./itilctl reset-password admin > /dev/null 2>&1
login 'Nouveau-Pass-2026!' && ok "réinitialisation" || ko "réinitialisation"
echo "Tous les tests sont passés."
