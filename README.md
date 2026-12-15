# ITIL-AGENTIC-MANAGER

Plateforme ITSM et CMDB : demandes, incidents, problèmes, changements, catalogue de services, SLA, portail utilisateur.
Elle y ajoute la découverte automatique du réseau, une page de demande pour les utilisateurs, un éditeur d'alertes, la marque blanche, le suivi des échéances, l'intégration à l'annuaire et des agents IA qui tournent sur votre serveur.
C'est une version modifiée d'[iTop](https://github.com/Combodo/iTop) 3.3.0-1 de Combodo, livrée avec une installation entièrement automatisée.

| | |
|---|---|
| ![Page de connexion](docs/images/1login.png) | ![Pilotage](docs/images/2pilotage.png) |
| ![Découverte du réseau](docs/images/7decouverte.png) | ![Sous-réseaux et VLAN](docs/images/8reseaux.png) |
| ![Page de demande](docs/images/9demande.png) | ![Éditeur d'alertes](docs/images/10alerte.png) |
| ![Messagerie SMTP](docs/images/11messagerie.png) | ![Actifs découverts](docs/images/12actifs.png) |
| ![Marque blanche](docs/images/4marque.png) | ![Échéances](docs/images/5echeances.png) |
| ![Agents IA](docs/images/6agents.png) | ![Tableau de bord CMDB](docs/images/3cmdb.png) |

Captures prises sur des données d'exemple ; le réseau découvert est celui, simulé, des tests.

## Ce qui s'ajoute à iTop

| Module | Ce qu'il fait |
|---|---|
| Pilotage | une page d'accueil : délais, charge, échéances et décisions à prendre |
| Découverte du réseau | trouve seul les sous-réseaux, les VLAN et les équipements, les range dans leur catégorie de la CMDB et les tient à jour, avec leurs interfaces, leurs liens aux commutateurs et leurs machines virtuelles |
| Nouvelle demande | une page pour les utilisateurs : décrire son besoin, catégorie et réponses proposées pendant la saisie, pièces jointes, suivi ; questions propres à chaque catégorie |
| Notifications et alertes | serveur SMTP, SMTPS ou STARTTLS testé pas à pas ; alertes composées sans code (événement, conditions, délais, destinataires, e-mail, application, Teams, Slack, Google Chat, webhook) avec aperçu sur un cas réel |
| Marque blanche | nom, logos, favicon, couleurs, police, page de connexion, e-mails et portail ; un profil par nom d'hôte, aperçu en direct, historique, import et export |
| Échéances | licences, contrats, garanties, fins de support, certificats TLS, domaines, jetons : rappels par e-mail à plusieurs paliers, escalade, récapitulatif par personne, demande de renouvellement |
| Annuaire | Active Directory ou LDAP, en LDAPS ou StartTLS : test pas à pas, groupes associés aux profils, simulation, synchronisation planifiée ; un employé peut ouvrir une demande dès sa première connexion |
| Agents IA | qualifient, affectent, rapprochent et résument les tickets, rédigent réponses et fiches FAQ ; vigie des délais et des pannes ; autonomie réglable par agent, annulation, journal |

Mode d'emploi : [docs/MODULES.md](docs/MODULES.md).

## Jusqu'au système d'exploitation

Le serveur peut porter la marque dès l'allumage : menu GRUB, écran de démarrage, console, SSH, message d'accueil et shell.

| | |
|---|---|
| ![Menu GRUB](docs/images/os-1grub.png) | ![Écran de démarrage](docs/images/os-2demarrage.png) |
| ![Console](docs/images/os-5console.png) | ![Tableau de bord à la connexion](docs/images/os-6connexion.png) |

```bash
sudo ./itilctl os on                        # habille ce serveur (Ubuntu, Debian) ; « os off » rétablit tout
sudo os/image/build.sh --out itil.qcow2     # ou construit une image système complète, prête à démarrer
```

Détails, garanties et limites : [docs/SYSTEME.md](docs/SYSTEME.md).

## Installer

Sur un serveur Linux avec Docker et 2 Go de mémoire :

```bash
curl -fsSL https://raw.githubusercontent.com/optimiumnexusllc/itil-agentic-manager/main/install.sh \
  | sudo bash -s -- --url https://itil.mondomaine.fr
```

Ajouter `--ai` pour l'IA locale (8 Go de mémoire), `--os` pour habiller aussi le serveur, `--install-docker` si Docker est absent, `--demo` pour des données d'exemple. `install.sh --help` liste les options.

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
| `./itilctl discovery on` / `off` | démarre ou arrête la découverte du réseau depuis ce serveur |
| `./itilctl ai on` / `off` | démarre ou arrête l'IA locale |
| `./itilctl os on` / `off` | habille le serveur aux couleurs du produit, ou le rétablit |
| `./itilctl restart` | applique les changements de `.env` |

Détails, migration depuis iTop, base externe, proxy inverse et dépannage : [docs/EXPLOITATION.md](docs/EXPLOITATION.md).

## Ce que contient le dépôt

| Chemin | Contenu |
|---|---|
| `app/` | l'application, générée à partir d'iTop par `tools/rebrand/` |
| `suite/` | les modules ajoutés et le cœur de la marque blanche |
| `os/` | habillage du système et générateur d'image |
| `branding/` | nom, palette (`brand.json`), logos, icônes, illustrations et polices |
| `deploy/`, `Dockerfile`, `compose.yaml` | image tout-en-un : Apache, PHP 8.3, MariaDB, ordonnanceur |
| `tests/` | installation, sauvegarde, restauration, mise à niveau et modules (avec un vrai annuaire LDAP, un vrai modèle d'IA et un réseau simulé de quatre VLAN), rejoués par la CI |

Ce qui a été rebrandé, ce qui ne l'est pas et pourquoi : [docs/REBRANDING.md](docs/REBRANDING.md).

## Licence

AGPL-3.0, comme l'œuvre d'origine ; voir [LICENSE](LICENSE) et [NOTICE](NOTICE). Si vous modifiez ce logiciel et le rendez accessible par un réseau, vous devez en proposer le code source à ses utilisateurs : le pied de la page de connexion et la fenêtre « À propos » pointent vers ce dépôt.

Ce projet n'est affilié ni à Combodo ni à PeopleCert, titulaire de la marque ITIL.
