# Système habillé

Le serveur lui-même peut porter la marque : menu de démarrage, écran d'attente, console, SSH, message d'accueil et invite de commandes. Deux façons de faire :

- **habiller un serveur existant** sous Ubuntu 22.04+ ou Debian 12+ ;
- **construire une image système** prête à démarrer, avec l'application installée au premier démarrage.

| | |
|---|---|
| ![Menu GRUB](images/os-1grub.png) | ![Écran de démarrage](images/os-2demarrage.png) |
| ![Redémarrage](images/os-3redemarrage.png) | ![Phrase de passe d'un disque chiffré](images/os-4disque.png) |
| ![Écran d'accueil de la console](images/os-5console.png) | ![Connexion](images/os-6connexion.png) |

Captures prises en démarrant l'image dans une machine virtuelle ; la dernière met en image le texte reçu par SSH.

## Habiller un serveur

```bash
sudo ./itilctl os on                       # ou ./install.sh --os pendant l'installation
sudo ./itilctl os on --lang en --without boot   # en anglais, sans toucher au démarrage
sudo ./itilctl os status
sudo ./itilctl os off                      # rétablit tout
```

| Élément | Ce qui change |
|---|---|
| GRUB | thème graphique, nom dans le menu, compte à rebours de 5 secondes |
| Démarrage, arrêt, redémarrage, mises à jour | écran animé (Plymouth), progression réelle, saisie de la phrase de passe d'un disque chiffré |
| Console | palette de couleurs, logo, adresse du service, texte agrandi sur les grands écrans |
| SSH | bannière d'accès réservé, version de la distribution masquée |
| Message d'accueil | tableau de bord : état du service et de l'IA, sauvegarde, mémoire, disque, charge ; annonces d'Ubuntu retirées |
| Shell | invite qui passe au rouge après une erreur, commande `itil` avec complétion |
| Identité | nom affiché par `hostnamectl` et `lsb_release -d` |

`itil` affiche le tableau de bord ; `itil backup`, `itil logs`, etc. équivalent à `./itilctl …` depuis n'importe quel répertoire. Une invite que vous avez personnalisée n'est pas remplacée ; `touch ~/.no-itil-prompt` la désactive pour un compte.

### Ce qui protège le serveur

- Aucun fichier de paquet n'est modifié : ils sont déviés (`dpkg-divert`), donc les mises à jour automatiques passent et le retrait rend chaque fichier à l'identique, à jour.
- Le menu GRUB généré est vérifié ; en cas de refus, l'ancien est remis. Même principe pour l'initramfs et la configuration SSH.
- `ID`, `VERSION_ID` et `VERSION_CODENAME` restent ceux de la distribution : apt, Docker et les installateurs s'y fient.
- Le répertoire EFI garde son nom d'origine, que le chargeur signé de Secure Boot attend.
- Une console texte ou série déjà choisie pour GRUB est conservée, et un noyau choisi par son titre le reste.

### Limites

- Avec Secure Boot, GRUB n'accepte pas de police extérieure : le menu garde le fond et les couleurs, avec la police intégrée de GRUB.
- Les entrées « Advanced options » et « UEFI Firmware Settings » viennent de GRUB et restent en anglais si ses traductions ne sont pas installées.
- `sudo -s` garde l'invite de root d'origine ; `sudo -i` prend la nouvelle.
- Les serveurs à systemd-boot ou dracut gardent leur démarrage ; le reste est habillé.

## Construire une image système

Sur Ubuntu ou Debian, avec 15 Go libres :

```bash
sudo apt-get install debootstrap parted e2fsprogs dosfstools mtools rsync qemu-utils git
sudo os/image/build.sh --out itil.qcow2                      # KVM, Proxmox, OpenStack
sudo os/image/build.sh --out itil.vmdk --ssh-key ~/.ssh/id_ed25519.pub   # VMware, VirtualBox
sudo os/image/build.sh --out itil.img --hardware             # machine physique, à copier sur le disque
```

L'image pèse environ 750 Mo. Elle démarre en BIOS et en UEFI, Secure Boot compris. Prévoir 4 Go de mémoire, 8 avec l'IA.

Au premier démarrage, chaque machine :

1. étend son disque, crée ses clés SSH et son identifiant ;
2. tire au sort le mot de passe du compte `itil` et l'affiche **sur sa console**, jusqu'à ce qu'il soit changé. Aucun mot de passe n'est commun à deux machines ;
3. télécharge et installe l'application, à l'adresse `https://<son adresse IP>`. Suivi : `journalctl -fu itil-firstboot`. Si `/etc/itil-install.conf` est présent (déposé par cloud-init par exemple), ses réponses sont suivies : voir [INSTALLATION.md](INSTALLATION.md).

Le mot de passe du compte `admin` de l'application est dans `/opt/itil-agentic-manager/.env`. Pour un vrai nom de domaine, modifier `PUBLIC_URL` dans ce fichier, puis `itil restart`.

Le clavier est en AZERTY par défaut en français (`--keyboard us` pour changer). `--system-only` produit l'image sans installer l'application.

**Redistribution.** Aucune image n'est publiée ici : Ubuntu est une marque de Canonical, dont les règles encadrent la diffusion de versions modifiées. Construire une image pour vos propres serveurs ne pose pas cette question ; avant d'en distribuer une à des tiers, vérifiez ces règles.

## Changer les visuels

`python3 branding/make_os.py` régénère tout à partir de `branding/brand.json` : fond et polices GRUB, images de l'écran de démarrage, logo et palette de la console.
