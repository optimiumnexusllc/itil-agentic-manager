#!/usr/bin/env bash
# Parcours d'installation complet sur un vrai serveur jetable : sans Docker au départ, réponses dans un fichier, réglages métier,
# reprise, planification, réparation, certificat, mise à jour défectueuse annulée, lot hors ligne, désinstallation.
# DANGER : retire Docker et ses données. FULL=0 saute ce qui demande Docker Hub ou systemd.
set -euo pipefail
[[ "${CI:-}" == true || "${JETABLE:-}" == oui ]] || { echo "Réservé à une machine jetable (JETABLE=oui)." >&2; exit 2; }
src="$(cd "$(dirname "$0")/.." && pwd)"; FULL="${FULL:-1}"
work="$(mktemp -d)"; DIR=/opt/itil-agentic-manager
ok() { echo "  ok  $*"; }
ko() { echo "  ÉCHEC  $*" >&2; [[ -z "${log:-}" ]] || tail -40 "$log" >&2; exit 1; }
run() { log="$work/$1.log"; shift; "$@" > "$log" 2>&1; }
secret() { sed -n "s/^$1=//p" "$DIR/.env"; }

if [[ $FULL == 1 ]]; then
  echo "Serveur nu"
  systemctl stop docker docker.socket containerd 2> /dev/null || true
  apt-get -y -q purge 'docker*' 'containerd*' 'moby*' > "$work/purge.log" 2>&1 || true
  rm -rf /var/lib/docker /var/lib/containerd; hash -r
  ! command -v docker > /dev/null && ok "Docker retiré" || ko "Docker toujours là"
fi
rm -rf "$DIR"; mkdir -p "$DIR"; tar -C "$src" --exclude=./.git -c . | tar -x -C "$DIR"

echo "Contrôle préalable"
run check0 bash "$DIR/install.sh" --check --url https://itil.essai.test --http-port 1x && ko "port invalide accepté" || ok "port invalide refusé"
printf 'PUBLIC_URL=https://itil.essai.test\nINCONNU=1\nINSTALL_ALL=oui\nINSTALL_AI=non\n' > "$work/faux.conf"
run check1 bash "$DIR/install.sh" --config "$work/faux.conf" && ko "réglage inconnu accepté" || { grep -q "réglage inconnu.*INCONNU" "$log" && ok "réglage inconnu refusé" || ko "motif du refus"; }
[[ ! -f "$DIR/.env" ]] && ok "rien n'a été configuré" || ko ".env créé malgré l'erreur"
run check2 bash "$DIR/install.sh" --check --url https://itil.local --letsencrypt a@b.fr && ko "nom privé accepté pour Let's Encrypt" || ok "nom privé refusé pour Let's Encrypt"
python3 -m http.server 80 > /dev/null 2>&1 & squat=$!; sleep 1
run check3 bash "$DIR/install.sh" --check --url https://itil.essai.test && ko "port occupé non vu" || { grep -q "port 80 déjà utilisé" "$log" && ok "port occupé signalé" || ko "motif du refus"; }
kill $squat; wait $squat 2> /dev/null || true

echo "Installation complète sans question"
cat > "$work/reglages.json" <<'J'
{"organisation": {"nom": "Essai SA", "code": "ESSAI"}, "equipes": ["Support", {"nom": "Réseau", "email": "reseau@essai.test"}],
 "marque": {"name": "Essai Support", "primary": "#8F1D3F"},
 "messagerie": {"host": "smtp.essai.test", "username": "itil", "password": "env:SECRET_SMTP", "from": "itil@essai.test"},
 "annuaires": [{"label": "Annuaire", "type": "ad", "host": "dc.essai.test", "bind_dn": "svc@essai.test", "bind_pwd": "env:SECRET_SMTP", "base_dn": "DC=essai,DC=test", "default_profiles": ["Portal user"]}],
 "boites_mail": [{"label": "Support", "enabled": false, "host": "imap.essai.test", "username": "support@essai.test", "password": "x", "domains": ["essai.test"], "equipe": "Support"}],
 "supervision": [{"label": "Zabbix", "tool": "zabbix", "equipe": "Réseau"}], "agents": ["Siège"], "failles": {"threshold": "critical", "equipe": "Support"},
 "decouverte": {"seeds": ["10.9.9.1"]}, "etat_des_services": {"services": ["Messagerie", "Réseau"]}, "satisfaction": true, "rapports": [{"label": "Mensuel", "emails": "dg@essai.test"}]}
J
cat > "$work/reponses.conf" <<C
PUBLIC_URL=https://itil.essai.test
INSTALL_ALL=oui
INSTALL_AI=non
INSTALL_SETTINGS=reglages.json
SECRET_SMTP=S3cret|&'"\$x
BACKUP_COPY=$work/copie
BACKUP_KEEP_DAYS=15
C
mkdir "$work/copie"
[[ $FULL == 1 ]] && build=--build || build=
[[ $FULL == 1 ]] || echo "IMAGE=$IMAGE" >> "$work/reponses.conf"
# shellcheck disable=SC2086
run install bash "$DIR/install.sh" --config "$work/reponses.conf" $build || ko "installation"
ok "installée en une commande"
grep -E '^  [✓!✗]' "$log" | sed 's/^/    /'
grep -q "S3cret" "$log" && ko "secret affiché" || ok "aucun secret affiché"
[[ "$(sed -n 's/^SECRET_SMTP=//p' "$DIR/secrets.env")" == "S3cret|&'\"\$x" && "$(stat -c %a "$DIR/secrets.env" "$DIR/.env" | sort -u)" == 600 ]] && ok "secrets intacts et protégés" || ko "secrets"
docker exec "$(docker compose --project-directory "$DIR" ps -q itil)" printenv | grep SECRET_ > /dev/null && ko "secret exposé à l'application" || ok "secrets de réglage absents de l'application"
cd "$DIR"; db() { docker compose exec -T itil mariadb -N -B itil -e "$1"; }
[[ "$(db 'SELECT COUNT(*) FROM organization')" == 1 && "$(db 'SELECT name FROM organization')" == "Essai SA" ]] && ok "organisation renommée" || ko "organisation : $(db 'SELECT name FROM organization')"
curl --noproxy '*' -sk --connect-to itil.essai.test:443:127.0.0.1:443 https://itil.essai.test/pages/UI.php | grep "Essai Support" > /dev/null && ok "marque appliquée" || ko "marque"
[[ -n "$(docker compose ps -q decouverte)" ]] && ok "découverte en service" || ko "découverte"

echo "Reprise"
before="$(secret ADMIN_PASSWORD)$(secret DB_PASSWORD)"
run again bash "$DIR/install.sh" --config "$work/reponses.conf" --http-port 80 || ko "seconde installation"
[[ "$(secret ADMIN_PASSWORD)$(secret DB_PASSWORD)" == "$before" ]] && ok "relancée sans changer les secrets" || ko "secrets changés"
grep -q "Version en place conservée" "$log" && ok "version en place conservée" || ko "version changée sans sauvegarde"
grep -q "montré une seule fois" "$log" && ko "jetons recréés" || ok "aucun doublon dans les réglages"
[[ "$(db "SELECT COUNT(*) FROM contact WHERE finalclass = 'Team'")" == 2 ]] && ok "deux équipes, toujours deux" || ko "équipes en double"
echo '{"annuaire": {}}' > "$work/x.json"; run bad ./itilctl apply "$work/x.json" && ko "rubrique inconnue acceptée" || ok "rubrique inconnue refusée"
echo '{"messagerie": {"password": "env:SECRET_ABSENT"}}' > "$work/x.json"; run bad ./itilctl apply "$work/x.json" && ko "secret absent accepté" || { grep -q SECRET_ABSENT "$log" && ok "secret absent signalé" || ko "motif du refus"; }
echo '{"messagerie": {"host": "x y", "from": "a@b.fr"}, "equipes": ["Troisième"]}' > "$work/x.json"; run bad ./itilctl apply "$work/x.json" && ko "réglage faux accepté" || { [[ "$(db "SELECT COUNT(*) FROM contact WHERE finalclass = 'Team'")" == 3 ]] && ok "un réglage faux n'empêche pas les autres" || ko "autres réglages"; }

echo "Contrôle et planification"
run json ./itilctl check --json || true; python3 -c 'import json, sys; d = json.load(open(sys.argv[1])); assert {"Service", "Adresse", "Automatismes", "E-mails"} <= {x["topic"] for x in d}, d; bad = [x for x in d if x["state"] == "defaut"]; assert not bad, bad' "$log" && ok "contrôle lisible par une machine, sans défaut" || ko "contrôle"
if [[ -d /run/systemd/system ]]; then
  systemctl is-active -q itil-backup.timer && systemctl is-active -q itil-watch.timer && ok "minuteries actives" || ko "minuteries"
  systemctl start itil-backup.service || { journalctl -u itil-backup --no-pager | tail; ko "sauvegarde planifiée"; }
else ./itilctl backup --daily > /dev/null || ko "sauvegarde planifiée"; fi
ls "$work"/copie/itil-2*.tar.gz > /dev/null && gzip -t "$work"/copie/itil-2*.tar.gz && ok "sauvegarde copiée hors de l'application" || ko "copie de sauvegarde"
touch -d '40 days ago' backups/itil-20200101-000000.tar.gz; ./itilctl backup --daily > /dev/null; [[ ! -e backups/itil-20200101-000000.tar.gz ]] && ok "anciennes sauvegardes retirées" || ko "ménage"

echo "Réparation"
rm -f /run/itil-malade /run/itil-relance
if [[ -d /run/systemd/system ]]; then systemctl stop itil-watch.timer; fi
docker kill "$(docker compose ps -q itil)" > /dev/null; sleep 2
run check4 ./itilctl check && ko "panne non vue" || ok "panne signalée"
./itilctl heal > /dev/null; run heal ./itilctl heal || ko "relance"; run check5 ./itilctl check && ok "service relancé seul" || ko "service toujours en panne"

if [[ $FULL == 1 ]]; then
  echo "Certificat automatique"
  run tls ./itilctl tls letsencrypt internal || ko "serveur de certificats"
  curl --noproxy '*' -sk -o "$work/page" -D "$work/head" --connect-to itil.essai.test:443:127.0.0.1:443 https://itil.essai.test/pages/UI.php; grep -q auth_pwd "$work/page" && grep -i '^set-cookie:.*secure' "$work/head" > /dev/null && ok "application servie derrière lui" || ko "page derrière le certificat"
  curl --noproxy '*' -s -o /dev/null -w '%{redirect_url}' --connect-to itil.essai.test:80:127.0.0.1:80 http://itil.essai.test/ | grep '^https://itil.essai.test' > /dev/null && ok "HTTP redirigé" || ko "redirection"
  [[ "$(secret HTTP_PORT)" == 127.0.0.1:* ]] && ! ss -Hltn | awk '{print $4}' | grep -E '^(0\.0\.0\.0|\*|\[::\]):8(180|543)$' > /dev/null && ok "application retirée du réseau public" || ko "port direct encore ouvert"
  run check6 ./itilctl check || ko "contrôle avec certificat automatique"
  run tlsoff ./itilctl tls off || ko "retour au certificat d'origine"
  [[ "$(secret HTTP_PORT)" == 80 && "$(secret BEHIND_PROXY)" == 0 ]] && run check7 ./itilctl check && ok "retour au certificat d'origine" || ko "retour"

  echo "Mise à jour automatique"
  docker run -d --name registre -p 127.0.0.1:5000:5000 registry:2 > /dev/null
  good="$(docker inspect -f '{{.Config.Image}}' "$(docker compose ps -q itil)")"; R=127.0.0.1:5000/itil:latest
  docker tag "$good" "$R"; docker push -q "$R" > /dev/null; ./itilctl set IMAGE "$R"; ./itilctl up > /dev/null
  run same ./itilctl update --auto && grep -q "Déjà à jour" "$log" && ok "rien à faire : aucune interruption" || ko "mise à jour inutile"
  printf 'FROM %s\nENTRYPOINT ["sh", "-c", "echo version cassee; sleep 1; exit 1"]\n' "$good" | docker build -q -t "$R" - > /dev/null; docker push -q "$R" > /dev/null; docker tag "$good" "$R"
  run broken ./itilctl update --auto && ko "version cassée déclarée bonne" || ok "version cassée refusée"
  [[ "$(secret IMAGE)" == itil-agentic-manager:previous ]] && run check8 ./itilctl check && ok "version précédente rétablie seule" || ko "retour en arrière"
  [[ "$(db "SELECT COUNT(*) FROM organization WHERE name = 'Essai SA'")" == 1 ]] && ok "données intactes" || ko "données"
  ./itilctl update --auto | grep suspendues > /dev/null && ok "pas de nouvelle tentative sur une version cassée" || ko "boucle de mise à jour"
  docker rm -f registre > /dev/null; ./itilctl set IMAGE "$good"; ./itilctl up > /dev/null

  echo "Serveur sans Internet"
  docker tag "$good" itil-essai:lot; ./itilctl set IMAGE itil-essai:lot # un autre nom d'image doit suivre le lot
  run bundle ./itilctl bundle "$work/lot.tar" || ko "lot"
  tar -tf "$work/lot.tar" | grep -E '^itil-agentic-manager/(\.env|secrets\.env|backups/.+)$' > /dev/null && ko "secrets dans le lot" || ok "lot sans secrets ($(du -h "$work/lot.tar" | cut -f1))"
fi

docker tag "$(docker inspect -f '{{.Config.Image}}' "$(docker compose ps -q itil)")" itil-essai:local
echo "Désinstallation"
run uninstall ./itilctl uninstall --purge --yes || ko "désinstallation"
[[ -z "$(docker ps -aq --filter label=com.docker.compose.project=itil-agentic-manager)$(docker volume ls -q --filter label=com.docker.compose.project=itil-agentic-manager)" && ! -e /etc/systemd/system/itil-backup.timer && ! -e /etc/cron.d/itil && ! -e /usr/local/bin/itilctl ]] && ok "rien ne reste" || ko "restes"
ls backups/*.tar.gz > /dev/null && ok "sauvegardes gardées" || ko "sauvegardes perdues"

if command -v ansible-playbook > /dev/null; then
  echo "Parc de serveurs (Ansible)"
  rm -f .env secrets.env; cd /
  cat > "$work/vars.json" <<V
{"ansible_connection": "local", "itil_url": "https://itil.essai.test", "itil_source": "file://$src/install.sh", "itil_reglages": "$work/reglages.json",
 "itil_reponses": {"IMAGE": "itil-essai:local", "INSTALL_AI": "non"}, "itil_secrets": {"SECRET_SMTP": "x|y"}}
V
  printf '[itil]\nlocalhost\n' > "$work/inventaire"
  playbook() { run "$1" ansible-playbook -i "$work/inventaire" -e "@$work/vars.json" "$DIR/deploy/industrialisation/ansible/installer.yml"; }
  playbook parc1 && ok "serveur installé" || ko "installation par Ansible"
  playbook parc2 && grep -E 'changed=0 .*failed=0' "$log" > /dev/null && ok "second passage sans aucun changement" || ko "second passage"
  sed -i 's/Essai SA/Essai SARL/' "$work/reglages.json"
  playbook parc3 && (cd "$DIR" && [[ "$(db "SELECT COUNT(*) FROM organization WHERE name = 'Essai SARL'")" == 1 ]]) && ok "réglage changé, réglage appliqué" || ko "changement de réglage"
  "$DIR/itilctl" uninstall --purge --yes > /dev/null; rm -rf /etc/itil-install
fi

if [[ $FULL == 1 ]]; then
  cd /; docker system prune -af --volumes > /dev/null 2>&1 || true
  mkdir "$work/hors"; tar -xf "$work/lot.tar" -C "$work/hors"; rm "$work/lot.tar"
  iptables -I OUTPUT -p tcp -m multiport --dports 80,443 ! -o lo ! -d 172.16.0.0/12 -m owner --uid-owner 0 -j REJECT
  run offline bash "$work/hors/itil-agentic-manager/install.sh" --offline --url https://itil.essai.test --https-port 443 || { iptables -D OUTPUT 1; ko "installation hors ligne"; }
  iptables -D OUTPUT 1
  ok "installée sans Internet"; cd "$work/hors/itil-agentic-manager"; 
  ./itilctl uninstall --purge --yes > /dev/null
fi
rm -rf "$work"
echo "Parcours d'installation validé."
