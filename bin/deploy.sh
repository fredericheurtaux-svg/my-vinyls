#!/usr/bin/env bash
# Déploiement SFTP vers l'hébergement mutualisé (lftp requis : brew install lftp).
#
# Usage :
#   SITE=vinyles.example.ch USER=compte PASS='secret' REMOTE=/sites/vinyles.example.ch \
#     ./bin/deploy.sh                      # miroir complet (var/ et config/config.php exclus)
#   ... ./bin/deploy.sh --only index.php   # un seul fichier (répétable)
#   ... ./bin/deploy.sh --dry-run          # affiche le script lftp sans se connecter
#   ... ./bin/deploy.sh --check            # contrôle HTTP seul (login, share) puis sort
#                                          # (hôte contrôlé : CHECK_HOST, défaut vinyles.heurtaux.me)
#
# Les variables SITE/USER/PASS/REMOTE peuvent aussi être placées dans
# .env.deploy à la racine (fichier ignoré par git) au lieu d'être saisies.
#
# var/ et config/config.php ne sont jamais envoyés : ils contiennent les comptes,
# les collections, les photos et les secrets, et doivent rester intacts.
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"

# Identifiants locaux non versionnés (voir .env.deploy.example).
if [ -f "$ROOT/.env.deploy" ]; then
    # shellcheck disable=SC1091
    . "$ROOT/.env.deploy"
fi

SITE="${SITE:-}"
REMOTE="${REMOTE:-/}"

DRY_RUN=0
CHECK=0
ONLY_COUNT=0
ONLY=()

while [ $# -gt 0 ]; do
    case "$1" in
        --only)
            [ $# -ge 2 ] || { echo "--only attend un chemin relatif" >&2; exit 2; }
            ONLY+=("${2#./}")
            ONLY_COUNT=$((ONLY_COUNT + 1))
            shift 2
            ;;
        --dry-run)
            DRY_RUN=1
            shift
            ;;
        --check)
            CHECK=1
            shift
            ;;
        -h|--help)
            sed -n '2,14p' "${BASH_SOURCE[0]}" | sed 's/^# \{0,1\}//'
            exit 0
            ;;
        *)
            echo "Option inconnue : $1" >&2
            exit 2
            ;;
    esac
done

[ -n "$SITE" ] || { echo "SITE manquant (domaine Infomaniak)" >&2; exit 1; }

if [ "$CHECK" -eq 1 ]; then
    if [ "$ONLY_COUNT" -ne 0 ]; then
        echo "--check ne se combine pas avec --only" >&2
        exit 2
    fi
    host="${CHECK_HOST:-vinyles.heurtaux.me}"
    for path in /login /share; do
        code="$(curl -s -o /dev/null -w '%{http_code}' -m 15 "https://$host$path" || echo 000)"
        echo "$path -> HTTP $code"
        case "$code" in
            200|302) ;;
            *) echo "Contrôle KO sur $path (500 : voir var/logs/app.log sur le serveur)" >&2; exit 1 ;;
        esac
    done
    exit 0
fi

for file in ${ONLY[@]+"${ONLY[@]}"}; do
    if [ ! -f "$ROOT/$file" ]; then
        echo "Fichier introuvable : $file" >&2
        exit 1
    fi
    case "$file" in
        var/*|config/config.php)
            echo "Refusé : $file ne doit pas être téléversé" >&2
            exit 1
            ;;
    esac
done

SCRIPT="$(mktemp)"
trap 'rm -f "$SCRIPT"' EXIT

{
    echo "set sftp:auto-confirm yes"
    echo "set mirror:use-pget-n 4"
    echo "set net:timeout 20"
    echo "set net:max-retries 2"
    echo "lcd \"$ROOT\""
    if [ "$ONLY_COUNT" -eq 0 ]; then
        echo "mirror -R --verbose \\"
        echo "  --exclude-glob .git \\"
        echo "  --exclude-glob .DS_Store \\"
        echo "  --exclude-glob '*.log' \\"
        echo "  --exclude-glob \"var/**\" \\"
        echo "  --exclude-glob \"config/config.php\" \\"
        echo "  . \"$REMOTE\""
    else
        for file in ${ONLY[@]+"${ONLY[@]}"}; do
            dir="$(dirname "$file")"
            [ "$dir" = "." ] || echo "mkdir -p -f \"$REMOTE/$dir\""
            echo "put \"$file\" -o \"$REMOTE/$file\""
        done
    fi
    echo "bye"
} > "$SCRIPT"

if [ "$DRY_RUN" -eq 1 ]; then
    cat "$SCRIPT"
    exit 0
fi

[ -n "${USER:-}" ] || { echo "USER manquant (compte SFTP)" >&2; exit 1; }
[ -n "${PASS:-}" ] || { echo "PASS manquant (mot de passe SFTP)" >&2; exit 1; }

if ! command -v lftp >/dev/null 2>&1; then
    for candidate in /opt/homebrew/bin/lftp /usr/local/bin/lftp; do
        [ -x "$candidate" ] && PATH="${candidate%/*}:$PATH"
    done
fi
if ! command -v lftp >/dev/null 2>&1; then
    echo "lftp introuvable. Installez-le : brew install lftp" >&2
    exit 1
fi

lftp -u "$USER","$PASS" "$SITE" < "$SCRIPT"
