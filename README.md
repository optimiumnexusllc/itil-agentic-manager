# ITIL-AGENTIC-MANAGER

Plateforme ITSM et CMDB : demandes, incidents, problèmes, changements, catalogue de services, SLA, portail utilisateur.
C'est une version modifiée d'[iTop](https://github.com/Combodo/iTop) 3.3.0-1 de Combodo, livrée avec une installation entièrement automatisée.

| Connexion | CMDB |
|---|---|
| ![Page de connexion](docs/images/1login.png) | ![Tableau de bord CMDB](docs/images/3cmdb.png) |

## Installer

Sur un serveur Linux avec Docker et 2 Go de mémoire :

```bash
curl -fsSL https://raw.githubusercontent.com/optimiumnexusllc/itil-agentic-manager/main/install.sh \
  | sudo bash -s -- --url https://itil.mondomaine.fr
```

Ajouter `--install-docker` si Docker est absent, `--demo` pour des données d'exemple. `install.sh --help` liste les options.

La commande crée les secrets, installe la base et l'application, active HTTPS et les tâches planifiées, puis attend que le service réponde.
Le mot de passe du compte `admin` est dans `/opt/itil-agentic-manager/.env` ; changez-le après la première connexion.

Le certificat est auto-signé au départ. Pour le remplacer, déposez `server.crt` et `server.key` dans `certs/`, puis `./itilctl restart`.

## Exploiter

Depuis `/opt/itil-agentic-manager`, en root :

| Commande | Effet |
|---|---|
| `./itilctl status` / `logs` | état des services, journal |
| `./itilctl backup` | sauvegarde complète dans `backups/` |
| `./itilctl restore <archive>` | restauration, y compris d'une sauvegarde native d'iTop |
| `./itilctl update` | sauvegarde, nouvelle version, mise à niveau |
| `./itilctl rollback` | annule la dernière mise à jour |
| `./itilctl extension <répertoire>` | installation d'une extension iTop |
| `./itilctl reset-password [login]` | nouveau mot de passe |
| `./itilctl restart` | applique les changements de `.env` |

Détails, migration depuis iTop, base externe, proxy inverse, LDAP, e-mail et IA : [docs/EXPLOITATION.md](docs/EXPLOITATION.md).

## Ce que contient le dépôt

| Chemin | Contenu |
|---|---|
| `app/` | l'application, générée à partir d'iTop par `tools/rebrand/` |
| `branding/` | nom, palette (`brand.json`) et logos |
| `deploy/`, `Dockerfile`, `compose.yaml` | image tout-en-un : Apache, PHP 8.3, MariaDB, ordonnanceur |
| `tests/e2e.sh` | installation, connexion, sauvegarde, restauration et mise à niveau réelles, rejouées par la CI |

Ce qui a été rebrandé, ce qui ne l'est pas et pourquoi : [docs/REBRANDING.md](docs/REBRANDING.md).

## Licence

AGPL-3.0, comme l'œuvre d'origine ; voir [LICENSE](LICENSE) et [NOTICE](NOTICE). Si vous modifiez ce logiciel et le rendez accessible par un réseau, vous devez en proposer le code source à ses utilisateurs : le pied de la page de connexion et la fenêtre « À propos » pointent vers ce dépôt.

Ce projet n'est affilié ni à Combodo ni à PeopleCert, titulaire de la marque ITIL.
