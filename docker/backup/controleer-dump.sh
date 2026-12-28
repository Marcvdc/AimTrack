#!/usr/bin/env bash
set -euo pipefail

# Wekelijkse controle (#142): zet de nieuwste dump terug in de wegwerp-database
# dumpcontrole-db, vergelijkt het aantal rijen per tabel met de telling die bij de dump is
# gemaakt, en gooit de kopie weer weg. Alleen na succes gaat er een hartslag uit.
#
# Dit bewijst dat de dump terug te zetten is. Het zegt niets over de uploads, de .env of
# een kopie buiten de deur, zie docs/BACKUPS.md.

BACKUP_DIR="${BACKUP_DIR:-/backups}"
BACKUP_PREFIX="${BACKUP_PREFIX:-prod-db}"
MAX_AGE_HOURS=48

fail() {
  echo "[controle] $*" >&2
  exit 1
}

check_db=""
finish() {
  local status=$?
  if [ -n "${check_db}" ] && ! dropdb "${connection[@]}" --if-exists --force "${check_db}"; then
    echo "[controle] ${check_db} opruimen mislukt" >&2
    status=1
  fi
  if [ "${status}" -ne 0 ]; then
    echo "[controle] MISLUKT (exit ${status})" >&2
  fi
  exit "${status}"
}
trap finish EXIT

[ -n "${CONTROLE_DB_HOST:-}" ] || fail "CONTROLE_DB_HOST is leeg, er is geen wegwerp-database"
[ "${CONTROLE_DB_HOST}" != "${DB_HOST:-}" ] || fail "CONTROLE_DB_HOST is dezelfde host als DB_HOST"

connection=(--host "${CONTROLE_DB_HOST}" --username postgres --no-password)

# Het tijdstip staat in de naam, dus de laatste van de gesorteerde lijst is de nieuwste.
shopt -s nullglob
dumps=("${BACKUP_DIR}/${BACKUP_PREFIX}"-*.sql.gz)
[ "${#dumps[@]}" -gt 0 ] || fail "geen dump gevonden in ${BACKUP_DIR}"
dump="${dumps[-1]}"
expected="${dump%.sql.gz}.rijen.txt"

[ -n "$(find "${dump}" -mmin "-$((MAX_AGE_HOURS * 60))")" ] || fail "${dump} is ouder dan ${MAX_AGE_HOURS} uur"
[ -s "${expected}" ] || fail "de rijtelling ontbreekt: ${expected}"

echo "[controle] ${dump} terugzetten"
check_db="dumpcontrole_$$"
createdb "${connection[@]}" "${check_db}"

gunzip -c "${dump}" | psql "${connection[@]}" --no-psqlrc --dbname "${check_db}" \
  --set ON_ERROR_STOP=1 --single-transaction --quiet --output /dev/null

# Tellen in plaats van pg_stat gebruiken: die cijfers zijn een schatting.
actual="$(psql "${connection[@]}" --no-psqlrc --dbname "${check_db}" \
  --set ON_ERROR_STOP=1 --tuples-only --no-align --field-separator $'\t' --command "
    SELECT format('%I.%I', n.nspname, c.relname),
           (xpath('/row/n/text()', query_to_xml(
             format('SELECT count(*) AS n FROM %I.%I', n.nspname, c.relname), false, true, '')))[1]::text
    FROM pg_class c
    JOIN pg_namespace n ON n.oid = c.relnamespace
    WHERE c.relkind = 'r'
      AND n.nspname <> 'information_schema'
      AND n.nspname NOT LIKE 'pg\_%'" | LC_ALL=C sort)"

if ! diff "${expected}" - <<< "${actual}" >&2; then
  fail "de teruggezette database wijkt af van de rijtelling (< dump, > teruggezet)"
fi

users="$(awk -F '\t' '$1 == "public.users" { print $2 }' <<< "${actual}")"
[ "${users:-0}" -gt 0 ] || fail "er staan geen gebruikers in de dump"

echo "[controle] Klopt: $(wc -l < "${expected}") tabellen, ${users} gebruikers"

bash "${HARTSLAG_SCRIPT:-/var/www/html/docker/backup/hartslag.sh}" CONTROLE_HARTSLAG_URL
