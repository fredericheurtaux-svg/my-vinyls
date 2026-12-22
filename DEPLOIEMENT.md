# Déploiement sur Infomaniak (mutualisé)

Aucune base de données, aucun service tiers, aucun processus permanent : un
simple hébergement PHP suffit. Le site professionnel déjà hébergé n'est pas
concerné — cette application vit dans son propre répertoire et ne consomme que
PHP.

## 1. Prérequis sur l'hébergement

Dans le manager Infomaniak → *Hébergement* → *Site* → *PHP* :

- **version PHP 8.2 ou plus récente** ;
- extensions actives (panneau *Extensions*) : `gd`, `curl`, `json`, `mbstring`,
  `fileinfo`, `session`, `exif`, `intl`, `zip` ;
- `zip` et `intl` sont facultatifs mais recommandés (sauvegarde en un fichier,
  accents).

`imagick` n'est pas nécessaire. Si `gd` manquait, l'application refuserait les
images avec un message explicite plutôt que d'échouer silencieusement.

## 2. Structure à téléverser

Infomaniak impose `index.php` à la racine du site : la **racine web est donc la
racine du projet**, et tout le code privé se trouve *sous* elle.

```
<racine du site>/        ← racine web
├── index.php            ← contrôleur frontal
├── .htaccess            ← indispensable : protège tout le reste
├── assets/              ← CSS et JavaScript (seuls fichiers publics avec index.php)
├── app/                 ← code PHP
├── config/
│   ├── config.example.php
│   └── config.php       ← configuration réelle, à créer sur le serveur
├── bin/                 ← outils en ligne de commande
├── deploy/              ← modèle .user.ini
└── var/                 ← données, photos, journaux (créé au besoin)
```

**Ne pas téléverser** : `var/`, `config/config.php`, `.git`.

## 3. Protection des dossiers privés

Faute de pouvoir placer la racine web sur un sous-dossier, le `.htaccess` racine
est la **seule** barrière HTTP devant `app/`, `config/`, `var/`, `bin/`,
`deploy/` et `.git`. Il est fourni avec le projet et fait déjà tout :

- `Options -Indexes` : plus de listage de répertoire ;
- refus (`403`) de `app/`, `config/`, `var/`, `data/`, `storage/`, `backup*/`,
  `bin/`, `deploy/`, `src/`, `test*/`, `scripts/`, `vendor/`, `node_modules/` et
  `.git` ;
- refus des fichiers cachés et des extensions sensibles : `json`, `log`, `zip`,
  `tar`, `gz`, `sqlite`, `db`, `sql`, `ini`, `sh`, `bak`, `old`, `orig`, `lock`,
  `dist`, `example`, `md` ;
- seuls `assets/` et `index.php` sont servis, le reste passe par le contrôleur
  frontal.

Chaque dossier privé contient en plus son propre `.htaccess` (`Require all
denied`) : défense en profondeur si la configuration Apache du parent changeait.
Vérifier que ces fichiers cachés ont bien été téléversés (`ls -a` en SFTP) : sans
`.htaccess`, `config/config.php` et `var/data/collection.json` seraient
téléchargeables.

Contrôles à faire une fois en ligne — chacun doit répondre **403** ou **404**,
jamais le contenu du fichier :

- `https://exemple.ch/config/config.php`
- `https://exemple.ch/config/config.example.php`
- `https://exemple.ch/app/Api.php`
- `https://exemple.ch/var/data/collection.json`
- `https://exemple.ch/var/logs/app.log`
- `https://exemple.ch/bin/serve.sh`

Un `500 Internal Server Error` sur tout le site signale que l'hébergement
refuse une directive (`Options` ou `Header`) : contacter le support Infomaniak
ou retirer la ligne concernée du `.htaccess` racine, les refus d'accès restant
assurés par les `.htaccess` de chaque dossier.

## 4. Téléversement par SFTP

Les identifiants SFTP sont dans le manager Infomaniak (*Hébergement* → *Accès
FTP/SFTP*). Exemple avec `lftp` (installable par `brew install lftp`), à adapter :

```bash
export SITE='exemple.ch'
export USER='moncompte'
export PASS='mon-mot-de-passe-sftp'
export REMOTE='/'          # ou '/sites/exemple.ch' selon le compte

lftp -u "$USER","$PASS" "$SITE" <<'EOF'
set sftp:auto-confirm yes
set mirror:use-pget-n 4
lcd "/chemin/vers/06. Vinyle"
mirror -R --verbose \
  --exclude-glob .git \
  --exclude-glob "var/**" \
  --exclude-glob "config/config.php" \
  . "$REMOTE"
bye
EOF
```

`var/` est exclu : il doit rester intact d'un déploiement à l'autre (données et
photos de la collection). `config/config.php` est exclu aussi : la configuration
du serveur (clé API, mot de passe) est créée une seule fois, à la main.

Contrôler juste après le premier envoi que les `.htaccess` sont bien là (ce sont
eux qui protègent le site) :

```bash
lftp -u "$USER","$PASS" "$SITE" -e "ls -a $REMOTE; ls -a $REMOTE/config; bye"
```

`var/` étant exclu du miroir, `var/.htaccess` n'est pas téléversé : aucune
importance, le `.htaccess` racine refuse déjà tout le dossier `var/`.

Première mise en place seulement, créer la configuration distante :

```bash
cp config/config.example.php /tmp/config.php
# éditer : base_path, ai.deepseek.api_key, auth.password_hash
lftp -u "$USER","$PASS" "$SITE" -e "mkdir -p $REMOTE/config; put /tmp/config.php -o $REMOTE/config/config.php; bye"
```

Le hash du mot de passe se génère en local :

```bash
php bin/password.php "mon mot de passe de production"
```

### MusicBrainz

La recherche de discographie ne demande **aucune clé**. Un seul réglage doit
être personnalisé dans `config/config.php`, car MusicBrainz exige un
`User-Agent` identifiant l'application :

```php
'musicbrainz' => [
    'base_url'      => 'https://musicbrainz.org/ws/2',
    'user_agent'    => 'MesVinyles/1.0 (https://exemple.ch)',
    'timeout_ms'    => 15000,
    'min_interval_ms' => 1100,   // 1 requête/seconde, imposé par MusicBrainz
    'cache_ttl'     => 2592000,  // 30 jours
],
```

Un `User-Agent` générique ou absent peut être bloqué (403). Aucun quota n'est à
surveiller côté facturation : le service est gratuit.

## 5. Dossiers inscriptibles

L'application crée elle-même `var/data`, `var/data/imports`, `var/data/backups`,
`var/media/*`, `var/logs` et `var/tmp`. Si les droits ne le permettent pas :

```bash
lftp -u "$USER","$PASS" "$SITE" -e "chmod -R 775 $REMOTE/var; bye"
```

Le reste du code peut rester en lecture seule (`644` pour les fichiers,
`755` pour les dossiers).

## 6. Limites PHP de l'hébergement

Un hébergement mutualisé bride l'upload et le temps d'exécution. L'application
traite **une seule photo par requête**, ce qui la rend compatible avec des
limites basses ; il faut néanmoins de la place pour une photo de téléphone
moderne. Copier `deploy/user.ini` en `.user.ini` à la racine du site :

```ini
upload_max_filesize = 16M
post_max_size = 20M
memory_limit = 256M
max_execution_time = 120
max_input_time = 120
```

`.user.ini` est relu par PHP toutes les 5 minutes : patienter après l'envoi. Si
l'hébergement ignore `.user.ini`, ajuster ces valeurs dans le manager
Infomaniak (*Site* → *PHP* → *Paramètres avancés*).

Les limites applicatives restent plus basses que celles de PHP et sont définies
dans `config/config.php` (`upload.max_bytes`, `max_files`, `max_pixels`). Ne pas
les augmenter sans raison : une photo de 3,5 Mo est compressée à ~100 Ko avant
envoi.

## 7. Sous-dossier

Si l'application n'occupe pas la racine du domaine (par exemple
`https://exemple.ch/vinyles`), renseigner :

```php
'app' => ['base_path' => '/vinyles'],
```

Tous les liens, redirections et URL d'images en tiennent compte.

## 8. Vérifications après déploiement

1. `https://exemple.ch/` affiche l'écran de connexion.
2. Se connecter, la collection (vide) s'affiche.
3. *Ajouter des vinyles* → une photo → l'album est identifié et son coût
   apparaît dans le bloc **Diagnostic**.
4. `https://exemple.ch/api/export.csv` renvoie un refus tant qu'on n'est pas
   connecté (avec la session, il renvoie le CSV).
5. Les six URL privées de la section 3 répondent 403 ou 404.
6. Recharger la page : la collection est toujours là (écriture JSON effective).
7. Menu burger → *Valoriser la sélection* : disponible seulement après avoir
   sélectionné des albums ; le traitement demande confirmation et enregistre les
   fourchettes au fil de l'eau.
8. Modifier un vinyle → bouton loupe à côté du champ **Album** : la discographie
   de l'artiste doit s'afficher. Si elle reste sur « Chargement de la
   discographie… » ou affiche une erreur, vérifier le `User-Agent` MusicBrainz
   puis `var/data/discography-cache.json`. Le quota d'un appel par seconde rend
   la première requête lente (5 à 10 s sur une discographie volumineuse) ; les
   suivantes sont servies par le cache.
9. *Ajouter des vinyles* → *Prendre une photo* (ou une photo unique de la
   galerie) : l'écran **Cadrer la pochette** s'ouvre avec le contour détecté, la
   loupe et l'aperçu carré ; *Sans recadrage* transmet la photo d'origine. Rien
   n'est à configurer côté serveur : `assets/crop.js` est un fichier statique
   chargé comme `app.js`, sans bibliothèque ni appel externe.

En cas de page blanche : consulter `var/logs/app.log` et `var/logs/php.log` (les
erreurs ne sont jamais affichées en production), puis passer `'debug' => true`
dans `config/config.php` pour afficher l'erreur le temps du diagnostic.

## 9. Mise à jour

Téléverser uniquement les fichiers modifiés (`mirror -R` sans `--delete` ne
touche pas à `var/`). Ne jamais écraser `config/config.php` ni `var/`.

Après une modification du CSS ou du JS, `View::asset()` ajoute automatiquement
`?v=<date du fichier>` : aucun cache à purger.

Aucune migration de données n'est nécessaire pour le propriétaire (`owner`), la
valorisation (`market`) ni la discographie (`musicbrainz_id`) : les albums
existants restent lisibles, les champs manquants sont simplement vides. Fichiers
concernés par ces évolutions : `app/{Collection,Valuation,Api,Prompts}.php`,
`app/Ai/{Estimator,DeepSeek,Mock,Factory}.php`, `app/{Discography,DiscographySource,MusicBrainz,DiscographyError,Cache}.php`,
`index.php`, `app/Views/app.php`, `assets/{app.js,styles.css}`. Le recadrage
des pochettes est purement frontal : `assets/crop.js` (nouveau fichier), son
bloc CSS dans `assets/styles.css`, `<script>` dans `app/Views/app.php` et
l'intégration dans `assets/app.js`. Aucune modification de `.htaccess`, de PHP
métier ni de configuration n'est nécessaire.

Le cache de discographie (`var/data/discography-cache.json`) est un simple
fichier jetable : le supprimer ne coûte qu'un nouvel appel MusicBrainz. Si le
bloc `musicbrainz` manque dans `config/config.php`, la fonctionnalité de
recherche d'albums est la seule à en souffrir ; le reste de l'application
fonctionne.

## 10. Sauvegarde et restauration

- depuis l'interface, bouton *Sauvegarde* : archive ZIP de `collection.json` et
  de toutes les photos, à télécharger et conserver hors ligne ;
- côté serveur, `var/data/backups/` contient les 30 dernières versions du JSON
  (une sauvegarde automatique précède chaque modification) ;
- restauration : remettre `collection.json` et `var/media/` à leur place, ou
  utiliser la sauvegarde ZIP. Aucun schéma à migrer.

## 11. Coûts

Une pochette identifiée coûte **0,00007 à 0,00017 USD** selon l'heure
(tarification DeepSeek, mode « thinking » désactivé, image plafonnée à 1024
tokens). Une collection de cent vinyles représente donc moins de 0,02 USD, hors
reconnaissances ratées. Les photos déjà identifiées ne sont jamais renvoyées au
modèle.

La **valorisation** ne renvoie aucune image : seuls l'artiste, le titre et
l'année sont transmis, par lots de 12 albums dans un même appel. Une sélection de
cent vinyles représente une dizaine d'appels, de l'ordre de quelques millièmes de
dollar. Elle n'est jamais déclenchée automatiquement : seul le menu burger
« Valoriser la sélection » la lance, avec confirmation et option pour ignorer les
albums déjà valorisés.

La **recherche de discographie** est gratuite (MusicBrainz) et ne consomme aucun
token. Chaque discographie est mise en cache 30 jours, donc une collection de cent
vinyles d'une cinquantaine d'artistes représente au plus quelques dizaines de
requêtes, une seule fois.
