# Installation

## En une commande

```bash
curl -fsSL https://raw.githubusercontent.com/optimiumnexusllc/itil-agentic-manager/main/install.sh \
  | sudo bash -s -- --all --url https://itil.mondomaine.fr --letsencrypt vous@mondomaine.fr
```

Il faut un serveur Linux (x86_64 ou aarch64), 2 Go de mémoire et 8 Go de disque ; 8 Go de mémoire et 20 Go de disque avec l'IA locale.

La commande contrôle d'abord le serveur et dit tous les défauts en une fois, sans rien modifier. Ensuite elle :

1. installe Docker s'il est absent ;
2. tire les secrets au sort, installe la base et l'application ;
3. obtient le certificat et le fait renouveler ;
4. met en service la découverte du réseau, et l'IA locale si la mémoire suffit ;
5. applique vos réglages métier, s'il y en a ;
6. planifie les sauvegardes et la surveillance, et fait la première sauvegarde ;
7. vérifie le tout et donne l'adresse.

Sans aucune option, dans un terminal, elle pose quelques questions. `--check` s'arrête après le contrôle du serveur. `--help` liste les options.

La relancer est sans danger : elle reprend une installation interrompue ou applique les options données. Les secrets, les données et la version en place ne changent pas ; `itilctl update` change de version.

| Code de sortie | Sens |
|---|---|
| 0 | tout est en service |
| 1 | l'installation n'a pas abouti, la cause est affichée |
| 3 | l'application est en service, un composant facultatif est à reprendre (commande affichée) |

## Certificat

| Cas | Commande |
|---|---|
| Nom public, ports 80 et 443 ouverts depuis Internet | `--letsencrypt e-mail`, ou plus tard `itilctl tls letsencrypt e-mail` |
| Certificat de votre autorité | déposer `server.crt` et `server.key` dans `certs/`, puis `itilctl restart` |
| Proxy inverse existant | `--behind-proxy` |
| Rien de tout cela | certificat auto-signé |

`itilctl tls off` revient au certificat d'origine.

## Sans question : fichier de réponses

```bash
cp deploy/industrialisation/reponses.exemple.conf reponses.conf   # à remplir
sudo ./install.sh --config reponses.conf
```

Le fichier est lu ligne à ligne et jamais exécuté. Un réglage inconnu arrête l'installation.

## Réglages métier

[`reglages.exemple.json`](../deploy/industrialisation/reglages.exemple.json) décrit l'organisation, les équipes, la marque, la messagerie, les annuaires, la connexion unique, les boîtes e-mail, la supervision, les clés d'agents, la recherche de failles, la découverte, l'état des services, la satisfaction et les rapports.

```bash
sudo itilctl set SECRET_SMTP              # demandé sans l'afficher, rangé dans secrets.env
sudo itilctl apply reglages.json
```

- Chaque élément est retrouvé par son nom : appliquer deux fois ne crée pas de doublon.
- Ce que le fichier ne cite pas n'est pas touché. Retirer un élément du fichier ne le supprime pas de l'application.
- Une rubrique refusée est signalée et n'empêche pas les autres.
- Les jetons d'agents et de supervision sont affichés une seule fois, à leur création.

## Plusieurs serveurs : Ansible

```bash
cd deploy/industrialisation/ansible
cp inventaire.exemple.ini inventaire.ini
ansible-playbook -i inventaire.ini installer.yml
ansible-playbook -i inventaire.ini installer.yml -e itil_mise_a_jour=true
```

Les serveurs sont traités l'un après l'autre. Un second passage ne change rien si rien n'a changé. Les mots de passe vont dans `itil_secrets`, à chiffrer avec `ansible-vault`.

## Machine créée chez un hébergeur : cloud-init

Coller [`cloud-init.yaml`](../deploy/industrialisation/cloud-init.yaml) dans les données utilisateur. Le serveur s'installe à son premier démarrage ; suivi : `sudo tail -f /var/log/itil-install.log`.

L'[image système](SYSTEME.md) lit le même fichier `/etc/itil-install.conf`.

## Serveur sans Internet

Sur un serveur relié à Internet où l'application est installée :

```bash
sudo itilctl bundle itil.tar          # --ai ajoute le moteur d'IA, sans ses modèles
```

Sur le serveur isolé, où Docker est déjà installé :

```bash
sudo tar -xf itil.tar -C /opt
sudo /opt/itil-agentic-manager/install.sh --offline --url https://itil.interne.fr
sudo itilctl update --offline nouveau-lot.tar      # plus tard
```

Le lot ne contient ni `.env`, ni secrets, ni sauvegardes, ni certificats. Son empreinte est vérifiée au chargement.

## Après l'installation

`sudo itilctl check` contrôle le service, l'adresse, le certificat, les automatismes, les e-mails, la découverte, l'IA, les sauvegardes, la planification et le disque. Il sort en erreur si un point est en défaut ; `--json` sert à un outil de supervision.

## Désinstaller

`sudo itilctl uninstall` retire le service et sa planification, et garde les données. Avec `--purge`, les données, modèles et certificats sont supprimés aussi ; les archives de `backups/` restent dans tous les cas.
