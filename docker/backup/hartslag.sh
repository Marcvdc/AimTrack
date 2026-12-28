#!/usr/bin/env bash
set -euo pipefail

# Stuurt een hartslag naar de bewaking (een pulse-check bij updown.io). Blijft die uit,
# dan mailt de bewaking. Aanroepen als laatste stap, dus alleen na succes (#142).
#
# Gebruik: hartslag.sh <NAAM_VAN_DE_VARIABELE_MET_DE_URL>
#
# De URL is een geheim: wie hem heeft, kan de check groen houden. Daarom staat hij niet in
# de uitvoer (curl noemt bij een fout hooguit de host) en gaat hij via stdin naar curl, zodat hij ook niet in de proceslijst staat.

name="${1:?geef de naam van de variabele met de URL}"
url="${!name:-}"

if [ -z "${url}" ]; then
  echo "[hartslag] ${name} is leeg, geen hartslag verstuurd" >&2
  exit 0
fi

if ! printf 'url = "%s"\n' "${url}" | curl -fsS --retry 3 --max-time 10 -o /dev/null -K -; then
  echo "[hartslag] ${name}: hartslag versturen mislukt" >&2
  exit 1
fi

echo "[hartslag] ${name}: verstuurd"
