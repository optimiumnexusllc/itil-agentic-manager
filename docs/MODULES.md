# Modules

Dix-huit modules s'ajoutent à iTop. Tout se règle dans l'interface, avec un compte administrateur ; aucun redémarrage n'est nécessaire.

## Découverte du réseau

```bash
./itilctl discovery on     # démarre le collecteur sur ce serveur
./itilctl discovery logs   # ce qu'il fait
./itilctl discovery off
```

Menu Gestion des configurations > Découverte du réseau.

Un **collecteur** tourne à côté de l'application. Il part de son propre réseau et de sa passerelle, lit par SNMP les sous-réseaux, VLAN et voisins (LLDP, CDP) de chaque routeur ou commutateur, et suit ces voisins de proche en proche. Les sous-réseaux privés trouvés sont balayés, puis rebalayés chaque jour.

**Il faut au moins un identifiant SNMP en lecture** (v2c ou v3, onglet Identifiants) pour aller au-delà du réseau du collecteur : c'est ce que les équipements acceptent de dire qui fait trouver le reste. Sans identifiant, seul le réseau du serveur est balayé, et une partie des machines reste à classer. Un compte SSH facultatif complète l'inventaire des serveurs Linux ; il n'est présenté qu'aux plages que vous indiquez, et plus du tout à un serveur dont la clé a changé tant que vous ne l'avez pas acceptée. Préférez une clé à un mot de passe : au tout premier contact, rien ne prouve encore l'identité du serveur.

| Ce qui est trouvé | Où cela va |
|---|---|
| Commutateurs, routeurs, pare-feu, points d'accès | Équipement réseau, avec marque, modèle, série et interfaces |
| Serveurs, hyperviseurs et leurs machines virtuelles | Serveur, Hyperviseur, Machine virtuelle, reliés entre eux |
| Postes Windows et portables | PC, avec la version du système |
| Imprimantes, téléphones IP, NAS, baies, caméras, onduleurs | leur classe respective |
| Sous-réseaux et VLAN | Sous-réseau et VLAN, reliés entre eux et aux ports |
| Port de commutateur de chaque machine | lien « connecté à », repris sur la carte |

- Chaque actif porte une **confiance** et ses indices. Au-dessus du seuil (70 %), il entre seul dans la CMDB ; en dessous, il attend dans l'onglet Actifs, où on l'intègre, le relie à une fiche existante ou l'ignore.
- Une fiche existante est reconnue par son numéro de série, son adresse matérielle ou son nom, puis **complétée : une valeur saisie par une personne n'est jamais remplacée**.
- Une machine qui disparaît est signalée après trente jours, jamais effacée.
- Les adresses publiques et les plages plus grandes que /22 attendent votre accord. Les plages exclues (automates, matériel médical) ne sont jamais sondées.
- Un autre site : « Ajouter un site distant » donne la commande à lancer là-bas. Le collecteur appelle l'application ; rien n'est à ouvrir vers le site. Il ne reçoit que les identifiants qui lui sont attribués.
- Avec un annuaire configuré, les ordinateurs et les sous-réseaux d'Active Directory peuvent aussi être lus.

Le balayage se limite à des pings, des connexions TCP sur 35 ports courants, des lectures SNMP et, si vous l'avez permis, des commandes SSH de consultation. Prévenez l'équipe sécurité : une sonde d'intrusion peut le remarquer.

Limites : IPv4 seulement ; un poste Windows éteint pendant le balayage n'est vu qu'au suivant ; l'inventaire des logiciels installés n'est pas relevé. Essayé en intégration continue sur un réseau simulé (routage, SNMP v2c et v3, SSH réels ; Windows, ESXi et téléphone imités), pas encore sur du matériel de chaque constructeur.

## Nouvelle demande

Pour les utilisateurs du portail, « Nouvelle demande » ouvre cette page. Pour les agents : menu Gestion des demandes > Nouvelle demande, pour soi ou pour quelqu'un d'autre.

La personne écrit son besoin. Pendant la saisie viennent la catégorie probable, les réponses de la FAQ et, s'il y en a une, sa demande semblable déjà ouverte. Elle dit qui est concerné et si elle peut travailler : l'impact et l'urgence en sont déduits. Elle joint des fichiers, choisit l'équipement qui lui est rattaché, puis suit l'avancement. Une panne devient un incident, le reste une demande.

- **Catalogue vide** : un bouton en crée un de départ, douze catégories en cinq services.
- **Organisation sans service** : ses membres peuvent écrire mais ne voient aucune catégorie ; la page le signale à l'administrateur et propose de leur ouvrir le catalogue.
- **Questions** : menu Gestion des demandes > Questions des formulaires. Texte, choix, date, nombre ou oui/non, obligatoires ou non, par sous-catégorie.

Pour que chaque employé puisse ouvrir une demande, reliez l'annuaire avec « Portal user » parmi les profils par défaut : son compte est créé à la synchronisation ou à sa première connexion.

## Notifications et alertes

Menu Configuration > Notifications et alertes.

**Messagerie** : serveur, SMTPS (465), STARTTLS (587) ou sans chiffrement, compte, expéditeur. Des préréglages existent pour Microsoft 365, Gmail et d'autres. « Tester » montre chaque étape et la réponse du serveur. Les variables `SMTP_*` et `MAIL_*` de `.env` ne l'emportent sur la page que lorsqu'elles changent. Les comptes qui exigent OAuth 2.0 se règlent dans le module natif « Connexion OAuth 2.0 ».

**Alertes** : un bouton installe l'essentiel (accusé de réception, affectation, résolution, réponse du demandeur, délai bientôt dépassé). Pour composer la vôtre :

1. *Quand* : création, changement d'état, modification, réponse du demandeur, seuil d'un délai d'engagement, ou « ne bouge plus depuis » avec rappels et heures ouvrées.
2. *Si* : des conditions sur les champs, toutes ou au moins une.
3. *Par quel moyen* : e-mail, notification dans l'application, Microsoft Teams, Slack, Google Chat, webhook JSON.
4. *À qui* : demandeur, agent, équipe, responsables, contacts liés, personnes précises.

L'aperçu montre le message et les destinataires réels sur le dernier ticket qui remplit les conditions. Les alertes deviennent des déclencheurs et des actions natifs d'iTop : ceux que vous aviez déjà restent en service et sont listés à part.

**Envois** : ce qui est parti, à qui, et les échecs à reprendre.

## Marque blanche

Menu Configuration > Marque blanche.

- Nom, société, textes, contact, couleurs, police, arrondis, densité, logos, favicon, page de connexion, portail, e-mails, annonce en haut des pages. L'aperçu suit la saisie ; rien n'est publié avant « Enregistrer ».
- **Profils** : une autre apparence selon le nom d'hôte, par exemple un par client. Ce qu'un profil ne définit pas vient du profil par défaut. Les e-mails utilisent toujours le profil par défaut.
- **Historique** : les vingt dernières versions, retour en un clic. L'export contient les images et se recharge sur une autre instance.
- Le CSS libre est contrôlé : pas d'import ni d'adresse externe. Les SVG contenant du script sont refusés.

La mention « based on iTop » et le lien vers le code source restent sur la page de connexion et dans « À propos » : la licence AGPL l'impose, y compris en marque blanche.

## Échéances

Menu Gestion des services > Échéances. Il faut une messagerie : menu Configuration > Notifications et alertes, onglet Messagerie.

Neuf règles sont prêtes : licences, contrats clients et fournisseurs, garanties, fins de support (matériel, systèmes, logiciels), jetons d'accès, échéances suivies. Une règle est une requête OQL, un champ de date et :

- des paliers en jours (`90,60,30,15,7,1,0`), puis des relances après la date ;
- des destinataires : contacts liés à l'objet, requête de contacts, adresses fixes, escalade à l'approche du terme ;
- un e-mail par élément ou un récapitulatif par personne ;
- au besoin, une demande de renouvellement créée à *n* jours.

Les **échéances suivies** couvrent ce qui n'est pas dans la CMDB : domaines, assurances, abonnements. Pour un certificat, indiquer `serveur:port` : la date est relevée chaque jour sur le serveur.

« Je m'en occupe » arrête les rappels pour cette date ; si la date change, le suivi reprend. Un élément sans destinataire est signalé dans l'onglet Règles et envoyé à l'adresse de secours. Un envoi en échec est retenté.

## Annuaire LDAP / Active Directory

Menu Configuration > Annuaire LDAP / AD.

1. Choisir le type d'annuaire, l'adresse, la sécurité (LDAPS conseillé) et un compte de lecture.
2. **Tester** : réseau, chiffrement et compte, utilisateurs, groupes. La première étape en échec est expliquée. Avec une autorité de certification interne, coller son certificat PEM plutôt que de désactiver la vérification.
3. Associer des groupes à des profils, et « Portal user » comme profil par défaut pour que chacun puisse ouvrir une demande. Les groupes imbriqués sont suivis avec Active Directory. Les profils par défaut ne servent qu'aux utilisateurs qui ne sont dans aucun groupe associé.
4. **Simuler**, relire, puis synchroniser ou planifier.

La synchronisation crée la personne et le compte, met à jour les coordonnées et les profils, et désactive les comptes disparus de l'annuaire, sans jamais supprimer. Si elle devait désactiver plus que la part fixée (20 % par défaut), elle s'arrête sans désactiver personne. Un compte désactivé à la main n'est jamais rouvert, et un compte local du même nom n'est jamais repris.

Avec « Créer le compte à la première connexion » (actif par défaut), une personne de l'annuaire qui n'a pas encore de compte l'obtient en se connectant, une fois son mot de passe vérifié par l'annuaire.

Les mots de passe ne sont pas copiés : chaque connexion est vérifiée par l'annuaire. Un compte local (`admin` par exemple) reste utilisable si l'annuaire est injoignable.
Plusieurs annuaires aux réglages TLS différents sont synchronisés dans des lancements successifs du planificateur, à quelques minutes d'écart.

## Agents IA

```bash
./itilctl ai on              # télécharge qwen3:4b et met les agents en service
./itilctl ai on qwen2.5:14b  # autre modèle de la bibliothèque Ollama
./itilctl ai off
```

Menu Gestion des services > Agents IA. Le moteur (Ollama) tourne dans un conteneur voisin sans port publié : le contenu des tickets ne quitte pas le serveur. Sans carte graphique, compter de quinze secondes à quelques minutes par ticket ; le traitement se fait en arrière-plan.

| Agent | Au départ | Action |
|---|---|---|
| Qualification | autonome | service, sous-catégorie, impact, urgence |
| Affectation | autonome | équipe selon le service et l'historique, puis membre le moins chargé |
| Doublons | autonome | rattache au ticket d'origine ; entre deux demandeurs différents, propose seulement |
| Résumé | autonome | résume les longs échanges ; n'écrit rien dans le ticket |
| Réponse au demandeur | propose | rédige à partir de la FAQ et des tickets résolus de la même organisation ; sans source, se tait |
| Base de connaissances | propose | rédige une fiche FAQ après une résolution nouvelle |
| Incidents récurrents | propose | après cinq incidents semblables en trois mois, sur des jours différents, rédige la fiche de problème et y rattache les incidents ; la cause reste à chercher |
| Risque des changements | autonome | note chaque changement d'après la CMDB : équipements critiques, portée, retour arrière, simultanéité, incidents survenus après les changements précédents ; le modèle n'ajoute que des points à vérifier et n'écrit rien dans le changement |
| Vigie | active | prévient d'un délai menacé et d'une vague de tickets semblables |

- L'onglet Question répond d'après la FAQ, les erreurs connues, les tickets et les **documents publiés de la CMDB** (PDF, Word, Excel, PowerPoint, OpenDocument, texte, note), passage à l'appui. Passer un document au statut Publié suffit ; il est relu toutes les demi-heures. Un PDF numérisé, sans texte, n'est pas lu. Chacun n'obtient que ce qu'il a le droit d'ouvrir.
- La confiance n'est pas celle que le modèle s'attribue : elle mesure l'accord entre trois avis (qualification, affectation), la ressemblance des textes (doublons) ou la part des termes issus des sources (réponses, fiches).
- Chaque agent est **arrêté**, **propose** ou est **autonome** au-dessus d'un seuil de confiance. « Tout arrêter » agit aussitôt.
- Les propositions se valident sur la page ou dans l'onglet Assistant IA du ticket. Chaque décision est journalisée avec son motif ; qualification, doublon et fiche FAQ s'annulent en un clic.
- Un agent trop souvent annulé, ou qui atteint son plafond quotidien, ne fait plus que proposer.
- Seuls les tickets créés après la mise en service sont traités. Un service choisi par une personne n'est jamais remplacé.
- Le texte d'un ticket est traité comme une donnée : le modèle ne peut que choisir dans une liste fermée ou rédiger un texte, sans outil ni accès.

Le modèle par défaut, `qwen3:4b`, demande 8 Go de mémoire. Essai de la CI, quatre tickets à catégorie connue, sur quatre cœurs sans carte graphique :

| Modèle | Catégories justes | Durée pour les quatre tickets |
|---|---|---|
| `qwen2.5:1.5b` | 3 sur 4, le dernier laissé à une personne | 29 s |
| `qwen3:4b` | 4 sur 4 | 66 à 157 s selon la machine |
| `qwen2.5:7b` | 4 sur 4 | 125 s |

C'est un échantillon minuscule : il écarte un modèle trop faible, il ne garantit pas le résultat sur vos tickets. Les trois ajoutent parfois à une réponse des phrases absentes des sources. Avant de passer les réponses au demandeur en autonomie, suivez quelques semaines ce qu'il propose.

Pour utiliser un autre moteur (Ollama sur une machine avec carte graphique, ou service compatible OpenAI), changer l'adresse dans l'onglet Moteur. Avec un service hébergé, le contenu des tickets quitte votre serveur.

## E-mails vers tickets

Menu Configuration > E-mails vers tickets. Une boîte IMAP est relevée chaque minute ; un message devient un ticket, une réponse s'ajoute au bon ticket, les pièces jointes suivent. La mise en forme et les images restent à leur place ; scripts, styles et images distantes sont retirés.

**Qui est le demandeur.** L'adresse de l'expéditeur désigne une personne, dans cet ordre :

1. son adresse principale, puis ses « autres adresses » : elles se saisissent sur la fiche de la personne, et la synchronisation avec l'annuaire y ajoute les alias Exchange ;
2. si l'adresse est inconnue et acceptée, une nouvelle personne, dans l'organisation de son domaine (règle `client.fr = Client SA`) ou dans celle de la boîte ;
3. une personne désactivée, ou une adresse revendiquée par deux personnes : refus.

Une fiche créée ainsi n'a pas de compte. À la première connexion par l'annuaire ou la connexion unique, le compte est relié à la fiche de même adresse. Si la personne était connue sous une autre adresse, l'onglet Messages propose « Rattacher l'adresse » : ses tickets sont repris et la fiche en double est désactivée.

**Transfert par un technicien.** Le ticket est au nom de l'auteur d'origine, et le mot du technicien va dans le journal privé. Il faut un compte qui ouvre la console, une adresse garantie et un message transféré, dans le corps ou en pièce jointe. Outlook omet parfois l'adresse de l'auteur : le technicien reste alors demandeur. Transférer en pièce jointe évite ce cas.

**Personnes en copie.** Celles qui sont connues, ou d'un domaine accepté, deviennent des contacts du ticket : elles peuvent y répondre, mais pas y inviter d'autres personnes.

**Qui est prévenu.** Trois alertes ferment la boucle : accusé de réception, réponse du demandeur signalée à l'agent, réponse de l'agent envoyée au demandeur et aux personnes en copie. « L'essentiel en un clic », dans Notifications et alertes, les met en service. L'expéditeur des notifications doit être l'adresse d'une boîte relevée. La page signale ce qui manque.

**Avis à l'expéditeur.** Adresse refusée, message de plus de 40 Mo, fichier écarté ou erreur : il reçoit une explication, une fois par jour au plus, et jamais à une adresse que le serveur ne garantit pas. Si son domaine n'a pas de politique DMARC, il peut donc ne rien recevoir ; le journal dit s'il a été prévenu.

**Règles de prudence**

- Écrire dans un ticket existant est réservé au demandeur, à l'agent, à l'équipe et aux contacts liés. Connaître la référence ne suffit pas.
- Expéditeur inconnu : refusé, accepté selon le domaine, ou créé. Les réponses d'absence, listes et robots sont ignorés ; au-delà de douze messages par heure, l'expéditeur attend.
- Avec l'option DMARC, une adresse usurpée est refusée, et une adresse que le serveur n'a pas vérifiée ne peut pas écrire dans le ticket d'une autre personne. Désactivez-la si votre domaine n'a pas de politique DMARC et que vos agents répondent par e-mail.
- Un message n'est traité qu'une fois, même s'il échoue ; l'onglet Journal dit pourquoi.

**Microsoft 365.** Dans Entra, inscrire une application, lui donner l'autorisation d'application `IMAP.AccessAsApp` (API « Office 365 Exchange Online ») avec le consentement de l'administrateur, créer un secret. Puis dans Exchange Online PowerShell, avec l'identifiant d'objet de l'*application d'entreprise* :

```powershell
New-ServicePrincipal -AppId <id application> -ObjectId <id objet>
Add-MailboxPermission -Identity support@exemple.fr -User <id objet> -AccessRights FullAccess
```

Serveur `outlook.office365.com`, port 993, mode Microsoft, identifiant de l'annuaire, de l'application et secret.

**Google Workspace.** Créer un compte de service avec une clé JSON, lui accorder la délégation au niveau du domaine pour la portée `https://mail.google.com/`, puis coller la clé. Serveur `imap.gmail.com`, port 993.

## Supervision

Menu Gestion des incidents > Supervision. Chaque source reçoit une adresse et un jeton, montré une seule fois, avec la configuration à copier dans l'outil (type de média Zabbix, commande Centreon ou Nagios, `receiver` Alertmanager, ou JSON libre).

L'équipement est reconnu par son adresse puis par son nom, dans l'organisation de la source et ses filiales. Les alertes d'un même équipement rejoignent le même incident ; au-delà de quinze incidents en dix minutes, c'est une panne générale et les suivantes s'y regroupent. Une alerte pendant un changement planifié n'ouvre rien. Au retour à la normale, l'incident se résout, sauf si un agent l'a pris en main.

## Parc logiciel

Menu Gestion des configurations > Parc logiciel. Créer une clé d'installation, puis lancer la commande affichée sur les machines, à la main, par GPO, Intune, Ansible ou tout outil de déploiement. L'agent est un script lisible ; il relève une fois par jour le matériel, le système et les logiciels, n'ouvre aucun port et n'exécute aucun ordre.

- **Clé d'installation** : elle sert à inscrire des machines, gardez-la comme un mot de passe. Qui la détient peut inscrire une machine à l'identité d'une autre.
- **Failles** : versions comparées chaque jour à OSV (Linux) et NVD (Windows, macOS), avec la liste CISA des failles exploitées. Seules les failles ayant une version corrigée comptent. Le serveur doit joindre `api.osv.dev`, `services.nvd.nist.gov` et `www.cisa.gov` ; sans clé NVD, gratuite, la vérification est lente.
- **Tickets** : un par logiciel à mettre à jour, ou par distribution Linux, résolu quand le relevé le confirme.
- **Licences** : nombre acheté et prix ; le nombre utilisé est compté sur les machines. Un abonnement compté par personne reste à vérifier chez l'éditeur.

## Matériel

Menu Gestion des configurations > Matériel. Les étiquettes QR s'impriment depuis le navigateur ; un téléphone connecté ouvre la fiche, prête, rend ou pointe l'équipement. L'inventaire physique compare ce qui est vu à ce que la CMDB attend dans un lieu : manquant, déplacé, en trop.

## Connexion unique

Menu Configuration > Connexion unique. OpenID Connect, code d'autorisation et PKCE. L'adresse de retour à déclarer chez le fournisseur est affichée sur la page.

| Fournisseur | Émetteur |
|---|---|
| Microsoft Entra ID | `https://login.microsoftonline.com/<id annuaire>/v2.0` ; `common` et `organizations` sont refusés, car un autre annuaire pourrait s'y faire passer pour vous |
| Google Workspace | `https://accounts.google.com`, avec vos domaines |
| Keycloak | `https://<serveur>/realms/<royaume>` |

Entra transmet les groupes par leur identifiant d'objet. Un compte à mot de passe local garde son mot de passe, sauf réglage contraire. Une personne sortie de tous les groupes associés n'entre plus. Le double facteur se règle chez le fournisseur. SAML n'est pas pris en charge.

## Automatisation

Menu Gestion des demandes > Automatisation. Un administrateur prépare l'action ; les autres la demandent d'un clic.

| Action | Ce qu'il faut |
|---|---|
| Réinitialiser un mot de passe | annuaire en LDAPS ou StartTLS et compte autorisé à le changer ; le mot de passe provisoire se lit une seule fois |
| Déverrouiller, désactiver, réactiver un compte | Active Directory |
| Commande SSH | une machine dont la clé a été acceptée ; chaque paramètre est transmis comme un seul argument |
| Webhook signé | Rundeck, AWX, n8n, Power Automate… ; en-tête `X-Signature: sha256=…` |

Approbation par une équipe ou par le responsable de la personne ; jamais par le demandeur. Les comptes d'administration du domaine et de l'application sont refusés. Une demande sans réponse expire en sept jours.

## Arrivées et départs

Menu Gestion des demandes > Arrivées et départs. Onglet Étapes : choisir l'équipe des ressources humaines, dont les membres verront la page même depuis le portail, puis relire les étapes, leur équipe et leur date. Le départ ajoute seul le matériel relié à la personne et, le lendemain, ferme son accès à l'application. Seul un administrateur peut lancer le départ d'un administrateur.

## État des services, satisfaction, Teams

Menu Gestion des demandes > État des services et > Satisfaction.

- La page d'état est réservée aux comptes ; l'option « visible sans compte » ne montre que les annonces faites à tout le monde.
- La question de satisfaction part une heure après la résolution, au plus une fois par semaine et par personne. Seuls les tickets résolus après l'activation comptent.
- L'assistant Teams est un *webhook sortant* d'équipe : l'application doit être joignable depuis Internet en HTTPS. Il ne montre aucun ticket.

**Téléphone.** Ouvrir l'application dans le navigateur du téléphone puis « Ajouter à l'écran d'accueil ». Ce n'est pas une application des magasins Apple ou Google.

## Rapports et prévisions

Menu Gestion des demandes > Rapports et prévisions. Le bilan du mois se lit à l'écran, se télécharge en PDF ou part par e-mail au jour choisi, pour une organisation ou toutes.

- **Coût par service** : temps moyen par ticket × taux horaire, plus la part mensuelle des contrats de fournisseurs reliés au service. C'est une estimation ; les contrats au montant illisible sont listés.
- **Délais menacés** : part des tickets comparables qui, encore ouverts au même âge, ont dépassé le délai. Il faut au moins dix cas.
- **Volume** : prolonge les douze dernières semaines, sans connaître vos congés.

## Conformité et risques

Menu Gestion des demandes > Conformité et risques, pour les administrateurs et l'équipe choisie.

- **Risques** : vraisemblance et impact de 1 à 5, avant et après le plan ; un risque accepté a un responsable.
- **Mesures** : les 93 de l'annexe A d'ISO/IEC 27001:2022 et celles de l'article 21 de la directive NIS2, avec état, justification, preuves et déclaration d'applicabilité en PDF. Les libellés sont les nôtres ; le texte de la norme s'achète auprès de l'ISO.
- **Relevés** : ce que l'application constate (inventaire, failles, changements, sauvegardes…) est conservé chaque mois comme preuve datée. Un chiffre ne dit pas qu'une mesure est conforme.
- **Signalements NIS2** : rappels avant 24 heures, 72 heures et un mois. L'envoi à l'autorité reste à faire par vous, selon la loi de votre pays.
