#!/usr/bin/env bash
# Exécute les tâches de fond (notifications, SLA, sauvegardes…) avec le compte de service dédié.
set -uo pipefail
cd /var/www/itil/webservices || exit 1
while true; do
  out="$(php cron.php --param_file=/var/lib/itil/scheduler.params 2>&1)"; rc=$?
  if [[ $rc -ne 0 || "$out" == *ERROR* || "$out" == *"wrong credentials"* ]]; then
    echo "[scheduler] code $rc : $out"
  fi
  sleep 60
done
