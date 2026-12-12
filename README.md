# Mes vinyles

Application web personnelle de gestion d'une collection de vinyles.
**PHP 8 natif, stockage JSON, aucune base de données, aucun framework, aucun
processus serveur permanent.** Interface mobile-first.

Deux étapes livrées :

1. **Reconnaissance** — sélection de photos de pochettes, compression, envoi à
   l'API de vision, correction manuelle, mesure du temps et du coût.
2. **Inventaire** — collection consultable et modifiable, import reprenable,
   détection de doublons, export CSV, sauvegarde ZIP.

## Démarrage local (Mac)

```bash
brew install php                 # PHP 8.x avec gd, curl, exif…
cp config/config.example.php config/config.php
php bin/password.php "mon mot de passe"   # coller le hash dans config/config.php
# renseigner ai.deepseek.api_key dans config/config.php
php bin/verify.php               # un appel réel, < 0,001 $
./bin/serve.sh                   # http://localhost:8080
```

`bin/serve.sh` relève les limites `php.ini` locales (2 Mo par défaut), ce que ne
fait pas un simple `php -S`.

Contrôles :

```bash
php bin/test.php                 # tests unitaires, aucun appel réseau
php bin/verify.php photo.jpg p1024   # reconnaissance réelle sur une image
php -l app/Api.php               # lint d'un fichier
```

## Extensions PHP nécessaires

| Extension | Usage | Obligatoire |
| --- | --- | --- |
| `gd` | compression, redimensionnement, miniature | oui |
| `curl` | appels DeepSeek | oui |
| `json`, `mbstring`, `fileinfo` | stockage, accents, contrôle des formats réels | oui |
| `exif` | rotation des photos prises au téléphone | recommandé |
| `intl` | suppression des accents (repli `iconv` sinon) | recommandé |
| `zip` | sauvegarde complète en un fichier | recommandé |
| `session` | authentification | oui |

`imagick` n'est pas utilisé : GD suffit et est présent partout. Le code choisit
GD automatiquement.

## Architecture

```mermaid
flowchart LR
  UI["Navigateur<br/>assets/app.js"] -->|JSON + CSRF| FC["Contrôleur<br/>index.php (racine)"]
  FC --> API["app/Api.php"]
  API --> COL["app/Collection.php"]
  API --> IMP["app/Import.php"]
  COL --> ST["app/Store.php<br/>verrou + écriture atomique"]
  IMP --> REC["app/Recognition.php"]
  REC --> IMG["app/Images.php (GD)"]
  REC --> AI["app/Ai/"]
  AI -->|HTTPS cURL| DS["DeepSeek Vision"]
  ST --> J[("var/data/collection.json")]
  IMG --> M[("var/media/")]
```

Règles tenues :

- **la racine web est la racine du projet** (contrainte Infomaniak : `index.php`
  doit être à la racine) ; `config/`, `app/`, `var/`, `bin/`, `deploy/` et `.git`
  sont donc *sous* la racine web et protégés par le `.htaccess` racine, doublé
  d'un `Require all denied` dans chaque dossier privé ;
- **clé API uniquement côté serveur** ; `/api/meta` n'expose que le nom du
  fournisseur et du modèle ;
- **métier / fournisseur séparés** : `app/Recognition.php` ignore quel modèle
  répond, `app/Ai/DeepSeek.php` est le seul fichier propre à un éditeur ;
- **pas de surdimensionnement** : ni Composer, ni ORM, ni bundler.

## Fichiers

| Fichier | Rôle |
| --- | --- |
| `index.php` | contrôleur frontal : authentification, CSRF, routes |
| `assets/{styles.css,app.js}` | interface (JS natif, collection en mémoire) |
| `app/Api.php` | points d'entrée JSON |
| `app/Collection.php` | modèle album, CRUD, doublons, export |
| `app/Store.php` | verrou lecture-modification-écriture, remplacement atomique, sauvegarde |
| `app/Import.php` | import reprenable, une photo par requête |
| `app/Recognition.php` | compression → fournisseur → normalisation → mesures |
| `app/Images.php` | GD : orientation, compression, miniature |
| `app/Ai/{Provider,DeepSeek,Mock,Factory}.php` | couche fournisseur interchangeable |
| `app/{Pricing,Presets,Prompts,Text,Http,Log}.php` | tarifs, résolutions, prompts, normalisation, cURL |
| `app/{Auth,Csrf,Request,Response,Router,Media,View}.php` | infrastructure HTTP |
| `app/Views/*.php` | gabarits (coquille SPA, connexion, 404) |
| `config/config.php` | configuration réelle (hors versionnement) |
| `bin/{serve.sh,verify.php,test.php,password.php}` | outils de développement |
| `.htaccess` | routage Apache, refus des dossiers privés, en-têtes, cache des assets |
| `deploy/` | modèle `.user.ini` pour Infomaniak |
| `DEPLOIEMENT.md` | procédure Infomaniak par SFTP |

## Le modèle de reconnaissance

Vérifié sur la documentation officielle DeepSeek (décembre 2025) :

- la vision n'existe que sur **`deepseek-flash`** (`deepseek-v4-pro` refuse les
  images) ;
- **1024 tokens maximum par image** : le coût par pochette est plafonné, monter
  la résolution ne change donc presque pas la facture, seulement le poids de
  l'envoi et la latence ;
- l'API redimensionne de son côté vers ~1300 px : envoyer plus de 1400 px est
  inutile ;
- **le mode « thinking » est actif par défaut** et gonfle les tokens de sortie :
  il est explicitement désactivé.

Mesures réelles sur ce projet : 885 tokens d'entrée (dont 640 en cache) et ~60 de
sortie, soit **0,00007 à 0,00017 USD par pochette** selon l'heure. Une photo de
3,5 Mo arrive à l'API en 100 Ko (÷30) grâce à la compression serveur.

Paliers de résolution disponibles : `p512`, `p768`, `p1024` (défaut), `p1400`.

## Données

`var/data/collection.json` — un objet par album :

```json
{
  "id": "a1b2c3d4",
  "artist": "Dominique A",
  "album": "Sur nos forces motrices",
  "year": 2007,
  "genres": ["chanson"],
  "styles": ["chanson française"],
  "media": {"original": "x.jpg", "cover": "x.jpg", "thumb": "x.webp"},
  "musicbrainz_id": null,
  "discogs_id": null,
  "added_at": "2026-01-01T10:00:00+01:00",
  "updated_at": "2026-01-01T10:00:00+01:00",
  "status": "pending",
  "category": null,
  "comment": null,
  "market": {"value_eur": null, "checked_at": null},
  "analysis": {"provider": "deepseek", "model": "deepseek-flash", "resolution": "p1024"}
}
```

`market` et `analysis` sont prévus mais inutilisés : ils accueilleront la
valorisation et les métadonnées de reconnaissance sans migration.

Garanties d'écriture : verrou exclusif couvrant toute la séquence
lecture-modification-écriture, remplacement atomique du fichier, sauvegarde
automatique avant chaque modification (`var/data/backups/`, 30 conservées),
restauration du dernier état valide si le JSON est corrompu.

## Import

- sélection de plusieurs photos (appareil ou galerie) ou prise de vue directe ;
- compression et stockage côté serveur, miniature carrée ;
- **une photo par requête** (`/api/imports/{id}/next`) : jamais de lot dans une
  seule requête, pour tenir sur un hébergement mutualisé ;
- progression globale simple, correction avant validation ;
- fichier de suivi `var/data/imports/{id}.json` : un import interrompu reprend
  là où il s'est arrêté, et une photo déjà identifiée n'est **jamais** renvoyée
  au modèle ;
- doublons signalés par comparaison des artistes et titres normalisés (accents,
  casse, ponctuation, article initial).

## Interface

Page d'accueil = la collection : recherche instantanée, tri (artiste, titre,
date d'ajout, à valider), bascule liste / mosaïque, action « Ajouter des
vinyles ». Chaque album se résume à sa pochette, son artiste et son titre. La
fiche détaillée ouvre les informations secondaires puis, replié, le bloc
**Diagnostic** (fournisseur, résolution, latence, tokens, coût).

Recherche : insensible aux accents et à la casse, sans appel serveur —
`Intl.Collator` côté navigateur, chaîne `search` précalculée côté PHP.

## API

| Méthode | Route | Rôle |
| --- | --- | --- |
| `GET` | `/api/meta` | fournisseur, paliers, tarifs, compteurs, imports |
| `GET` | `/api/collection` | collection complète + compteurs |
| `POST` | `/api/imports` | ouvre un import |
| `POST` | `/api/imports/{id}/photos` | ajoute une photo (champ `photo`) |
| `POST` | `/api/imports/{id}/next` | identifie la photo suivante |
| `GET` | `/api/imports/{id}` | état de l'import |
| `POST` | `/api/imports/{id}/close` | termine l'import |
| `PATCH` | `/api/albums/{id}` | correction / validation |
| `DELETE` | `/api/albums/{id}` | suppression (album + fichiers) |
| `GET` | `/api/export.csv` | inventaire CSV (BOM, `;`) |
| `GET` | `/api/backup` | sauvegarde ZIP (collection + photos) |
| `GET` | `/media/{originals\|covers\|thumbs}/{nom}` | images, servies par PHP |

Toute écriture exige l'en-tête `X-CSRF-Token` ; toutes les images passent par un
proxy qui empêche tout accès direct aux fichiers stockés.

## Sécurité

- mot de passe unique (hachage bcrypt) + session, verrouillage après 8 échecs ;
- clés API hors d'atteinte du navigateur et jamais renvoyées au client ;
- `.htaccess` racine : `Options -Indexes`, refus des fichiers cachés et des
  extensions sensibles (`json`, `log`, `zip`, `ini`, `md`…), refus en `403` des
  dossiers `app/`, `config/`, `var/`, `bin/`, `deploy/` et `.git` ; chaque dossier
  privé porte en plus son propre `Require all denied` ;
- erreurs PHP jamais affichées en production (`app.debug = false`), mais
  journalisées dans `var/logs/php.log` et `var/logs/app.log` ;
- format réel vérifié par `finfo` et `getimagesize`, taille et nombre de pixels
  contrôlés, noms de fichiers générés (jamais ceux du client) ;
- CSRF sur toutes les modifications et suppressions ;
- sauvegarde ZIP récupérable en un clic depuis l'interface.

## Limites connues

- une centaine de vinyles visés : la collection entière est chargée en mémoire,
  au-delà de quelques milliers d'albums il faudrait paginer ;
- l'état de verrouillage de connexion est global (usage personnel) ;
- pas encore d'enrichissement MusicBrainz / Discogs, ni d'estimation de prix, ni
  de classification de rangement : les champs existent dans le JSON mais ne sont
  pas alimentés.
