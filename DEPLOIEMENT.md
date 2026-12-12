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

```
<racine du site>/
├── public/            ← seule partie exposée (racine web)
│   ├── index.php
│   ├── .htaccess
│   └── assets/
├── app/               ← code, hors racine web
├── config/
│   ├── config.example.php
│   └── config.php     ← configuration réelle, à créer sur le serveur
├── bin/               ← outils, jamais appelés par le web
├── deploy/            ← modèles .htaccess et .user.ini
└── var/               ← données, photos, journaux (créé au besoin)
```

**Ne pas téléverser** : `var/`, `config/config.php`, `.git`.

## 3. Répertoire racine du site

Deux cas, selon ce que propose l'hébergement :

1. **La racine du site peut être réglée sur `public`** (recommandé, c'est le cas
   chez Infomaniak dans *Site* → *Répertoire racine*). Rien d'autre à faire :
   `app/`, `config/` et `var/` sont alors hors du répertoire web.
2. **La racine du site ne peut pas être changée** : copier
   `deploy/root.htaccess` à la racine du site sous le nom `.htaccess`. Il interdit
   l'accès aux dossiers privés et sert tout depuis `public/`.

Vérifier ensuite que `https://exemple.ch/app/Api.php` et
`https://exemple.ch/config/config.php` répondent **403** ou **404**, jamais le
contenu du fichier.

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
5. `https://exemple.ch/var/logs/app.log` répond 403 ou 404.
6. Recharger la page : la collection est toujours là (écriture JSON effective).

En cas de page blanche : consulter `var/logs/app.log` puis passer
`'debug' => true` dans `config/config.php` pour afficher l'erreur.

## 9. Mise à jour

Téléverser uniquement les fichiers modifiés (`mirror -R` sans `--delete` ne
touche pas à `var/`). Ne jamais écraser `config/config.php` ni `var/`.

Après une modification du CSS ou du JS, `View::asset()` ajoute automatiquement
`?v=<date du fichier>` : aucun cache à purger.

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
