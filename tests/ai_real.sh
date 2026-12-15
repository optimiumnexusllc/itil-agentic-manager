#!/usr/bin/env bash
# Essai des agents avec un vrai modèle local. À lancer depuis une copie jetable du dépôt ; télécharge environ 2,5 Go.
# Contrôle la mécanique et affiche les réponses : la qualité dépend du modèle choisi (AI_TEST_MODEL).
set -euo pipefail
cd "$(dirname "$0")/.."
[[ ! -f .env ]] || { echo "Un .env existe déjà : lancer ce test depuis une copie jetable du dépôt." >&2; exit 2; }
export COMPOSE_PROJECT_NAME=itil-ai
cleanup() {
  rc=$?
  [[ $rc -eq 0 ]] || docker compose --profile ai logs --tail 60 || true
  docker compose --profile ai down -v > /dev/null 2>&1 || true
  rm -f .env
}
trap cleanup EXIT
# shellcheck disable=SC2086
./install.sh --url http://localhost:18080 --http-port 18080 --https-port 18443 ${E2E_INSTALL_ARGS:-}
./itilctl ai on "${AI_TEST_MODEL:-qwen2.5:1.5b}"
docker compose cp tests/suite-fixture.php itil:/tmp/suite-fixture.php
docker compose exec -T itil chmod 644 /tmp/suite-fixture.php
docker compose exec -T itil supervisorctl stop scheduler
run() { docker compose exec -T itil runuser -u www-data -- php /tmp/suite-fixture.php "$@" | tail -1; }
run setup > /dev/null
sleep 2
first="$(run ticket 'Je ne reçois plus mes mails' 'Bonjour, Outlook me dit que ma boîte est pleine et je ne reçois plus aucun message depuis ce matin.')"
second="$(run ticket 'Liste de diffusion pour la paie' 'Merci de créer une liste de diffusion paie@ avec les quatre personnes du service.')"
run process 'ItilSuite\AI\AgentProcess' 900
for id in "$first" "$second"; do
  echo "--- demande $id"
  actions="$(run actions "$id")"
  python3 -m json.tool --no-ensure-ascii <<< "$actions"
  python3 - "$actions" <<'PY'
import json, sys
a = json.loads(sys.argv[1])
assert a and "triage" in a, "aucune qualification"
assert a["triage"]["confidence"] > 0, "confiance nulle"
assert not [k for k, v in a.items() if v["status"] == "failed"], "un agent a échoué"
PY
done
echo "--- question"
answer="$(run ask 'Que faire quand ma boîte de messagerie est pleine ?')"
echo "$answer"
python3 -c 'import json, sys; a = json.loads(sys.argv[1]); assert len(a["answer"]) > 20' "$answer"
echo "Agents validés avec un vrai modèle."
