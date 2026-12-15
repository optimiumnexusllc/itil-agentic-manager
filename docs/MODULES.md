# Modules

Cinq modules s'ajoutent à iTop. Tout se règle dans l'interface, avec un compte administrateur ; aucun redémarrage n'est nécessaire.

## Marque blanche

Menu Configuration > Marque blanche.

- Nom, société, textes, contact, couleurs, police, arrondis, densité, logos, favicon, page de connexion, portail, e-mails, annonce en haut des pages. L'aperçu suit la saisie ; rien n'est publié avant « Enregistrer ».
- **Profils** : une autre apparence selon le nom d'hôte, par exemple un par client. Ce qu'un profil ne définit pas vient du profil par défaut. Les e-mails utilisent toujours le profil par défaut.
- **Historique** : les vingt dernières versions, retour en un clic. L'export contient les images et se recharge sur une autre instance.
- Le CSS libre est contrôlé : pas d'import ni d'adresse externe. Les SVG contenant du script sont refusés.

La mention « based on iTop » et le lien vers le code source restent sur la page de connexion et dans « À propos » : la licence AGPL l'impose, y compris en marque blanche.

## Échéances

Menu Gestion des services > Échéances. Il faut une messagerie : variables `SMTP_*` et `MAIL_FROM` dans `.env`.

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
3. Associer des groupes à des profils. Les groupes imbriqués sont suivis avec Active Directory. Les profils par défaut ne servent qu'aux utilisateurs qui ne sont dans aucun groupe associé.
4. **Simuler**, relire, puis synchroniser ou planifier.

La synchronisation crée la personne et le compte, met à jour les coordonnées et les profils, et désactive les comptes disparus de l'annuaire, sans jamais supprimer. Si elle devait désactiver plus que la part fixée (20 % par défaut), elle s'arrête sans désactiver personne. Un compte désactivé à la main n'est jamais rouvert, et un compte local du même nom n'est jamais repris.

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
| Vigie | active | prévient d'un délai menacé et d'une vague de tickets semblables |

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
