#!/usr/bin/env bash
# Crea il pacchetto di rilascio dist/app-booking-<VERSION>.zip, da caricare via FTP sull'hosting.
# Il progetto viene copiato in una cartella temporanea, le dipendenze di produzione installate lì
# (PHPMailer, niente strumenti di sviluppo) e lo zip contiene i file direttamente alla radice,
# più una cartella data/ vuota protetta da .htaccess.
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
VERSION="$(tr -d '[:space:]' < "$ROOT/VERSION")"
if [[ ! "$VERSION" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]]; then
    echo "VERSION non valida: '$VERSION'" >&2
    exit 1
fi
for cmd in composer rsync zip unzip; do
    command -v "$cmd" >/dev/null 2>&1 || { echo "Comando mancante: $cmd" >&2; exit 1; }
done

WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT
APP="$WORK/app-booking"
OUT_DIR="$ROOT/dist"
OUT="$OUT_DIR/app-booking-$VERSION.zip"

echo "Copio il progetto in $APP"
rsync -a \
    --exclude='/tests/' \
    --exclude='/docs/superpowers/' \
    --exclude='/data/' \
    --exclude='/dist/' \
    --exclude='.git*' \
    --exclude='/bin/dev-*' \
    --exclude='/phpunit.xml' \
    --exclude='node_modules/' \
    --exclude='/vendor/' \
    --exclude='/.superpowers/' \
    --exclude='/.phpunit.cache/' \
    --exclude='/.phpunit.result.cache' \
    "$ROOT/" "$APP/"

echo "Installo le dipendenze di produzione"
(cd "$APP" && composer install --no-dev --optimize-autoloader --prefer-dist --no-interaction --no-progress --quiet)
# Se composer ha dovuto clonare un pacchetto (archivio non scaricabile) restano .git, test ed esempi:
# nel pacchetto vanno solo i sorgenti.
find "$APP/vendor" -mindepth 3 \( -name '.git*' -o -name '.phan' -o -name 'test' -o -name 'tests' -o -name 'examples' \
    -o -name 'phpunit.xml*' -o -name 'get_oauth_token.php' \) -prune -exec rm -rf {} +

mkdir -p "$APP/data"
printf '%s\n' '# Configurazione, caricamenti e registri: nessun file di questa cartella è raggiungibile dal web.' 'Require all denied' > "$APP/data/.htaccess"

mkdir -p "$OUT_DIR"
rm -f "$OUT"
(cd "$APP" && zip -q -r -X "$WORK/release.zip" .)
mv "$WORK/release.zip" "$OUT"

# Controllo finale: niente test, strumenti di sviluppo o configurazioni locali nel pacchetto.
LISTING="$(unzip -Z1 "$OUT")"
FORBIDDEN='(^|/)(tests/|\.git)|^(docs/superpowers/|dist/|\.superpowers/|bin/dev-|data/config\.php)|phpunit'
if grep -qE "$FORBIDDEN" <<< "$LISTING"; then
    echo "Il pacchetto contiene file che non dovrebbero esserci:" >&2
    grep -E "$FORBIDDEN" <<< "$LISTING" >&2
    exit 1
fi
for required in index.php .htaccess vendor/autoload.php vendor/phpmailer/phpmailer/src/PHPMailer.php data/.htaccess migrations/001_schema.sql; do
    grep -qxF "$required" <<< "$LISTING" || { echo "Manca nel pacchetto: $required" >&2; exit 1; }
done

echo "Pacchetto creato: $OUT ($(du -h "$OUT" | cut -f1))"
