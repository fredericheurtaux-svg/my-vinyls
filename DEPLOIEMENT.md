# Déploiement sur Infomaniak (mutualisé)

Aucune base de données, aucun service tiers, aucun processus permanent : un
simple hébergement PHP suffit. Le site professionnel déjà hébergé n'est pas
concerné — cette application vit dans son propre répertoire et ne consomme que
PHP.

## 1. Prérequis sur l'hébergement

Dans le manager Infomaniak → *Hébergement* → *Site* → *PHP* :

- **version PHP 8.2 ou plus récente** ;
- extensions actives (panneau *Extensions*) : `gd`, `curl`, `json`, `mbstring`,
  `fileinfo`, `session`, `exif`, `intl`, `zip`, `openssl` ;
- `zip` et `intl` sont facultatifs mais recommandés (exports et sauvegardes ZIP,
  accents). En l'absence de `ZipArchive`, l'export et la restauration utilisent
  un lecteur/écrivain ZIP PHP interne (`app/Zip.php`, `app/Unzip.php`), plus
  lent et limité aux archives de moins de 4 Go.

`openssl` n'est utile que pour l'envoi SMTP chiffré (V3) ; sans lui, les
invitations et les réinitialisations de mot de passe restent enregistrées mais
aucun e-mail ne part. `imagick` n'est pas nécessaire. Si `gd` manquait,
l'application refuserait les images avec un message explicite plutôt que
d'échouer silencieusement.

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
├── vendor/              ← PHPMailer embarqué (V3, aucun Composer requis)
└── var/                 ← données privées, photos, journaux (jamais téléversé)
    ├── users.json              comptes (hachages bcrypt, rôles, états, e-mail)
    ├── collections.json        collections et associations compte ↔ collection
    ├── permissions.json        V3 : droits par collection (manager / reader)
    ├── invitations.json        V3 : invitations en attente ou traitées
    ├── tokens.json             V3 : jetons hachés (vérification, mot de passe)
    ├── security/               tentatives de connexion (var/security/attempts.json)
    ├── data/                   cache MusicBrainz, imports
    ├── logs/                   journaux PHP et application
    └── collections/<uuid>/     une par collection
        ├── albums.json
        ├── settings.json
        ├── usage.json
        ├── backups/            versions successives des JSON
        ├── imports/
        └── media/{originals,covers,thumbs}/
```

**Ne pas téléverser** : `var/`, `config/config.php`, `.git`.

Les médias étant désormais stockés par collection, l'ancien `var/data/`
(`collection.json`, `usage.json`, `imports/`, `backups/`) et l'ancien `var/media/`
ne servent plus qu'à la migration (section 9) ; ils restent ignorés par le
`.htaccess` racine.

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
`.htaccess`, `config/config.php`, `var/users.json` ou
`var/collections/<uuid>/albums.json` seraient téléchargeables. Les identifiants
d'albums et les images ne sont servis que par `index.php`, après contrôle de
session et de collection.

Contrôles à faire une fois en ligne — chacun doit répondre **403** ou **404**,
jamais le contenu du fichier :

- `https://exemple.ch/config/config.php`
- `https://exemple.ch/config/config.example.php`
- `https://exemple.ch/app/Api.php`
- `https://exemple.ch/var/users.json`
- `https://exemple.ch/var/collections.json`
- `https://exemple.ch/var/security/attempts.json`
- `https://exemple.ch/var/collections/<uuid>/albums.json`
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

Le même envoi se fait en une commande avec `bin/deploy.sh`, qui applique ces
exclusions et sait ne téléverser qu'un fichier après un correctif :

```bash
export SITE='exemple.ch' USER='moncompte' PASS='mon-mot-de-passe-sftp' REMOTE='/sites/exemple.ch'
./bin/deploy.sh                     # miroir complet
./bin/deploy.sh --only index.php    # un seul fichier (répétable)
./bin/deploy.sh --dry-run           # montre le script lftp sans se connecter
./bin/deploy.sh --check             # contrôle HTTP : /login 200, /share 302 (jamais 500)
```

Pour ne pas saisir les identifiants à chaque fois, les copier une fois dans
`.env.deploy` à la racine (fichier ignoré par git, modèle dans `.env.deploy.example`) :

```bash
cp .env.deploy.example .env.deploy   # puis renseigner USER et PASS
./bin/deploy.sh --only index.php
```

`var/` est exclu : il doit rester intact d'un déploiement à l'autre (comptes,
collections, données et photos). `config/config.php` est exclu aussi : la
configuration du serveur (clé API, `auth.password_hash` utilisé seulement par la
migration) est créée une seule fois, à la main. Les `.htaccess` des sous-dossiers
sont dans Git ; vérifier leur présence après un premier déploiement.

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

Le hash du mot de passe administrateur (utilisé par la migration V1) se génère
en local :

```bash
php bin/password.php "mon mot de passe de production"
```

Une fois la migration effectuée, les mots de passe vivent dans
`var/users.json` : `auth.password_hash` n'est plus relu par l'application
(seulement par `bin/migrate-v1.php`). Les comptes suivants sont créés depuis
`/admin` ; leur mot de passe temporaire est affiché une seule fois et doit être
changé à la première connexion.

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

L'application crée elle-même `var`, `var/collections`, `var/security`,
`var/data`, `var/logs`, `var/tmp` et, pour chaque collection, `backups/`,
`imports/` et `media/{originals,covers,thumbs}` (droits `0775`). Si les droits ne
le permettent pas :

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

1. `https://exemple.ch/` redirige vers `/login` : l'écran de connexion s'affiche.
2. Se connecter avec le compte administrateur, la collection s'affiche.
3. `https://exemple.ch/api/collection` et `https://exemple.ch/api/export.csv`
   renvoient un 401 JSON sans session (avec la session, ils renvoient les
   données ou le CSV de la collection).
4. Menu burger → *Administration* : créer un second compte, noter le mot de
   passe temporaire, se déconnecter, se reconnecter avec ce compte → le
   changement de mot de passe est imposé. Vérifier que ce compte ne voit aucun
   album du premier, que `/admin` lui répond 403 et qu'une image de la première
   collection répond 401/403/404 via `/media/...`.
5. Les URL privées de la section 3 répondent 403 ou 404.
6. *Ajouter des vinyles* → une photo → l'album est identifié et son coût
   apparaît dans le bloc **Diagnostic** (compté dans `usage.json` de la
   collection).
7. Le flux vidéo est arrêté après la prise de vue et le recadrage se fait dans
   le navigateur sans appel externe.
8. Recharger la page : la collection est toujours là (écriture JSON effective).
9. Menu burger → *Valoriser la sélection* : disponible seulement après avoir
   sélectionné des albums ; le traitement demande confirmation et enregistre les
   fourchettes au fil de l'eau.
10. Modifier un vinyle → bouton loupe à côté du champ **Album** : la discographie
    de l'artiste doit s'afficher. Si elle reste sur « Chargement de la
    discographie… » ou affiche une erreur, vérifier le `User-Agent` MusicBrainz
    puis `var/data/discography-cache.json`. Le quota d'un appel par seconde rend
    la première requête lente (5 à 10 s sur une discographie volumineuse) ; les
    suivantes sont servies par le cache.
11. *Ajouter des vinyles* → *Prendre une photo* (ou une photo unique de la
    galerie) : l'écran **Cadrer la pochette** s'ouvre avec le contour détecté, la
    loupe et l'aperçu carré ; *Sans recadrage* transmet la photo d'origine. Rien
    n'est à configurer côté serveur : `assets/crop.js` est un fichier statique
    chargé comme `app.js`, sans bibliothèque ni appel externe.
12. V3 — *Partage* (`/share`) : inviter une adresse de test, ouvrir le lien
    reçu (dans la boîte d'envoi ou dans `var/logs/app.log` si le SMTP est
    désactivé), créer le compte invité, puis vérifier qu'il voit la collection
    avec le badge « Lecture seule » et que toute action d'écriture (ajout,
    modification, import, valorisation, réglages) est refusée en HTTP 403
    `reason=read_only`. Vérifier `/api/collection/select` avec l'UUID d'une
    collection non autorisée : 403/404.
13. V3 — *Mot de passe oublié* (`/forgot`) : la réponse est identique pour une
    adresse connue ou inconnue ; avec une adresse vérifiée, le lien `/reset`
    fonctionne une seule fois puis expire après `reset_minutes`.
14. V3 — vérifier que `/media/...` d'une collection partagée reste servi au
    lecteur autorisé, mais refuse un compte sans droit ; vérifier que
    `var/permissions.json`, `var/invitations.json` et `var/tokens.json`
    répondent 403/404 en HTTP (comme le reste de `var/`).

En cas de page blanche : consulter `var/logs/app.log` et `var/logs/php.log` (les
erreurs ne sont jamais affichées en production), puis passer `'debug' => true`
dans `config/config.php` pour afficher l'erreur le temps du diagnostic.

### Diagnostic automatique

`php bin/doctor.php` (en SSH, depuis la racine du site) vérifie en une fois :
version de PHP, extensions, `base_path`, existence et droits d'écriture des
dossiers privés, comptes et collections, administrateur actif, tentatives de
connexion verrouillées, écriture réelle d'une session PHP, détection HTTPS et
présence de la clé API (jamais affichée). Le script n'écrit rien dans les
données ; il sort avec le code 1 si un contrôle bloquant échoue.

Les refus de connexion sont journalisés dans `var/logs/app.log` :
`WARN Connexion refusée {"login":"…","raison":"mot de passe incorrect|compte inconnu|compte désactivé|collection introuvable"}`
puis, en cas de succès, `INFO Connexion réussie {"login":"…","collection":"…"}`.
Si le journal montre une connexion réussie suivie d'un retour à `/login`, la
session PHP n'est pas conservée (voir « Écriture de session » dans le
diagnostic).

## 9. Mise à jour

Téléverser uniquement les fichiers modifiés (`mirror -R` sans `--delete` ne
touche pas à `var/`). Ne jamais écraser `config/config.php` ni `var/`.

Après une modification du CSS ou du JS, `View::asset()` ajoute automatiquement
`?v=<date du fichier>` : aucun cache à purger.

### Mises à jour antérieures (sans migration)

Aucune migration de données n'a été nécessaire pour le propriétaire (`owner`), la
valorisation (`market`) ni la discographie (`musicbrainz_id`) : les albums
existants restent lisibles, les champs manquants sont simplement vides. Le
recadrage des pochettes est purement frontal : `assets/crop.js`, son bloc CSS
dans `assets/styles.css`, `<script>` dans `app/Views/app.php` et l'intégration
dans `assets/app.js`.

Le cache de discographie (`var/data/discography-cache.json`) est un simple
fichier jetable : le supprimer ne coûte qu'un nouvel appel MusicBrainz. Si le
bloc `musicbrainz` manque dans `config/config.php`, la fonctionnalité de
recherche d'albums est la seule à en souffrir ; le reste de l'application
fonctionne.

### Évolution V1 — multi-collections

Fichiers nouveaux ou modifiés : `index.php`, `app/{Auth,Store,Config,Response,Media,Import,Api,Usage}.php`,
`app/{Admin,Collections,Context,Users}.php` (nouveaux), `app/Views/{app,login,admin,password}.php`,
`assets/{app.js,admin.js,styles.css}`, `bin/{migrate-v1.php,verify.php,test.php}`,
`config/config.example.php`, `README.md`, `DEPLOIEMENT.md`. Aucun changement de
`.htaccess` racine n'est requis ; `var/.htaccess` continue de bloquer `var/`.

### Procédure de migration V1

À exécuter **sur le serveur**, en SSH ou via le terminal Infomaniak, depuis la
racine de l'application. La migration est reproductible : une seconde exécution
avec `--apply` s'arrête sans rien écraser.

**Sans `var/users.json`, aucune connexion n'est possible** : la V1 authentifie
uniquement les comptes de ce fichier, créé par la migration. La page de
connexion l'indique désormais (HTTP 503) et `php bin/doctor.php` signale
`FAIL Comptes`. Vérifier dans l'ordre :

```bash
php bin/doctor.php
php bin/migrate-v1.php --login=fred --name="Frédéric" --collection="Ma collection"
```

1. **Sauvegarder** `var/` et `config/config.php` (copie locale ou archive).
   La migration crée aussi sa propre sauvegarde dans
   `var/backups/migration-<horodatage>/` (`MANIFEST.json` + anciens fichiers).
2. Vérifier que `config/config.php` contient bien `auth.password_hash` (hash du
   mot de passe administrateur, généré avec `php bin/password.php`). C'est ce
   hash qui devient celui du compte administrateur.
3. **Simulation** (aucune écriture) :

   ```bash
   php bin/migrate-v1.php --login=fred --name="Frédéric" --collection="Ma collection"
   ```

4. **Exécution** :

   ```bash
   php bin/migrate-v1.php --apply --login=fred --name="Frédéric" --collection="Ma collection"
   ```

   La commande crée `var/users.json` (compte `fred`, rôle `admin`) et
   `var/collections.json`, génère un UUID de collection, déplace
   `var/data/collection.json` → `var/collections/<uuid>/albums.json`,
   `var/data/usage.json` → `var/collections/<uuid>/usage.json` et
   `var/media/{originals,covers,thumbs}` → `var/collections/<uuid>/media/...`.
   Les identifiants d'albums, propriétaires, catégories, valorisations et
   statistiques sont conservés tels quels ; les URL d'images restent
   `/media/...` (servies par PHP après authentification).
5. Se connecter sur `/` avec `fred` et le mot de passe correspondant à
   `auth.password_hash`. La collection est là, les pochettes s'affichent.
6. Créer les comptes des amis depuis `/admin`.

**Retour arrière** : `php bin/migrate-v1.php --rollback=<horodatage>` restaure
`var/data/` et `var/media/` depuis `var/backups/migration-<horodatage>/` et
supprime `var/users.json`/`var/collections.json`. Il est refusé dès qu'une autre
collection a été créée (pour ne pas détruire de données). Remettre ensuite les
fichiers PHP de la version précédente.

### Évolution V2 — quotas, statistiques, exports, restauration

Fichiers nouveaux : `app/{Account,Export,Quota,QuotaExceeded,Restore,Settings,Zip,Unzip}.php`,
`bin/{migrate-v2.php,backup-media.php}`. Fichiers modifiés : `index.php`,
`app/{Admin,Api,Collections,Context,Import,Media,Pricing,Recognition,Store,Usage,Users,Valuation}.php`,
`app/Views/{admin,app}.php`, `assets/{admin.js,app.js,styles.css}`, `bin/{doctor.php,test.php}`,
`config/config.example.php`. Aucune dépendance nouvelle : les archives ZIP
utilisent `ZipArchive` si l'extension `zip` est active, sinon les classes
internes `Zip`/`Unzip` (stockage ou Deflate via `zlib`).

**Configuration** : ajouter à `config/config.php` les blocs présents dans
`config/config.example.php` — `auth.min_password_length`, `ai.pricing`
(`usd_to_eur` + `models` pour le calcul des coûts), `quotas` (`defaults`,
`recognition_eur`, `valuation_album_eur`) et `storage.keep_media_backups`. Les
blocs absents ne bloquent pas : `Pricing` et `Quota` retombent sur leurs
valeurs par défaut internes, mais les tarifs doivent être mis à jour à la main
si DeepSeek change sa grille.

**Migration des données V1 → V2** (idempotente, sans écraser l'existant) :

```bash
php bin/doctor.php                     # vérifier extensions et dossiers
php bin/migrate-v2.php                 # simulation, aucune écriture
php bin/migrate-v2.php --apply         # applique, après sauvegarde préalable
php bin/migrate-v2.php --rollback=<id> # restaure la sauvegarde <id>
```

Elle complète `var/users.json` (quotas par défaut, préférences de résolution),
chaque `settings.json` (propriétaires, catégories, styles, affichage) et chaque
`usage.json` (statistiques mensuelles et cumulées, reconnaissance et
valorisation séparées). Les albums, médias, comptes et mots de passe ne sont
jamais touchés. La sauvegarde préalable est écrite sous
`var/backups/migration-v2-<horodatage>/` avec un manifeste. La migration
s'annule d'elle-même si une vérification échoue.

**Sauvegarde périodique des médias** (facultative, sans processus permanent).
Compatible avec le planificateur Infomaniak (cron) ou une tâche locale si le
site est synchronisé :

```bash
php bin/backup-media.php --dry-run                # liste ce qui serait archivé
php bin/backup-media.php                          # archive chaque collection modifiée
php bin/backup-media.php --no-originals           # sans les originaux (plus léger)
```

Les archives sont écrites sous `var/backups/media/<uuid>/`, la rotation
conservant `storage.keep_media_backups` archives (2 par défaut, `--keep=<n>`
pour ponctuer). Un verrou `flock` empêche deux exécutions simultanées. Exemple
de ligne crontab Infomaniak (tous les dimanches à 3 h) :

```cron
0 3 * * 0 cd /home/<compte>/sites/<site> && php bin/backup-media.php >> var/logs/backup-media.log 2>&1
```

**Dossiers à prévoir** : `var/backups/` (migration V1/V2, archives médias) et
`var/tmp/` (exports et restauration en transit, vidés après usage) doivent être
inscriptibles ; `bin/doctor.php` les contrôle et vérifie aussi la présence de
l'extension `zip`.

### Évolution V3 — partage en lecture seule, invitations, e-mails

Fichiers nouveaux : `app/{Permissions,Invitations,Tokens,Mail,ReadOnlyException}.php`,
`app/Views/{forgot,reset,verify,invitation,share}.php`, `assets/share.js`,
`vendor/phpmailer/` (PHPMailer 6.9.3, licence LGPL, embarqué sans Composer),
`bin/migrate-v3.php`. Fichiers modifiés : `index.php`, `app/{Account,Admin,Api,Auth,Context,Store,Users}.php`,
`app/Views/{app,login}.php`, `assets/{app.js,admin.js,styles.css}`,
`bin/{doctor.php,verify.php,test.php}`, `config/config.example.php`.
**`vendor/` doit être téléversé** : il n'y a ni Composer ni installation de
dépendance sur l'hébergement mutualisé.

**Configuration de l'envoi d'e-mails** (`config/config.php`, bloc `mail`) —
jamais dans le dépôt. Exemple avec un compte de messagerie Infomaniak
(`Mon adresse` → *Messagerie* → *Configuration IMAP/SMTP*) :

```php
'mail' => [
    'transport' => 'auto',          // 'auto' | 'smtp' (forcé) | 'null' (aucun envoi réel)
    'host'      => 'smtp.infomaniak.com',
    'port'      => 465,
    'secure'    => 'ssl',           // 'ssl' (465), 'tls' (587) ou ''
    'username'  => 'no-reply@exemple.ch',   // adresse complète du compte SMTP
    'password'  => 'mot-de-passe-du-compte-smtp',
    'from'      => [
        'address' => 'no-reply@exemple.ch', // doit appartenir au domaine expéditeur
        'name'    => 'Mes vinyles',
    ],
    'reply_to'  => '',              // facultatif
    'public_url' => 'https://exemple.ch',   // URL des liens des e-mails
    'timeout'   => 15,
],
'security' => [
    'invitation_hours' => 48,
    'reset_minutes'    => 30,
    'verify_hours'     => 48,
],
```

Tant que `transport` vaut `null`, ou que `host`/`from.address` restent vides,
les messages sont écrits dans `var/logs/app.log` sans être envoyés : les liens
d'invitation et de réinitialisation y sont lisibles pour un test. En production,
renseigner un compte SMTP du domaine et vérifier l'envoi réel avec une adresse
externe. `public_url` doit être en **HTTPS** et sans barre finale.

**Migration des données V1/V2 → V3** (idempotente, sans écraser l'existant) :

```bash
php bin/doctor.php                     # extensions, dossiers, transport e-mail
php bin/migrate-v3.php                 # simulation, aucune écriture
php bin/migrate-v3.php --apply         # applique, après sauvegarde préalable
php bin/migrate-v3.php --rollback=<id> # restaure la sauvegarde <id>
```

Elle crée `var/permissions.json` (un droit `manager` pour chaque collection
existante), ajoute `email`/`email_verified_at` aux comptes qui possèdent déjà
une adresse, et initialise `invitations.json` et `tokens.json`. Aucun album,
média, mot de passe ni quota n'est modifié ; relancée, elle ne change plus rien.

**Dossiers à prévoir** : `var/backups/migration-v3-<horodatage>/` en cas de
migration ; `bin/doctor.php` vérifie aussi `vendor/phpmailer/`, la présence de
`openssl` et la configuration du transport e-mail.

## 10. Sauvegarde et restauration

- depuis l'interface, bouton *Sauvegarde* : archive ZIP des données et des
  photos de **la collection connectée** (`albums.json` et `media/`), à
  télécharger et conserver hors ligne ;
- côté serveur, `var/collections/<uuid>/backups/` contient les 30 dernières
  versions de chaque JSON de la collection (une sauvegarde automatique précède
  chaque modification) ;
- les fichiers globaux `var/users.json`, `var/collections.json` et
  `var/security/attempts.json` sont à inclure dans les sauvegardes serveur
  (comptes, rôles, associations) ; sans eux, les collections restent sur le
  disque mais plus aucun compte ne peut s'y connecter ;
- restauration : remettre `albums.json`, `usage.json`, `settings.json` dans
  `var/collections/<uuid>/` et `media/` dans `var/collections/<uuid>/media/`,
  ou utiliser la sauvegarde ZIP. Aucun schéma à migrer.

Depuis la V2, chaque utilisateur peut en outre, depuis « Mon compte » :

- **exporter** sa collection à la demande en CSV (inventaire), JSON (données
  brutes) ou ZIP (JSON + réglages + médias, originaux facultatifs). Le ZIP ne
  contient aucune clé API, aucun mot de passe ni donnée d'un autre compte ; les
  fichiers temporaires de `var/tmp/` sont supprimés après envoi ;
- **restaurer** une sauvegarde ZIP compatible : format et version vérifiés,
  structure JSON contrôlée, chemins des entrées filtrés (pas de `../`, pas de
  fichiers exécutables, tailles plafonnées), nombre d'albums annoncé, saisie
  de `RESTAURER` pour confirmer. Une sauvegarde de sécurité de la collection
  courante est écrite dans `var/collections/<uuid>/backups/` avant
  remplacement ; en cas d'échec, la collection précédente reste intacte. La
  restauration ne touche jamais aux comptes, rôles, quotas ni autorisations.

Les sauvegardes JSON automatiques (les `storage.keep_backups` dernières
versions de chaque fichier) restent locales à chaque collection ; les archives
médias sont produites par `bin/backup-media.php` (voir §9). Pour une sauvegarde
externe, télécharger régulièrement les ZIP depuis l'interface ou copier `var/`
par SFTP/rsync ; une tâche cron Infomaniak peut aussi lancer
`bin/backup-media.php` (voir §9).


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

Depuis la V1, chaque collection possède son propre journal
`var/collections/<uuid>/usage.json` : importations, valorisations, tokens et
coûts estimés sont comptés séparément par collection, la clé API restant commune
et stockée côté serveur. L'administrateur peut désactiver les fonctionnalités IA
pour un compte depuis `/admin` (les appels sont alors refusés pour ce compte).

La V2 individualise en plus des **quotas** par compte (`var/users.json`) :
reconnaissances par mois, albums valorisés par mois, budget mensuel estimé en
euros, limite de stockage en mégaoctets (volume seul, sans valorisation en
devise), autorisation par fonctionnalité et option « sans limite ». Ils sont vérifiés côté serveur avant chaque appel et réservés de façon
atomique sous verrou pour couvrir les requêtes simultanées ; un dépassement
renvoie un message explicite sans bloquer l'ajout manuel ni la consultation. Les
compteurs mensuels repartent seuls au changement de mois, sans tâche planifiée.
Les coûts affichés sont des **estimations** calculées à partir de la grille
`ai.pricing` et des tokens réellement retournés par l'API : ils ne constituent
pas un relevé de facturation.

Pour ajuster les tarifs sans toucher au code, modifier `ai.pricing.models`
(prix par million de tokens, heures pleines et creuses) et
`ai.pricing.usd_to_eur` dans `config/config.php`. Les coûts forfaitaires de
réservation (`quotas.recognition_eur`, `quotas.valuation_album_eur`) ne servent
qu'à contrôler le plafond budgétaire avant l'appel.
