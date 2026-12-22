# Mes vinyles

Application web personnelle de gestion d'une collection de vinyles.
**PHP 8 natif, stockage JSON, aucune base de données, aucun framework, aucun
processus serveur permanent.** Interface mobile-first.

Deux étapes livrées, puis trois évolutions :

1. **Reconnaissance** — sélection de photos de pochettes, compression, envoi à
   l'API de vision, correction manuelle, mesure du temps et du coût.
2. **Inventaire** — collection consultable et modifiable, import reprenable,
   détection de doublons, export CSV, sauvegarde ZIP.
3. **Propriétaire** — champ libre optionnel, affectation groupée, filtre,
   légende sous chaque pochette, colonne CSV.
4. **Taille des pochettes** — curseur 80–300 px mémorisé dans le navigateur,
   nombre de colonnes recalculé par la grille CSS.
5. **Valorisation** — estimation d'occasion par l'IA, déclenchée à la main sur
   une sélection ou sur toute la collection, fourchette basse/haute et moyenne
   calculée par l'application ; valorisation globale de l'écran principal
   calculée localement à partir des filtres actifs.
6. **Consommation** — journal séparant reconnaissance et valorisation
   (requêtes, tokens, coût), avec total général dans le diagnostic.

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
  API --> VAL["app/Valuation.php"]
  API --> DIS["app/Discography.php"]
  DIS --> SRC["app/DiscographySource.php"]
  SRC --> MB["app/MusicBrainz.php"]
  COL --> ST["app/Store.php<br/>verrou + écriture atomique"]
  IMP --> REC["app/Recognition.php"]
  REC --> IMG["app/Images.php (GD)"]
  REC --> AI["app/Ai/"]
  VAL --> AI
  AI -->|HTTPS cURL| DS["DeepSeek<br/>vision + estimation"]
  MB -->|HTTPS cURL| MBS["MusicBrainz"]
  MB --> CA[("var/data/discography-cache.json")]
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
| `assets/crop.js` | recadrage de pochette à la prise de photo (JS natif + Canvas) |
| `app/Api.php` | points d'entrée JSON |
| `app/Collection.php` | modèle album, CRUD, doublons, export |
| `app/Store.php` | verrou lecture-modification-écriture, remplacement atomique, sauvegarde |
| `app/Import.php` | import reprenable, une photo par requête |
| `app/Recognition.php` | compression → fournisseur → normalisation → mesures |
| `app/Valuation.php` | valorisation par lots, normalisation des fourchettes |
| `app/Discography.php` | métier discographie : filtres, dédoublonnage, tri, genres |
| `app/{DiscographySource,MusicBrainz,DiscographyError,Cache}.php` | fournisseur MusicBrainz interchangeable + cache local |
| `app/Usage.php` | journal de consommation par catégorie, agrégation et total |
| `app/Images.php` | GD : orientation, compression, miniature |
| `app/Ai/{Provider,Estimator,DeepSeek,Mock,Factory}.php` | couche fournisseur interchangeable (vision + estimation) |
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

## Le modèle de valorisation

L'estimation réutilise le même fournisseur (`app/Ai/Estimator.php`), en **texte
seul** : aucune pochette n'est renvoyée, seulement artiste, titre et année.
Les vinyles sont regroupés par lots de 12 dans un seul appel, avec un identifiant
court par album (`a1`, `a2`…) ; la réponse JSON donne une fourchette
`low_eur`/`high_eur` et la **moyenne est toujours recalculée par le serveur**.
Un album sans réponse exploitable reste non valorisé plutôt que valorisé à 0 €.

Deux actions distinctes, toutes deux manuelles et jamais déclenchées par un
changement de filtre :

- **Valoriser la sélection** (menu burger, mode sélection) — traite les albums
  cochés, avec l'option « ignorer les vinyles déjà valorisés » et laissée
  inactive tant qu'aucun album n'est sélectionné.
- **Revaloriser la collection** (menu burger, toujours disponible) — traite
  **toute** la collection, quels que soient les filtres et la sélection actifs,
  vinyles déjà valorisés compris : les anciennes estimations sont remplacées et
  la date de valorisation actualisée. Le client boucle par tranches de 40 albums
  (`offset` + `limit`) pour rester sous le temps d'exécution de PHP ; une
  estimation en échec conserve l'ancienne valeur.

La valorisation affichée sur l'écran principal est purement locale : elle porte
sur **tous les albums correspondant aux filtres actifs**, jamais sur la sélection
ni sur la zone visible, et ne déclenche aucun appel facturé.

## Recherche dans la discographie

La reconnaissance automatique se trompe parfois sur le titre exact. Le bouton
loupe placé à côté du champ **Album** (formulaire d'ajout et de modification)
interroge donc **MusicBrainz** pour proposer la discographie de l'artiste saisi,
sans consommer un seul token.

**Source retenue : MusicBrainz.** Gratuite, sans clé, exhaustive, avec gestion de
l'homonymie par score de pertinence et genres/styles normalisés. Discogs a été
écarté : il exige une clé *et* un secret absents de la configuration, et son
quota d'appels est bien plus contraignant pour un usage occasionnel.

Déroulé :

1. `GET /api/artists/search?name=…` propose les artistes homonymes ;
   un seul candidat — ou un candidat à score ≥ 95 détaché de plus de 10 points —
   est retenu d'office ;
2. `GET /api/artists/{id}/albums` renvoie les albums, EP, live et compilations,
   dédoublonnés par titre normalisé (rééditions, pressages et éditions
   internationales fusionnés), triés par année de sortie, avec un drapeau
   `vinyl` par album, l'année de **sortie originale** et les genres/styles ;
3. la modale affiche pochette, titre, année, type et genres, avec un filtre par
   titre (« 23 sur 143 albums ») et une case « édition vinyle » ;
4. un clic renseigne artiste (orthographe de référence), album, année,
   `musicbrainz_id` et **fusionne** les genres avec la saisie existante, sans
   doublon ni casse modifiée. La photo d'origine n'est jamais touchée.

Tout reste modifiable à la main. La recherche n'est déclenchée que sur clic.

Limites assumées :

- 1 requête/seconde imposée par MusicBrainz (`min_interval_ms`, 1100 ms) et
  `User-Agent` obligatoire — **à personnaliser au déploiement** ;
- le filtre serveur `format:Vinyl` est très incomplet : le vinyle est donc
  détecté à part et filtré à l'interface, d'où la note « filtre vinyle
  incomplet » ;
- MusicBrainz répond parfois `503 busy` : trois reprises, puis réponse
  **partielle** (`partial: true`) plutôt qu'un échec — les pages déjà obtenues
  sont conservées et l'interface le signale ;
- les genres sont souvent absents et les pochettes Cover Art Archive souvent
  manquantes (404 géré silencieusement) ;
- **l'année renvoyée est celle de la sortie originale du disque, pas l'année de
  pressage du vinyle possédé** : elle est affichée telle quelle et reste
  modifiable.

Résultats mis en cache dans `var/data/discography-cache.json` (30 jours,
120 entrées max, purge des plus anciennes) : une même discographie n'est jamais
redemandée deux fois.

## Suivi de la consommation

`app/Usage.php` journalise une ligne par appel facturé dans
`var/data/usage.json`, répartie en deux catégories — **reconnaissance** (import)
et **valorisation** — puis agrège à la lecture : requêtes, tokens entrants,
tokens sortants, tokens en cache, coût du dernier appel, coût cumulé et date.
Le diagnostic affiche les deux catégories plus un total général.

Le journal est plafonné à 500 entrées (les plus anciennes sont écartées) : les
cumuls restent exacts tant que la limite n'est pas atteinte. Vider le fichier
remet les compteurs à zéro.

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
  "owner": null,
  "category": null,
  "comment": null,
  "market": {
    "low_eur": null,
    "high_eur": null,
    "value_eur": null,
    "currency": "EUR",
    "checked_at": null,
    "source": null
  },
  "analysis": {"provider": "deepseek", "model": "deepseek-flash", "resolution": "p1024"}
}
```

`owner` est une simple chaîne libre (≤ 60 caractères) : les albums déjà
enregistrés restent valides sans migration, et la liste déroulante de l'interface
est déduite de la collection elle-même. `value_eur` est la moyenne
`(low_eur + high_eur) / 2`, écrite par le serveur ; `source` vaut `ia` pour une
estimation, `manuel` après correction. `analysis` conserve les métadonnées de
reconnaissance.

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

## Recadrage des pochettes

À la prise de photo — et pour une photo unique choisie dans la galerie — un
cadrage façon scanner s'intercale avant l'envoi à la reconnaissance. Tout est
local, en JavaScript natif et Canvas, sans bibliothèque externe ni service tiers.

- **Détection** des quatre coins sur une réduction à 420 px de côté, en deux
  passes : segmentation par **contraste** avec le fond (couleurs des bords,
  remplissage du fond bloqué par les gradients, plus grande composante,
  enveloppe convexe puis affinage des côtés), complétée par la transformée de
  Hough lorsque le contour obtenu paraît trop petit ; le quadrilatère le mieux
  soutenu est retenu. Coût : 13 à 36 ms sur une image 1200×900, 165 à 384 ms sur
  une photo de téléphone 3000×3000.
- **Correction de perspective** par homographie calculée sur la photo d'origine,
  rendu carré de 400 à 1200 px (JPEG qualité 0,9), sans filtre documentaire.
- **Ajustement tactile** : contour en surimpression, zone hors pochette
  assombrie, quatre poignées déplaçables (rayon 26 px), loupe ×3 au-dessus du
  doigt, aperçu carré en direct.
- **Actions** : *Reprendre*, *Sans recadrage*, *Valider* ; fermeture par Échap,
  croix ou clic à l'extérieur. En cas d'échec de la détection, un cadre manuel
  est proposé.
- **Frugalité** : aucune analyse du flux vidéo (photo ponctuelle par l'appareil
  natif), image de détection réduite, rendu final calculé à la validation,
  canvas, images et URL temporaires libérés à la fermeture.
- **Intégration** : l'image recadrée remplace simplement la photo dans le flux
  d'import existant (compression serveur, identification, pochette et miniature
  WebP). En sélection multiple, les photos sont envoyées sans recadrage.

## Interface

Page d'accueil = la collection : recherche instantanée, tri (artiste, titre,
date d'ajout, valeur, à valider), bascule liste / mosaïque, curseur de taille des
pochettes (80–300 px, mémorisé dans le navigateur), filtre par propriétaire et
filtre « non valorisés », action « Ajouter des vinyles ». Chaque album se résume à
sa pochette, son artiste et son titre, avec le propriétaire puis la valeur
moyenne en légendes discrètes. La fiche détaillée ouvre les informations
secondaires puis, replié, le bloc **Diagnostic** (fournisseur, résolution,
latence, tokens, coût).

Menu burger : sélectionner / quitter la sélection, **valoriser la sélection**
(nombre d'albums, confirmation, option « ignorer les vinyles déjà valorisés »,
progression, sauvegarde au fil de l'eau), affecter un propriétaire,
**revaloriser la collection** (tous les albums, filtres et sélection ignorés),
réglages et diagnostic, export CSV, sauvegarde, déconnexion. En mode sélection,
une barre basse affiche le nombre d'albums, la valeur cumulée et le nombre de
valorisés (« 1/2 valorisés » : une valorisation partielle n'est jamais présentée
comme complète).

Sous la barre d'outils, une ligne de synthèse suit les filtres actifs :
« 4 vinyles · 3 valorisés · 46,50 € · valorisation partielle ». Les albums non
valorisés ne comptent jamais pour 0 € et la mention « valorisation partielle »
apparaît dès qu'un album filtré manque d'estimation. Si aucun album filtré n'est
valorisé, la ligne reste visible sous la forme « 4 vinyles · aucun valorisé »
afin de conserver le compte courant des filtres.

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
| `PATCH` | `/api/albums/{id}` | correction / validation / valeurs de marché |
| `POST` | `/api/albums/owner` | affecte un propriétaire à plusieurs albums |
| `POST` | `/api/valuation` | valorisation par lots (`ids`, `skip_valued`) ou collection entière (`scope: "collection"`, `offset`, `limit`) |
| `GET` | `/api/usage` | consommation par catégorie + total général |
| `GET` | `/api/artists/search` | recherche d'artiste (`name`) — MusicBrainz, questions d'homonymie |
| `GET` | `/api/artists/{id}/albums` | discographie d'un artiste (`name` en query, pour le repli) |
| `DELETE` | `/api/albums/{id}` | suppression (album + fichiers) |
| `GET` | `/api/export.csv` | inventaire CSV (BOM, `;`, 17 colonnes) |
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
- pas encore de classification de rangement ni d'estimation de valeur globale :
  les champs existent dans le JSON mais ne sont pas alimentés ;
- la discographie dépend de MusicBrainz : pas de genres pour certains artistes,
  pochettes souvent absentes, réponses parfois partielles (503) — sans impact
  sur la saisie manuelle, qui reste toujours possible.
- la valorisation ne s'appuie que sur l'artiste, le titre et l'année : le
  pressage et l'état du disque ne sont pas connus, la fourchette reste
  indicative et ne distingue pas les éditions rares ;
- le recadrage automatique peut échouer ou dériver : une photo prise sur un fond
  qui a la même couleur que la pochette, une scène chargée sans contour net ou
  une pochette très inclinée ne permettent pas de détecter un quadrilatère
  fiable. Le cadre manuel prend alors le relais. La détection n'utilise qu'une
  image réduite à 420 px, ce qui la rend rapide mais moins précise sur les
  contours flous ; l'image recadrée est plafonnée à 1200 px comme les pochettes.
