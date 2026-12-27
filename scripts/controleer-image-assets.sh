#!/usr/bin/env bash
set -euo pipefail

# scripts/controleer-image-assets.sh
# Controleert of een productie-image alle bestanden bevat die het Filament-paneel laadt.
# De bestanden staan niet in git; ontbreken ze in het image, dan is /admin kaal en geeft
# elke component een Alpine-fout, terwijl build en tests groen zijn.
#
# De container start met zijn eigen entrypoint, zonder .env, volume of netwerk en met een
# tijdelijke SQLite-database. public/ onder /var/www/html gaat vooraf leeg, zodat meetelt wat
# de entrypoint er bij een boot neerzet en niet wat er toevallig al stond.
#
# Gebruik: scripts/controleer-image-assets.sh <image>
# Exit 0: alles aanwezig. Exit 1: er ontbreekt iets, of de container start niet.

if [[ $# -ne 1 ]]; then
  echo "Gebruik: $0 <image>" >&2
  exit 64
fi

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
APP_KEY="base64:$(head -c 32 /dev/urandom | base64)"

# Draait in de container, na de entrypoint en dus als www-data. De migraties krijgen geen
# stdin, want daar komt het PHP-script op binnen.
CONTROLE='touch /tmp/controle.sqlite && php artisan migrate --force --quiet </dev/null && exec php'

docker run --rm --interactive --network none \
  --env APP_KEY="$APP_KEY" \
  --env APP_URL=https://aimtrack.test \
  --env APP_FORCE_HTTPS=true \
  --env TRUSTED_PROXIES=192.0.2.1 \
  --env DB_CONNECTION=sqlite \
  --env DB_DATABASE=/tmp/controle.sqlite \
  --env SESSION_DRIVER=file \
  --entrypoint sh \
  "$1" -c "rm -rf /var/www/html/public && exec /usr/local/bin/entrypoint sh -c '$CONTROLE'" \
  < "$SCRIPT_DIR/controleer-image-assets.php"
