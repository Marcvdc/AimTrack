#!/usr/bin/env bash
set -euo pipefail

# scripts/docker-php.sh
# Draait een PHP-commando in de dev-image van deze repo, als de host-gebruiker en zonder
# database of andere services. Bedoeld voor machines zonder lokale PHP, en voor de
# controles van de plugin hobby-ontwikkeling (.hobby-controles en .hobby-enkele-test).
# De container leest geen .env.local en raakt geen compose-stack of volume.
#
# Gebruik: scripts/docker-php.sh <commando> [argumenten...]
#
# Voorbeelden:
#   scripts/docker-php.sh vendor/bin/pest tests/Feature/Ai
#   scripts/docker-php.sh vendor/bin/pint --test
#
# Werkt ook vanuit een schone worktree: ontbreekt vendor/, dan draait eerst composer install.
# Ontbreekt .env, dan staat er tijdens het commando een kopie van .env.example, net als in de
# CI. Die gaat daarna weer weg: met een .env zonder eigen COMPOSE_PROJECT_NAME zou compose in
# deze werkmap de stack aimtrack_dev gebruiken.
#
# Omgevingsvariabelen:
#   AIMTRACK_PHP_IMAGE  image om in te draaien (standaard aimtrack-php-dev). Bestaat hij
#                       niet, dan wordt hij uit de stage dev van de Dockerfile gebouwd.
#                       Na een wijziging in de Dockerfile: docker image rm aimtrack-php-dev.
#
# De exitcode is die van het commando. Een mislukte voorbereiding stopt het script met een
# niet-nul exitcode.

if [[ $# -eq 0 ]]; then
  echo "Gebruik: $0 <commando> [argumenten...]" >&2
  exit 64
fi

REPO_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
IMAGE="${AIMTRACK_PHP_IMAGE:-aimtrack-php-dev}"
COMPOSER_CACHE="${XDG_CACHE_HOME:-$HOME/.cache}/aimtrack-composer"

cd "$REPO_ROOT"

if ! docker image inspect "$IMAGE" >/dev/null 2>&1; then
  echo "Image $IMAGE ontbreekt, bouwen uit de Dockerfile..." >&2
  docker build --quiet --target dev --tag "$IMAGE" "$REPO_ROOT" >&2
fi

mkdir -p "$COMPOSER_CACHE"

in_container() {
  docker run --rm \
    --user "$(id -u):$(id -g)" \
    --entrypoint "" \
    --env HOME=/tmp \
    --env COMPOSER_HOME=/tmp/composer \
    --env COMPOSER_CACHE_DIR=/tmp/composer-cache \
    --volume "$COMPOSER_CACHE:/tmp/composer-cache" \
    --volume "$REPO_ROOT:/var/www/html" \
    --workdir /var/www/html \
    "$IMAGE" "$@"
}

if [[ ! -e .env ]]; then
  trap 'rm -f "$REPO_ROOT/.env"' EXIT
  cp .env.example .env
fi

if [[ ! -e vendor ]]; then
  echo "Geen vendor/, composer install draaien" >&2
  in_container composer install --no-interaction --no-progress --prefer-dist >&2
fi

in_container "$@"
