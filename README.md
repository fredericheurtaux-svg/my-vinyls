# Mes vinyles

Application web personnelle de gestion d'une collection de vinyles.
**PHP 8 natif, stockage JSON, aucune base de données, aucun framework, aucun
processus serveur permanent.** Interface mobile-first.

Deux étapes livrées, puis quatre évolutions :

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
7. **Multi-collections (V1)** — comptes individuels et rôles (administrateur du
   site, gestionnaire de collection), stockage privé isolé par collection
   (`var/collections/<uuid>/`), écritures verrouillées et atomiques, médias
   servis par PHP, statistiques de consommation et bascule IA par compte,
   migration réversible de la collection existante.

## Démarrage local (Mac)

```bash
brew install php                 # PHP 8.x avec gd, curl, exif…
cp config/config.example.php config/config.php
php bin/password.php "mon mot de passe"   # coller le hash dans config/config.php
# renseigner ai.deepseek.api_key dans config/config.php
php bin/migrate-v1.php           # simulation : affiche le plan, ne modifie rien
php bin/migrate-v1.php --apply --login=fred --name="Fred"
php bin/verify.php               # un appel réel, < 0,001 $
./bin/serve.sh                   # http://localhost:8080
```

Sans données existantes, `php bin/migrate-v1.php --apply --login=fred` crée
simplement le compte administrateur (mot de passe : hash de
`auth.password_hash` dans `config/config.php`) et sa première collection vide.
La connexion se fait ensuite avec l'identifiant et le mot de passe du compte.

`bin/serve.sh` relève les limites `php.ini` locales (2 Mo par défaut), ce que ne
fait pas un simple `php -S`.

Contrôles :

```bash
php bin/test.php                 # tests unitaires, aucun appel réseau
php bin/verify.php photo.jpg p1024   # reconnaissance réelle sur une image
php bin/doctor.php               # diagnostic de l'installation (sans secret)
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
| `zip` | exports ZIP, sauvegardes, restauration (repli `app/Zip.php` et `app/Unzip.php` sinon, plus lent et sans ZIP64) | recommandé |
| `session` | authentification | oui |
| `openssl` | envoi SMTP chiffré (invitations, mot de passe oublié) | recommandé |

`imagick` n'est pas utilisé : GD suffit et est présent partout. Le code choisit
GD automatiquement.

## Architecture

```mermaid
flowchart LR
  UI["Navigateur<br/>assets/app.js + admin.js"] -->|JSON + CSRF| FC["Contrôleur<br/>index.php (racine)"]
  FC --> AUTH["app/Auth.php<br/>session, rôles"]
  AUTH --> USR["app/Users.php<br/>app/Collections.php"]
  FC --> CTX["app/Context.php<br/>collection autorisée"]
  FC --> ADM["app/Admin.php"]
  FC --> API["app/Api.php"]
  CTX --> API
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
  USR --> U[("var/users.json<br/>var/collections.json")]
  ST --> J[("var/collections/&lt;uuid&gt;/<br/>albums.json · settings.json · usage.json")]
  IMG --> M[("var/collections/&lt;uuid&gt;/media/")]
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
- **isolation centralisée** : `Auth` identifie le compte, `Context` résout la
  collection autorisée et tous les chemins de stockage ; aucun identifiant de
  collection venu du navigateur n'est accepté ;
- **pas de surdimensionnement** : ni Composer, ni ORM, ni bundler.

## Fichiers

| Fichier | Rôle |
| --- | --- |
| `index.php` | contrôleur frontal : connexion, mot de passe, administration, CSRF, routes, médias authentifiés |
| `assets/{styles.css,app.js}` | interface (JS natif, collection en mémoire) |
| `assets/admin.js` | gestion des comptes depuis `/admin` |
| `assets/crop.js` | recadrage de pochette à la prise de photo (JS natif + Canvas) |
| `app/Api.php` | points d'entrée JSON |
| `app/{Auth,Users,Collections,Context,Admin}.php` | comptes, rôles, collections, résolution des chemins, API d'administration |
| `app/Collection.php` | modèle album, CRUD, doublons, export |
| `app/Store.php` | verrou lecture-modification-écriture, remplacement atomique, sauvegarde (fabriques par collection) |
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
| `app/Views/*.php` | gabarits (coquille SPA, connexion, mot de passe, administration, 404) |
| `config/config.php` | configuration réelle (hors versionnement) |
| `app/{Quota,QuotaExceeded,Pricing}.php` | quotas par compte, réservation atomique, estimations de coûts |
| `app/{Export,Restore}.php` | exports CSV/JSON/ZIP, analyse et restauration d'une sauvegarde |
| `app/{Account,Settings}.php` | espace « Mon compte », personnalisation de la collection |
| `app/{Zip,Unzip}.php` | lecture et écriture ZIP pures PHP quand `ZipArchive` manque |
| `bin/{serve.sh,verify.php,test.php,password.php}` | outils de développement |
| `bin/doctor.php` | diagnostic de l'installation : PHP, extensions, dossiers, comptes, sessions, HTTPS, clé API, sauvegardes |
| `bin/migrate-v1.php` | migration vers le stockage multi-collections (`--apply`, `--rollback=<id>`) |
| `bin/migrate-v2.php` | complète les fichiers V1 (`users.json`, `settings.json`, `usage.json`) (`--apply`, `--rollback=<id>`) |
| `bin/migrate-v3.php` | migration V3 : autorisations, adresses e-mail, jetons (`--apply`, `--rollback=<id>`) |
| `app/{Permissions,Invitations,Tokens,ReadOnlyException}.php` | V3 : rôles par collection, invitations, jetons à usage unique, refus d'écriture en lecture seule |
| `app/Mail.php` | V3 : e-mails transactionnels (invitation, vérification, mot de passe oublié), SMTP via PHPMailer ou journalisation |
| `vendor/phpmailer/` | V3 : bibliothèque SMTP embarquée (PHPMailer 6.9.3, licence LGPL, aucun Composer requis sur l'hébergement) |
| `assets/share.js` | V3 : page « Partage » (inviter, renvoyer, annuler, retirer un lecteur) |
| `bin/backup-media.php` | archive périodique des médias par collection (`--dry-run`, `--no-originals`, `--collection=<uuid>`, `--keep=<n>`) |
| `bin/deploy.sh` | déploiement SFTP via `lftp` (`--only <fichier>`, `--dry-run`, `--check`) ; `var/` et `config/config.php` jamais envoyés |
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

## Comptes et collections (V1)

- **rôles** : `admin` (administrateur du site) et `manager` (gestionnaire de
  collection). Aucune inscription publique : seul l'administrateur crée les
  comptes depuis `/admin` (menu burger → *Administration*).
- **identifiants** : compte (`users.id`) et collection (`collections.id`, UUID)
  sont indépendants ; un compte n'a qu'une collection en V1, mais le stockage et
  les contrôles sont prêts pour plusieurs. Le champ `owner` d'un vinyle reste
  libre et distinct du compte.
- **stockage privé** :

  ```
  var/
  ├── users.json                  comptes, hachages bcrypt, rôles, états
  ├── collections.json            collections et associations compte ↔ collection
  ├── security/attempts.json      limitation des tentatives de connexion
  ├── data/discography-cache.json cache global MusicBrainz
  └── collections/<uuid>/
      ├── albums.json
      ├── settings.json
      ├── usage.json              consommation de la collection
      ├── backups/                30 dernières versions de chaque JSON
      ├── imports/
      └── media/{originals,covers,thumbs}/
  ```

  Les identifiants d'albums, propriétaires, catégories, valorisations et
  statistiques sont conservés tels quels par la migration.
- **authentification** : mot de passe haché (`password_hash`), cookie de session
  `HttpOnly`, `SameSite=Lax`, `Secure` en HTTPS, identifiant régénéré à la
  connexion. Mot de passe temporaire imposé à la première connexion
  (`/password`), changement volontaire via *Changer mon mot de passe`. Une
  désactivation ou une réinitialisation incrémente `session_epoch` et invalide
  aussitôt les sessions ouvertes.
- **isolation** : `Auth` identifie le compte, `Context` impose la collection de
  la session à chaque requête (`$collection`, `$id` ou `$path` venus du client
  sont ignorés) et centralise les chemins ; les albums et médias d'un autre
  compte répondent 403 ou 404, y compris pour l'administrateur qui n'accède pas
  aux collections privées depuis l'interface. Les images passent par
  `/media/{originals|covers|thumbs}/{nom}` après contrôle de session.
- **administration** : création de compte (mot de passe temporaire généré),
  activation/désactivation, réinitialisation de mot de passe, bascule des
  fonctionnalités IA par compte (`ai_enabled`). L'administrateur ne peut ni se
  désactiver ni réinitialiser son propre mot de passe par l'API ; il peut en
  revanche activer ou désactiver l'IA sur son propre compte.
- **interface** : `/login` (identifiant + mot de passe), nom affiché dans le menu
  burger, lien *Administration* réservé au rôle `admin`, déconnexion en POST avec
  CSRF ; à la déconnexion le client vide collection, aperçus et stockage local
  associé et les réponses privées sont marquées `Cache-Control: no-store`.
- **migration** (`bin/migrate-v1.php`) : simulation par défaut, `--apply` crée
  une sauvegarde horodatée (`var/backups/migration-<date>/` avec `MANIFEST.json`),
  le compte administrateur, sa collection, puis déplace JSON et médias ;
  `--rollback=<id>` restaure l'état antérieur. Une seconde exécution de
  `--apply` ne modifie rien (« Migration déjà effectuée »).

## Suivi de la consommation

`app/Usage.php` journalise une ligne par appel facturé dans
`var/collections/<uuid>/usage.json`, répartie en deux catégories —
**reconnaissance** (import) et **valorisation** — puis agrège à la lecture :
requêtes, tokens entrants, tokens sortants, tokens en cache, coût du dernier
appel, coût cumulé et date. Le diagnostic affiche les deux catégories plus un
total général. Chaque collection possède donc ses propres statistiques, isolées
des autres comptes.

Trois niveaux sont conservés : les 100 derniers appels détaillés (`entries`,
pour le diagnostic), les agrégats mensuels par catégorie (`months`, 36 mois
glissants) et le cumul depuis la création de la collection (`totals`). Les
cumuls restent donc exacts même après l'éviction des vieilles entrées. Les
coûts sont des **estimations** (tarifs de `ai.pricing` × tokens réellement
renvoyés par l'API), jamais des montants facturés.

## Multi-utilisateur (V2)

- **quotas IA** (`app/Quota.php`) : configurés par l'administrateur pour chaque
  compte — reconnaissances par mois, albums valorisés par mois, budget mensuel
  estimé en euros, limite de stockage exprimée en mégaoctets (volume uniquement,
  sans valorisation monétaire), autorisation d'utiliser la reconnaissance
  et la valorisation, ou absence de limite (`null`). Les compteurs sont dans
  `usage.json` (`months`), donc réinitialisés d'eux-mêmes au premier appel du
  nouveau mois, sans tâche planifiée. Avant chaque appel, `Quota::reserve()`
  vérifie la limite **sous le verrou** de la collection et inscrit une
  réservation : deux requêtes simultanées ne peuvent pas dépasser le quota, et
  une réservation non consommée expire. Pour une valorisation par lot, le nombre
  d'albums à traiter est contrôlé avant le lancement. Le plafond en euros est
  réservé au forfait (`quotas.recognition_eur`, `quotas.valuation_album_eur`)
  puis ajusté avec le coût réel. Quota atteint : message explicite, l'ajout
  manuel et la consultation des albums restent disponibles. La bascule IA par
  compte (`ai_enabled`) est conservée et se cumule avec les quotas.
- **coûts** (`app/Pricing.php`) : table tarifaire par modèle (`ai.pricing.models`)
  avec paliers heures pleines / heures creuses et taux `usd_to_eur`. Toute
  évolution de tarif se fait dans `config/config.php`, sans toucher au code.
- **tableau de bord administrateur** (`/admin`) : comptes actifs, total de
  vinyles, espace de stockage global, coût IA du mois et cumulé, consommation par
  compte, alertes sur les quotas atteints ou proches de la limite. Tableaux et
  barres de progression en HTML/CSS, sans bibliothèque graphique ; les données
  ne sont chargées qu'à l'ouverture de la page (`/api/admin/overview`).
- **Mon compte** (menu burger) : nom, identifiant, dates de création et de
  dernière connexion, nombre de vinyles, espace de stockage, consommation du mois
  et depuis la création, quotas et limites disponibles. Permet de modifier son
  nom affiché et son mot de passe. L'administrateur peut en plus changer le
  profil, réinitialiser le mot de passe, activer/désactiver un compte et régler
  ses quotas, sans accéder au contenu de sa collection.
- **exports** (`app/Export.php`) : CSV (inventaire pour tableur), JSON
  (`/api/export.json`, données de la collection sans médias), ZIP
  (`/api/backup`, JSON + paramètres + médias, `?originals=0` pour exclure les
  photographies originales et alléger l'archive). Le ZIP ne contient aucun
  secret (ni clé API, ni mot de passe, ni jeton), ni données d'un autre compte ;
  l'archive est produite en mémoire ou dans `var/tmp/` et supprimée aussitôt.
  Le format porte une signature et une version (`vinyle-backup`, version 2).
- **restauration** (`app/Restore.php`) : deux temps — `/api/restore/check`
  analyse l'archive sans rien modifier (format, version, structure des JSON,
  chemins, tailles, nombre d'albums) et renvoie un rapport avec un jeton
  temporaire de 30 minutes ; `/api/restore/apply` exige le jeton et la saisie
  exacte de `RESTAURER`, crée auparavant une sauvegarde de sécurité dans
  `var/collections/<uuid>/backups/`, puis remplace la collection. L'extraction
  refuse les chemins absolus et `..`, les entrées excessives (8000), les archives
  ou fichiers démesurés et les fichiers exécutables. En cas d'erreur, la
  collection précédente est conservée intacte. La restauration ne touche jamais
  aux comptes, rôles, quotas ni autorisations.
- **sauvegardes** : chaque écriture JSON garde les `storage.keep_backups`
  (30) dernières versions dans `var/collections/<uuid>/backups/` — aucun média
  n'y est dupliqué. `bin/backup-media.php` archive périodiquement les médias par
  collection dans `var/backups/media/<uuid>/` (rotation
  `storage.keep_media_backups`, verrou `flock`, écriture atomique, `--dry-run`,
  `--no-originals`, `--keep=<n>`). Aucun processus permanent n'est lancé : une
  tâche planifiée Infomaniak peut appeler ce script (exemple dans
  `DEPLOIEMENT.md`), et les sauvegardes externes restent possibles par SFTP ou
  par l'export ZIP.
- **personnalisation** (`app/Settings.php`, `settings.json`) : propriétaires,
  catégories d'intercalaires, styles musicaux, préférences d'affichage (taille
  des pochettes, vue, tri). Les nouvelles collections reçoivent des valeurs par
  défaut neutres (`Moi`, catégories génériques), pas celles de ma collection.
  Supprimer un propriétaire ou une catégorie utilisé permet de réaffecter les
  albums concernés.
- **migration** (`bin/migrate-v2.php`) : simulation par défaut ; `--apply`
  sauvegarde les fichiers dans `var/backups/migration-v2-<id>/`, complète
  `users.json`, crée `settings.json` et restructure `usage.json` sans perdre les
  cumuls ; `--rollback=<id>` restaure l'état antérieur. Relancer `--apply` ne
  modifie rien de plus.

## Partage en lecture seule (V3)

- **rôles par collection** (`app/Permissions.php`, `var/permissions.json`) : un
  compte peut être `manager` (gestionnaire, tous les droits) ou `reader`
  (lecteur : consultation seule) sur une collection. Le propriétaire d'origine
  est `manager` par défaut, sans entrée explicite obligatoire. Un compte peut
  désormais consulter plusieurs collections ; `Auth::collections()` et le
  sélecteur `#collection-switch` les listent, `Auth::selectCollection()`
  n'accepte que celles autorisées côté serveur.
- **lecture seule** : `Context::assertWrite()` refuse toute écriture pour un
  lecteur (`ReadOnlyException` → HTTP 403 `reason=read_only`) : ajout ou
  modification d'album, import, valorisation, réglages, personnalisation,
  sauvegardes, restauration, partage. L'interface masque les actions
  interdites (`#readonly-badge`) et désactive les réglages d'affichage.
  `Account::summary()` neutralise statistiques, quotas et stockage pour un
  lecteur ; `Account::usage()` lève la même exception.
- **valorisation masquée** : `Api::collection()` retire le bloc `market` de
  chaque album pour un lecteur (`Collection::withoutMarket()`), et l'interface
  n'affiche ni prix, ni total, ni filtre/tri par valeur, ni rubrique
  « Valorisation » ou « Valeur cumulée » en lecture seule.
- **invitations** (`app/Invitations.php`, `var/invitations.json`) : depuis la
  page « Partage » (`/share`), le gestionnaire invite une personne par e-mail
  (48 h par défaut, `security.invitation_hours`). Si un compte vérifié existe
  déjà, l'accès `reader` est accordé directement ; sinon un lien à usage unique
  est envoyé, et son acceptation crée le compte (`Users::register()`,
  identifiant = e-mail, e-mail considéré comme vérifié). La page `/invitation`
  gère les trois cas : nouveau compte, compte existant, rappel. Renvoyer,
  annuler une invitation, retirer un lecteur sont possibles ; le gestionnaire
  propriétaire ne peut pas être retiré. Les invitations expirées restent
  listées avec `status='expired'`.
- **e-mails** (`app/Mail.php`) : modèles `invitation`, `invitation_existing`,
  `verify_email`, `reset_password`. Le transport se configure dans
  `config/config.php` (`mail`), jamais dans le dépôt : `transport` = `auto`
  (SMTP si un hôte et un expéditeur sont renseignés, sinon journalisation),
  `smtp` (forcé) ou `null` (aucun envoi réel). Les URL des liens sont validées
  (`https?://` uniquement, sinon retirées du message). PHPMailer est embarqué
  sous `vendor/phpmailer/` : aucun Composer sur Infomaniak.
- **mot de passe oublié et vérification d'adresse** (`app/Tokens.php`,
  `var/tokens.json`) : jetons aléatoires de 32 octets, stockés hachés en
  SHA-256, à usage unique et avec échéance (`security.reset_minutes`,
  `security.verify_hours`) ; l'émission d'un nouveau jeton invalide les
  précédents du même type. Pages publiques `/forgot`, `/reset`, `/verify-email`
  (la page `/forgot` répond toujours de la même façon pour ne pas révéler
  l'existence d'un compte). Un compte doit avoir une adresse vérifiée avant de
  pouvoir recevoir un lien de réinitialisation ou une invitation.
- **compte** : `/api/account/identity` expose `collection_role`, `can_write`,
  `read_only` ; `/api/account/email` et `/api/account/email/resend` permettent
  de renseigner puis vérifier son adresse. L'administration (`/admin`) affiche
  aussi l'adresse et son état de vérification, sans ouvrir l'accès au contenu
  des collections.
- **migration** (`bin/migrate-v3.php`) : idempotente, simulation par défaut ;
  `--apply` sauvegarde dans `var/backups/migration-v3-<id>/`, crée
  `var/permissions.json` (grant `manager` pour chaque collection existante),
  renseigne `email`/`email_verified_at` si besoin et prépare `invitations.json`
  et `tokens.json` ; `--rollback=<id>` restaure l'état antérieur.

## Données

`var/collections/<uuid>/albums.json` — un objet par album :

```json
{
  "id": "a1b2c3d4",
  "artist": "Dominique A",
  "album": "Sur nos forces motrices",
  "year": 2007,
  "speed": "33T",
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

`speed` vaut `33T` par défaut ou `45T` ; il peut être modifié album par album
ou par lot depuis le menu de sélection. Les albums enregistrés avant l'ajout de
ce champ restent valides et sont considérés comme des 33T.

`owner` est une simple chaîne libre (≤ 60 caractères) : les albums déjà
enregistrés restent valides sans migration, et la liste déroulante de l'interface
est déduite de la collection elle-même. `value_eur` est la moyenne
`(low_eur + high_eur) / 2`, écrite par le serveur ; `source` vaut `ia` pour une
estimation, `manuel` après correction. `analysis` conserve les métadonnées de
reconnaissance.

Garanties d'écriture : verrou exclusif couvrant toute la séquence
lecture-modification-écriture, JSON revalidé, remplacement atomique du fichier,
sauvegarde automatique avant chaque modification
(`var/collections/<uuid>/backups/`, 30 conservées), restauration du dernier état
valide si le JSON est corrompu.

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

Page d'accueil = la collection : recherche instantanée, bascule liste / mosaïque,
curseur de taille des pochettes (80–300 px, mémorisé dans le navigateur), filtre
par propriétaire, action « Ajouter des vinyles ». La barre « Trier et filtrer »
regroupe deux familles de boutons :

- **Trier** : artiste, titre, date d'ajout, valeur. Un clic sur un tri l'active
  dans son sens naturel (artiste et titre croissants ; ajout et valeur
  décroissants), un second clic inverse le sens, signalé par une flèche ↑ ou ↓
  sur le bouton actif. Le tri et le sens sont mémorisés (réglage serveur
  `sort_dir`, ancien `value_dir` encore lu).
- **Filtrer** : « N à valider » et « Non valorisés · N ». Un filtre actif change
  d'aspect (fond accentué et contour) et affiche une croix × qui le retire ;
  un clic sur le bouton lui-même le désactive aussi. Le groupe disparaît quand
  aucun filtre n'est disponible et « Valeur »/« Non valorisés » sont masqués en
  lecture seule. Chaque album se résume à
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
| `GET`/`POST` | `/login` | page de connexion (identifiant + mot de passe) |
| `POST` | `/logout` | déconnexion (CSRF requis) |
| `GET`/`POST` | `/password` | changement de mot de passe (imposé à la première connexion) |
| `GET` | `/admin` | écran d'administration (rôle `admin` uniquement) |
| `GET` | `/api/meta` | fournisseur, paliers, tarifs, compteurs, imports, compte |
| `GET` | `/api/collection` | collection complète + compteurs |
| `POST` | `/api/albums` | ajout manuel d'un album |
| `POST` | `/api/imports` | ouvre un import |
| `POST` | `/api/imports/{id}/photos` | ajoute une photo (champ `photo`) |
| `POST` | `/api/imports/{id}/next` | identifie la photo suivante |
| `GET` | `/api/imports/{id}` | état de l'import |
| `POST` | `/api/imports/{id}/close` | termine l'import |
| `PATCH` | `/api/albums/{id}` | correction / validation / valeurs de marché |
| `POST` | `/api/albums/owner` | affecte un propriétaire à plusieurs albums |
| `POST` | `/api/albums/speed` | affecte un type de disque (`33T` ou `45T`) à plusieurs albums |
| `POST` | `/api/valuation` | valorisation par lots (`ids`, `skip_valued`) ou collection entière (`scope: "collection"`, `offset`, `limit`) |
| `GET` | `/api/usage` | consommation de la collection par catégorie + total général |
| `GET` | `/api/artists/search` | recherche d'artiste (`name`) — MusicBrainz, questions d'homonymie |
| `GET` | `/api/artists/{id}/albums` | discographie d'un artiste (`name` en query, pour le repli) |
| `DELETE` | `/api/albums/{id}` | suppression (album + fichiers) |
| `GET` | `/api/export.csv` | inventaire CSV de la collection (BOM, `;`, 18 colonnes dont `type`) |
| `GET` | `/api/export.json` | données de la collection en JSON (sans médias) |
| `GET` | `/api/backup` | sauvegarde ZIP de la collection (JSON + photos, `?originals=0` pour alléger) |
| `GET` | `/api/account` | informations, stockage et quotas du compte connecté |
| `GET` | `/api/account/usage` | consommation mensuelle et depuis la création (`month=AAAA-MM` facultatif) |
| `PATCH` | `/api/account` | modifie le profil (nom affiché) |
| `GET` | `/api/settings` | propriétaires, catégories, styles et préférences d'affichage |
| `PATCH` | `/api/settings` | modifie ces listes et préférences |
| `POST` | `/api/settings/{owner\|category}/remove` | supprime avec réaffectation facultative des albums |
| `POST` | `/api/restore/check` | analyse une archive (`archive`) et renvoie un rapport + jeton |
| `POST` | `/api/restore/apply` | remplace la collection (`token`, `confirm: "RESTAURER"`) |
| `GET` | `/api/admin/users` | liste des comptes avec profil, stockage, consommation et quotas (rôle `admin`) |
| `POST` | `/api/admin/users` | crée un compte et sa collection (mot de passe temporaire renvoyé) |
| `PATCH` | `/api/admin/users/{id}` | modifie le profil d'un compte |
| `POST` | `/api/admin/users/{id}/active` | active ou désactive un compte |
| `POST` | `/api/admin/users/{id}/password` | génère un nouveau mot de passe temporaire |
| `POST` | `/api/admin/users/{id}/ai` | active ou désactive l'IA pour ce compte |
| `POST` | `/api/admin/users/{id}/quotas` | règle les quotas IA et de stockage du compte |
| `GET` | `/api/admin/overview` | tableau de bord administrateur (totaux, alertes de quotas) |
| `GET` | `/media/{originals\|covers\|thumbs}/{nom}` | images de la collection de la session, servies par PHP |

Toutes les routes `/api/*` et `/media/*` exigent une session valide ; une
demande anonyme reçoit un 401 JSON (ou une redirection vers `/login`). Toute
écriture exige l'en-tête `X-CSRF-Token` (ou le champ `_csrf` des formulaires).
Les identifiants `collection` éventuellement glissés dans la requête sont
ignorés : la collection est toujours celle du compte connecté.

## Sécurité

- comptes individuels : mots de passe hachés (`password_hash`/`password_verify`),
  rôles `admin`/`manager`, aucun compte créé depuis la page de connexion,
  verrouillage temporaire après 8 échecs par identifiant ;
- sessions : cookie `HttpOnly`, `SameSite=Lax`, `Secure` en HTTPS, identifiant
  régénéré à la connexion, invalidation immédiate des sessions à la
  désactivation ou à la réinitialisation du mot de passe (`session_epoch`) ;
- isolation : collection résolue côté serveur (`Context`), chemins centralisés,
  contrôle d'accès sur chaque lecture, écriture, suppression, import, export et
  valorisation, refus des traversées de chemin (`..`, segments inattendus) ;
  l'administrateur ne voit pas les collections privées des autres comptes ;
- images privées servies uniquement par PHP après contrôle de session ;
- réponses privées marquées `Cache-Control: no-store` ; le client vide ses
  données et son stockage local à la déconnexion ;
- écritures JSON verrouillées (`flock`), JSON revalidé et remplacement atomique,
  sauvegardes par collection ;
- clés API hors d'atteinte du navigateur et jamais renvoyées au client ;
- quotas IA contrôlés côté serveur avant chaque appel, avec réservation
  atomique sous verrou ; aucune valeur de quota ni de consommation n'est reçue
  du navigateur ;
- exports et sauvegardes limités à la collection de la session, sans secret ni
  donnée d'un autre compte ; archives de restauration analysées dans `var/tmp/`
  et supprimées après usage (jeton expirant, confirmation `RESTAURER`,
  sauvegarde de sécurité préalable) ;
- extraction ZIP filtrée : entrées plafonnées, refus des chemins absolus, des
  `..`, des fichiers exécutables et des tailles anormales ;
- validation des fichiers envoyés : type réel (`finfo`), dimensions
  (`getimagesize`), taille et nombre de pixels, noms générés côté serveur ;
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
- V3 : rôle vérifié à chaque requête (`Permissions::roleFor` côté serveur), refus
  d'écriture pour un lecteur (`Context::assertWrite`), sélection de collection
  contrôlée (`Auth::selectCollection`), invitations et jetons à usage unique
  stockés hachés, adresse e-mail unique et vérifiée, aucune inscription
  publique ; les liens des e-mails sont limités à `http(s)` et échappés ;
  l'envoi SMTP est journalisé sans les identifiants ; un changement de mot de
  passe ou une désactivation invalide les sessions (`session_epoch`) et les
  jetons en cours de validité (`Tokens::invalidate`).

## Limites connues

- une centaine de vinyles visés : la collection entière est chargée en mémoire,
  au-delà de quelques milliers d'albums il faudrait paginer ;
- la discographie dépend de MusicBrainz : pas de genres pour certains artistes,
  pochettes souvent absentes, réponses parfois partielles (503) — sans impact
  sur la saisie manuelle, qui reste toujours possible.
- multi-utilisateur (V2/V3) : pas d'inscription publique ni de connexion Google,
  pas de paiement des consommations IA ; partage en lecture seule uniquement
  (pas d'édition collaborative) ; une seule collection créée par compte
  (plusieurs collections consultables possibles via invitation) ; la clé API
  reste commune et côté serveur. Les coûts affichés sont
  des **estimations** calculées à partir des tarifs configurés et des tokens
  retournés par l'API, pas des montants réellement facturés ;
- les sauvegardes médias (`bin/backup-media.php`) et les sauvegardes JSON par
  écriture ne remplacent pas une sauvegarde externe : elles reposent sur le
  même disque mutualisé et restent à compléter par une copie hors site ;
- l'extraction ZIP de repli (`app/Unzip.php`, utilisée lorsque l'extension PHP
  `zip` est absente) ne gère pas les archives ZIP64 (> 4 Go) ni les archives
  chiffrées ;
- la valorisation ne s'appuie que sur l'artiste, le titre et l'année : le
  pressage et l'état du disque ne sont pas connus, la fourchette reste
  indicative et ne distingue pas les éditions rares ;
- le recadrage automatique peut échouer ou dériver : une photo prise sur un fond
  qui a la même couleur que la pochette, une scène chargée sans contour net ou
  une pochette très inclinée ne permettent pas de détecter un quadrilatère
  fiable. Le cadre manuel prend alors le relais. La détection n'utilise qu'une
  image réduite à 420 px, ce qui la rend rapide mais moins précise sur les
  contours flous ; l'image recadrée est plafonnée à 1200 px comme les pochettes.
