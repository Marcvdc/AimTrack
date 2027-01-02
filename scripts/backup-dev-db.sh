#!/usr/bin/env bash
set -euo pipefail

# Creates a timestamped PostgreSQL dump from the local dev stack and
# prunes backups older than RETENTION_DAYS (default: 7).
#
# De dump krijgt zijn definitieve naam pas als hij compleet is: pg_dump slaagde, de
# eindregel "dump complete" staat erin en er zit minstens een tabel in. Mislukt iets
# daarvan, dan blijft er niets achter en eindigt het script met een fout (#142).
# Naast elke dump komt een .rijen.txt met het aantal rijen per tabel, geteld in de dump
# zelf. docker/backup/controleer-dump.sh vergelijkt een teruggezette dump daarmee.
#
# Optional environment overrides:
#   BACKUP_MODE    (compose|direct, default: compose)
#   COMPOSE_FILE   (default: docker/compose.dev.yml)
#   ENV_FILE       (default: .env.local)
#   DB_SERVICE     (default: db)
#   BACKUP_DIR     (default: <repo>/backups)
#   BACKUP_PREFIX  (default: db)
#   RETENTION_DAYS (default: 7)
#   DB_HOST        (direct mode default: localhost)
#   DB_PORT        (default: 5432)
#   DB_DATABASE    (default: aimtrack)
#   DB_USERNAME    (default: aimtrack)
#   DB_PASSWORD    (default: aimtrack)
#   BACKUP_DRY_RUN (set to 1 to skip pg_dump and create placeholder output)

SCRIPT_DIR="$(cd -- "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PROJECT_ROOT="$(cd -- "${SCRIPT_DIR}/.." && pwd)"

BACKUP_MODE="${BACKUP_MODE:-compose}"
COMPOSE_FILE="${COMPOSE_FILE:-docker/compose.dev.yml}"
ENV_FILE="${ENV_FILE:-.env.local}"
DB_SERVICE="${DB_SERVICE:-db}"
BACKUP_DIR="${BACKUP_DIR:-${PROJECT_ROOT}/backups}"
BACKUP_PREFIX="${BACKUP_PREFIX:-db}"
RETENTION_DAYS="${RETENTION_DAYS:-7}"
DB_HOST="${DB_HOST:-localhost}"
DB_PORT="${DB_PORT:-5432}"
DB_USERNAME="${DB_USERNAME:-aimtrack}"
DB_DATABASE="${DB_DATABASE:-aimtrack}"
DB_PASSWORD="${DB_PASSWORD:-aimtrack}"
BACKUP_DRY_RUN="${BACKUP_DRY_RUN:-0}"

timestamp="$(date +%Y%m%d-%H%M%S)"
backup_path="${BACKUP_DIR}/${BACKUP_PREFIX}-${timestamp}.sql"
part_path="${backup_path}.deel"
counts_path="${BACKUP_DIR}/${BACKUP_PREFIX}-${timestamp}.rijen.txt"

mkdir -p "${BACKUP_DIR}"

finish() {
  local status=$?
  rm -f "${part_path}" "${part_path}.gz"
  if [ "${status}" -ne 0 ] && [ ! -f "${backup_path}.gz" ]; then
    rm -f "${counts_path}"
    echo "[backup] MISLUKT (exit ${status}), er is geen dump weggeschreven" >&2
  elif [ "${status}" -ne 0 ]; then
    echo "[backup] MISLUKT (exit ${status}) na het wegschrijven van ${backup_path}.gz" >&2
  fi
}
trap finish EXIT

# Aantal rijen per tabel volgens de COPY-blokken van de dump: "schema.tabel<TAB>aantal".
count_rows() {
  awk '
    !copying && /^COPY .* FROM stdin;$/ {
      table = $0
      sub(/^COPY /, "", table)
      sub(/ \(.*$/, "", table)
      copying = 1
      rows = 0
      next
    }
    copying && $0 == "\\." { print table "\t" rows; copying = 0; next }
    copying { rows++ }
  ' "$1" | LC_ALL=C sort
}

if [ "${BACKUP_DRY_RUN}" = "1" ]; then
  echo "[backup] DRY-RUN enabled; writing placeholder dump to ${backup_path}.gz"
  echo "dry-run placeholder $(date --iso-8601=seconds)" > "${part_path}"
elif [ "${BACKUP_MODE}" = "compose" ]; then
  echo "[backup] Dumping database via docker compose to ${backup_path}.gz"
  docker compose \
    -f "${PROJECT_ROOT}/${COMPOSE_FILE}" \
    --env-file "${PROJECT_ROOT}/${ENV_FILE}" \
    exec -T "${DB_SERVICE}" \
    sh -c 'pg_dump --no-owner --no-privileges -U "${DB_USERNAME:-aimtrack}" -d "${DB_DATABASE:-aimtrack}"' \
    > "${part_path}"
else
  echo "[backup] Dumping database via direct pg_dump (${DB_HOST}:${DB_PORT}/${DB_DATABASE})"
  export PGPASSWORD="${DB_PASSWORD}"
  pg_dump \
    --no-owner \
    --no-privileges \
    --host "${DB_HOST}" \
    --port "${DB_PORT}" \
    --username "${DB_USERNAME}" \
    --dbname "${DB_DATABASE}" \
    > "${part_path}"
fi

if [ "${BACKUP_DRY_RUN}" != "1" ]; then
  # Sinds pg_dump 16.10 volgt er na de eindregel nog een regel \unrestrict.
  if ! tail -n 8 "${part_path}" | grep -c "PostgreSQL database dump complete" > /dev/null; then
    echo "[backup] De eindregel \"dump complete\" ontbreekt, de dump is afgekapt" >&2
    exit 1
  fi

  count_rows "${part_path}" > "${counts_path}"
  if [ ! -s "${counts_path}" ]; then
    echo "[backup] Er zit geen enkele tabel in de dump" >&2
    exit 1
  fi
fi

echo "[backup] Compressing ${backup_path}"
gzip -f "${part_path}"
mv "${part_path}.gz" "${backup_path}.gz"

echo "[backup] Retaining files newer than ${RETENTION_DAYS} day(s)"
find "${BACKUP_DIR}" -maxdepth 1 -type f \
  \( -name "${BACKUP_PREFIX}-*.sql.gz" -o -name "${BACKUP_PREFIX}-*.rijen.txt" \) \
  -mtime +$((RETENTION_DAYS - 1)) -print -delete

# Restanten van een run die hard is afgebroken (kill, stroom), daar draait de trap niet.
find "${BACKUP_DIR}" -maxdepth 1 -type f -name "${BACKUP_PREFIX}-*.sql.deel*" -mtime +0 -print -delete

echo "[backup] Done -> ${backup_path}.gz"
