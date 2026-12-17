# ITIL-AGENTIC-MANAGER

Plateforme ITSM et CMDB : demandes, incidents, problèmes, changements, catalogue de services, SLA, portail utilisateur.
Elle y ajoute ce qu'un service informatique rattache d'habitude à part : découverte du réseau, inventaire des postes, supervision et messagerie reliées aux tickets, automatisation approuvée, page d'état, rapports, conformité, marque blanche et agents IA qui tournent sur votre serveur.
C'est une version modifiée d'[iTop](https://github.com/Combodo/iTop) 3.3.0-1 de Combodo, livrée avec une installation entièrement automatisée.

| | |
|---|---|
| ![Page de connexion](docs/images/1login.png) | ![Pilotage](docs/images/2pilotage.png) |
| ![Page de demande](docs/images/9demande.png) | ![État des services](docs/images/29etat.png) |
| ![Découverte du réseau](docs/images/7decouverte.png) | ![Sous-réseaux et VLAN](docs/images/8reseaux.png) |
| ![Failles du parc logiciel](docs/images/14parc.png) | ![Licences achetées et utilisées](docs/images/15licences.png) |
| ![Supervision](docs/images/13supervision.png) | ![Automatisation](docs/images/18automatisation.png) |
| ![Arrivées et départs](docs/images/19parcours.png) | ![Étiquettes QR](docs/images/17etiquettes.png) |
| ![Rapport mensuel](docs/images/22rapport.png) | ![Prévisions](docs/images/23previsions.png) |
| ![Registre des risques](docs/images/24risques.png) | ![Mesures ISO 27001](docs/images/25mesures.png) |
| ![Satisfaction](docs/images/21satisfaction.png) | ![Agents IA](docs/images/6agents.png) |

Sur téléphone :

| | | | |
|---|---|---|---|
| ![Demande](docs/images/mobile-1demande.png) | ![État des services](docs/images/mobile-2etat.png) | ![Arrivées et départs](docs/images/mobile-3parcours.png) | ![Fiche d'un équipement scanné](docs/images/mobile-5scan.png) |

<details><summary>Autres écrans</summary>

| | |
|---|---|
| ![Éditeur d'alertes](docs/images/10alerte.png) | ![Messagerie SMTP](docs/images/11messagerie.png) |
| ![Actifs découverts](docs/images/12actifs.png) | ![Prêts et stock](docs/images/16materiel.png) |
| ![E-mails vers tickets](docs/images/27messages.png) | ![Connexion unique](docs/images/28connexion.png) |
| ![Annonces](docs/images/20services.png) | ![Signalements NIS2](docs/images/26nis2.png) |
| ![Marque blanche](docs/images/4marque.png) | ![Échéances](docs/images/5echeances.png) |
| ![Tableau de bord CMDB](docs/images/3cmdb.png) | ![Ticket né d'un e-mail](docs/images/30ticket-email.png) |

</details>

Captures prises sur des données d'exemple ; le réseau découvert est celui, simulé, des tests.

## Ce qui s'ajoute à iTop

**Pour les utilisateurs**

| Module | Ce qu'il fait |
|---|---|
| Nouvelle demande | décrire son besoin, catégorie et réponses proposées pendant la saisie, pièces jointes, suivi ; questions propres à chaque catégorie ; s'installe comme une application sur téléphone |
| E-mails vers tickets | une ou plusieurs boîtes IMAP (Microsoft 365 et Google par OAuth compris) : un message ouvre un ticket, une réponse s'y ajoute, mise en forme, images et pièces jointes suivent ; alias, transferts par un technicien et personnes en copie reconnus ; demandeur et agent prévenus de chaque réponse ; expéditeurs inconnus, usurpés ou automatiques filtrés |
| État des services | pannes et maintenances annoncées sur une page d'état, publique si vous le voulez, et en bandeau sur la page de demande |
| Satisfaction | une question une heure après la résolution, réponse en un geste ; l'agent est prévenu d'une mauvaise note |
| Assistant Teams | mentionné dans une équipe, il cite la FAQ et les pannes connues et prépare la demande |
| Connexion unique | OpenID Connect : Microsoft Entra ID, Google Workspace, Keycloak ; comptes créés et profils donnés selon les groupes |

**Pour le parc**

| Module | Ce qu'il fait |
|---|---|
| Découverte du réseau | trouve seul les sous-réseaux, les VLAN et les équipements, les range dans leur catégorie de la CMDB et les tient à jour |
| Parc logiciel | agents Windows, Linux et macOS ; failles connues (OSV, NVD, liste CISA des failles exploitées) et tickets de correction ; licences achetées, utilisées, manquantes, avec leur coût |
| Matériel | étiquettes QR, fiche ouverte au téléphone, prêts et rappels, stock et seuils, inventaire physique pièce par pièce |
| Supervision | Zabbix, Centreon, Prometheus ou tout outil par webhook : une alerte ouvre un incident, se regroupe, se résout ; silence pendant les maintenances |
| Échéances | licences, contrats, garanties, certificats TLS, domaines : rappels à plusieurs paliers, escalade, demande de renouvellement |

**Pour l'équipe**

| Module | Ce qu'il fait |
|---|---|
| Pilotage | une page d'accueil : délais, charge, échéances et décisions à prendre |
| Automatisation | mot de passe, compte, service à redémarrer, webhook signé : demandé d'un clic, approuvé par la bonne personne, exécuté et tracé |
| Arrivées et départs | un formulaire pour les ressources humaines ; chaque équipe reçoit ses étapes à la bonne date, le matériel à rendre est listé, les accès se ferment |
| Rapports et prévisions | bilan mensuel en PDF envoyé par e-mail, coût par service, délais qui risquent de déborder, volume des semaines à venir |
| Conformité et risques | registre des risques, mesures ISO 27001 et NIS2, preuves datées, déclaration d'applicabilité en PDF, échéances de signalement à 24 h, 72 h et un mois |
| Agents IA | qualifient, affectent, rapprochent et résument les tickets, rédigent réponses et fiches FAQ, repèrent les incidents récurrents, évaluent le risque des changements, répondent d'après vos procédures internes ; autonomie réglable, annulation, journal |
| Notifications et alertes | serveur SMTP testé pas à pas ; alertes composées sans code vers e-mail, application, Teams, Slack, Google Chat ou webhook |
| Annuaire | Active Directory ou LDAP, en LDAPS ou StartTLS : groupes associés aux profils, simulation, synchronisation planifiée |
| Marque blanche | nom, logos, couleurs, police, page de connexion, e-mails et portail ; un profil par nom d'hôte |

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

Sur un serveur Linux, même sans Docker :

```bash
curl -fsSL https://raw.githubusercontent.com/optimiumnexusllc/itil-agentic-manager/main/install.sh \
  | sudo bash -s -- --all --url https://itil.mondomaine.fr --letsencrypt vous@mondomaine.fr
```

Cette commande contrôle le serveur, installe Docker, l'application et le certificat, met en service la découverte du réseau et, à partir de 8 Go de mémoire, l'IA locale. Elle planifie ensuite les sauvegardes et la surveillance, puis vérifie l'ensemble.

Sans nom public, retirer `--letsencrypt` : le certificat sera auto-signé. Sans aucune option (`| sudo bash`), la commande pose quelques questions à la place.
Le mot de passe du compte `admin` est dans `/opt/itil-agentic-manager/.env` ; changez-le après la première connexion.

| Besoin | Moyen |
|---|---|
| Installer sans question | `--config reponses.conf` |
| Arriver avec l'annuaire, la messagerie, les équipes et la marque déjà réglés | `--settings reglages.json` |
| Plusieurs serveurs | Ansible |
| Machine créée chez un hébergeur | cloud-init |
| Serveur sans Internet | `itilctl bundle`, puis `install.sh --offline` |

Détail : [docs/INSTALLATION.md](docs/INSTALLATION.md).

## Exploiter

Depuis `/opt/itil-agentic-manager`, en root :

| Commande | Effet |
|---|---|
| `./itilctl status` / `logs` | état des services, journal |
| `./itilctl check` | contrôle complet : service, certificat, e-mails, sauvegardes, IA, disque |
| `./itilctl schedule on` | sauvegarde chaque nuit et relance d'un service en panne ; `--update` ajoute la mise à jour du dimanche |
| `./itilctl tls letsencrypt <e-mail>` | certificat reconnu, renouvelé seul |
| `./itilctl apply <réglages.json>` | applique des réglages métier depuis un fichier |
| `./itilctl backup` | sauvegarde complète dans `backups/` |
| `./itilctl restore <archive>` | restauration, y compris d'une sauvegarde native d'iTop |
| `./itilctl update` | sauvegarde, nouvelle version, mise à niveau ; `--auto` annule seul une mise à jour en échec |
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
| `tests/` | installation, sauvegarde, restauration, mise à niveau et modules (avec de vrais serveurs LDAP, IMAP et SSH, un vrai modèle d'IA, un réseau simulé de quatre VLAN et les agents installés sous Windows, macOS et Linux), rejoués par la CI |

Ce qui a été rebrandé, ce qui ne l'est pas et pourquoi : [docs/REBRANDING.md](docs/REBRANDING.md).

## Licence

AGPL-3.0, comme l'œuvre d'origine ; voir [LICENSE](LICENSE) et [NOTICE](NOTICE). Si vous modifiez ce logiciel et le rendez accessible par un réseau, vous devez en proposer le code source à ses utilisateurs : le pied de la page de connexion et la fenêtre « À propos » pointent vers ce dépôt.

Ce projet n'est affilié ni à Combodo ni à PeopleCert, titulaire de la marque ITIL.
