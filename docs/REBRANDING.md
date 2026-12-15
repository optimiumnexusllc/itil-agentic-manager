# Rebranding

`app/` est générée : `tools/rebrand/rebrand.php` transforme une archive iTop officielle. Le premier commit du dépôt contient iTop 3.3.0-1 intact, ce qui rend chaque modification vérifiable avec `git diff`.

## Ce qui change

- Le nom, dans toutes les langues : interface, portail, assistant d'installation, e-mails, exports, messages d'erreur et outils en ligne de commande.
- Les images : logos, favicon, icônes de classes et de modules, avatars, illustrations, fonds du portail (plus de 300 fichiers, générés par les scripts de `branding/`).
- La couleur principale et la police (console, portail, connexion, assistant), lues dans des variables CSS que la marque blanche modifie sans recompilation.
- Cinq modules ajoutés depuis `suite/modules/`, et `suite/app/` qui porte la marque au moment de l'exécution.
- Les liens d'aide, qui mènent à ce dépôt. Quelques liens techniques profonds gardent le wiki iTop, seule documentation existante sur ces sujets.
- Le connecteur iTop Hub est retiré : il transmet des informations d'instance à Combodo et propose ses services.

## Ce qui reste « iTop », et pourquoi

| Élément | Raison |
|---|---|
| En-têtes de copyright, licences, mention dans « À propos » et sur la page de connexion | obligation de l'AGPL |
| Classes, espaces de noms, modules `itop-*`, constantes `ITOP_*`, balises XML, `config-itop.php` | les extensions, l'API REST et les mises à niveau en dépendent |
| Noms des fichiers d'images (`itop-logo.png`…) | référencés par des extensions ; leur contenu est remplacé |
| Identifiants des en-têtes d'e-mail | la collecte d'e-mails s'en sert pour rattacher une réponse à son ticket |
| Type d'application distante « iTop » (webhooks) | désigne le produit tiers appelé |

## Changer le nom ou les couleurs

Pour une instance, la page Marque blanche suffit. Pour changer la marque par défaut du dépôt, modifier `branding/brand.json`, puis :

```bash
python3 branding/make_logos.py                      # fonttools, brotli, Pillow et rsvg-convert
python3 branding/make_os.py                         # menu GRUB, écran de démarrage, console
python3 branding/make_images.py                     # icônes, avatars et illustrations aux nouvelles couleurs
tools/rebrand/reset-app.sh iTop-3_3_0-1-21956.zip   # reconstruit app/
php tools/rebrand/verify.php app                    # aucune mention oubliée, manifeste exact
```

## Passer à une nouvelle version d'iTop

Lancer `reset-app.sh` avec la nouvelle archive. Si un texte visé a changé en amont, le moteur s'arrête et indique lequel : adapter le correctif, puis relancer. Mettre à jour la version dans `brand.json` et `NOTICE`, et lancer `tests/e2e.sh`.

`app/` étant remplacée, toute modification doit passer par le moteur de rebranding, par `suite/` ou par une extension.
