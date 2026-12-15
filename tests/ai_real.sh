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
# titre | description | classe | catégorie attendue (vide : aucune ne convient)
cases=(
  "Je ne reçois plus mes mails|Bonjour, Outlook me dit que ma boîte est pleine et je ne reçois plus aucun message depuis ce matin.|UserRequest|Boîte de messagerie pleine"
  "Liste de diffusion pour la paie|Merci de créer une liste de diffusion paie@ avec les quatre personnes du service.|UserRequest|Création de liste de diffusion"
  "Plus personne n'a de mails|Depuis 9 h, aucun collègue de l'étage ne peut envoyer ni recevoir. Le serveur de messagerie semble arrêté.|Incident|Panne du serveur de messagerie"
  "Badge perdu|J'ai perdu mon badge d'accès au bâtiment, comment en obtenir un nouveau ?|UserRequest|"
)
ids=()
for case in "${cases[@]}"; do
  IFS='|' read -r title text class _ <<< "$case"
  ids+=("$(run ticket "$title" "$text" "$class")")
done
start=$SECONDS
for _ in $(seq 20); do # chaque passage est limité à quatre minutes
  out="$(run process 'ItilSuite\AI\AgentProcess' 600)"; echo "$out"
  [[ "$out" != *rien* ]] || break
done
elapsed=$((SECONDS - start))
good=0
for i in "${!cases[@]}"; do
  IFS='|' read -r title _ class expected <<< "${cases[$i]}"
  actions="$(run actions "${ids[$i]}" "$class")"
  found="$(run get "$class" "${ids[$i]}" servicesubcategory_name)"
  echo "--- $title"
  python3 - "$actions" "$expected" "$found" <<'PY' && good=$((good + 1)) || [[ $? -eq 3 ]]
import json, sys
a, expected, found = json.loads(sys.argv[1]), sys.argv[2], json.loads(sys.argv[3])["servicesubcategory_name"]
assert a and "triage" in a, "aucune qualification"
bad = [k for k, v in a.items() if v["status"] == "failed"]
assert not bad, f"agents en échec : {bad}"
for k, v in a.items():
    print(f'  {k:10} {v["status"]:10} {v["confidence"]:3} %  {v["reason"][:90]}')
text = (a.get("reply", {}).get("proposal") or {}).get("text")
if text:
    print("  réponse :", text[:300])
ok = found == expected
print("  catégorie appliquée :", found or "aucune", "| attendue :", expected or "aucune", "|", "juste" if ok else "FAUX" if found else "laissée à une personne")
sys.exit(0 if ok else 3)
PY
done
echo "--- question"
answer="$(run ask 'Que faire quand ma boîte de messagerie est pleine ?')"
echo "$answer"
python3 -c 'import json, sys; a = json.loads(sys.argv[1]); assert len(a["answer"]) > 20' "$answer"
echo "BILAN ${AI_TEST_MODEL:-qwen2.5:1.5b} : $good/${#cases[@]} catégories justes, ${elapsed} s pour ${#cases[@]} tickets"
