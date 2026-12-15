#!/usr/bin/env bash
# Pose puis retire l'habillage dans des conteneurs Ubuntu et Debian, et vérifie que chaque fichier revient à l'identique.
# Usage : tests/os_container.sh [image…]. Le démarrage (GRUB, splash) est testé par os_vm.sh.
# shellcheck disable=SC2016 # commandes évaluées dans le conteneur
set -euo pipefail
cd "$(dirname "$0")/.."
for image in "${@:-ubuntu:24.04}"; do
  echo "== $image"
  docker run --rm ${NET:+--network "$NET"} -v "$PWD:/depot:ro" "$image" bash -euc '
    ok() { echo "  ok  $*"; }; ko() { echo "  ÉCHEC  $*"; exit 1; }
    export DEBIAN_FRONTEND=noninteractive
    { apt-get update -qq; apt-get install -y -qq --no-install-recommends openssh-server sudo iproute2 procps bash kbd base-files; } > /tmp/apt.log 2>&1 || { tail /tmp/apt.log; exit 1; }
    # Contenu, type, droits et propriétaire de tout /etc, plus les réglages de dpkg
    state() { (cd /; find etc usr/lib/os-release -not -path "etc/ssl/*" -printf "%p %y %m %u %l\n" | sort; find etc -type f -print0 | sort -z | xargs -0 md5sum; dpkg-divert --list; dpkg-statoverride --list || true) 2>/dev/null; }
    mkdir -p /etc/ssh/sshd_config.d /etc/update-motd.d; state > /tmp/avant
    /depot/os/brand.sh install --lang fr --dir /opt/itil > /tmp/pose 2>&1 || { cat /tmp/pose; ko "pose"; }
    /depot/os/brand.sh install > /dev/null && /depot/os/brand.sh status > /tmp/etat && ok "pose, répétable" || { cat /tmp/etat; ko "état"; }
    . /etc/os-release; [ "$PRETTY_NAME" = ITIL-AGENTIC-MANAGER ] && [ "$ID" = "$(. /usr/lib/os-release; echo "$ID")" ] && [ -n "$VERSION_CODENAME" ] && ok "nom changé, identifiants conservés pour apt"
    grep -q ITIL-AGENTIC-MANAGER /etc/issue && /usr/sbin/sshd -T | grep -q "^banner /etc/issue.net" && ok "console et SSH"
    run-parts /etc/update-motd.d > /tmp/motd; grep -q "Mémoire" /tmp/motd && ! grep -qiE "ubuntu.com|landscape|debian.org" /tmp/motd && ok "tableau de bord seul à la connexion"
    NO_COLOR=1 itil | grep -q "$(printf "\033")" && ko "couleurs hors terminal" || ok "sortie sans couleur hors terminal"
    useradd -m -s /bin/bash essai; su - essai -c "bash -lic \"echo \\\"[\\\$PROMPT_COMMAND]\\\"; __itil_prompt; echo \\\"\\\$PS1\\\"\"" 2>/dev/null | tee /tmp/ps | grep -q "●" && ok "invite de commandes" || { cat /tmp/ps; ko "invite"; }
    su - essai -c "echo PS1=perso >> ~/.bashrc; bash -lic \"__itil_prompt; echo \\\$PS1\"" 2>/dev/null | grep -qx perso && ok "invite personnalisée respectée"
    userdel -r essai 2>/dev/null
    apt-get install -y -qq --reinstall base-files > /tmp/apt.log 2>&1 && grep -q ITIL /etc/issue && grep -q ITIL /etc/os-release && ok "une mise à jour du système ne bloque pas et ne défait rien"
    /depot/os/brand.sh uninstall > /dev/null; state > /tmp/apres
    # La création du compte d essai laisse des copies de secours (passwd-, group-…)
    diff <(grep -vE "etc/(passwd|group|shadow|gshadow|subuid|subgid)-?( |$)" /tmp/avant | grep -vE "^etc d|^etc/ssh/ssh_host") <(grep -vE "etc/(passwd|group|shadow|gshadow|subuid|subgid)-?( |$)" /tmp/apres | grep -vE "^etc d|^etc/ssh/ssh_host") && ok "système rétabli à l identique" || ko "différences ci-dessus"
    [ ! -e /usr/local/bin/itil ] && [ ! -e /usr/local/lib/itil-os ] && ok "aucun reste"
  '
done
