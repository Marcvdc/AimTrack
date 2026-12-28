# Backups AimTrack

Productie draait op een eigen VM in de homelab, met de stack uit `docker/compose.prod.yml`. De backup bestaat uit twee lagen:

1. **De nachtelijke databasedump.** De dienst `backup` in de prod-compose maakt elke nacht een `pg_dump` van de database en bewaart die op een volume naast de database. Dat deel staat in deze repo en is hieronder beschreven.
2. **De backup van de hele VM.** De homelab maakt elke nacht een kopie van de VM, met de volumes van de stack en de `.env`. Die kopie staat in hetzelfde huis als de VM en is niet versleuteld. Hoe die loopt en hoe je hem terugzet, staat in de runbooks `docs/runbooks/backups.md` en `docs/runbooks/aimtrack.md` in het (private) repo `Marcvdc/homelab`. Hostnamen, paden op de VM en wachtwoorden staan alleen daar.

**Er is nog geen offsite-kopie** (stand 2026-12-28, #142). Brand, diefstal of een defecte host kost dus de database, de dumps en de kopie van de VM tegelijk. Gekozen is een versleutelde kopie van de hele VM bij een externe Proxmox Backup Server, waarbij de versleuteling in huis gebeurt; die is nog niet ingericht. Tot dat gebeurd is en een herstel vanaf die kopie gelukt is, telt hij in dit document niet mee.

Tot de verhuizing naar de VM draaide productie op een Raspberry Pi, met eigen scripts voor dump, rotatie en een sync naar Backblaze B2. Die opzet bestaat niet meer, en de scripts zijn uit de repo gehaald (#190).

## De `backup`-dienst

De dienst gebruikt dezelfde image als de app. In het kort:

- `docker/backup/entrypoint.sh` schrijft een cron-job naar `/etc/cron.d/aimtrack-backup` en start Debian-`cron` op de voorgrond. Cron geeft de omgeving van de container niet door, dus de entrypoint zet de backup- en DB-variabelen boven in dat cron-bestand.
- `docker/backup/run-backup.sh` roept `scripts/backup-dev-db.sh` aan in `direct` mode. Dat is een gewone `pg_dump` tegen de `db`-dienst; de naam "dev" is historisch.
- De client is `pg_dump` 16 uit de PGDG-repository (#176). Die moet dezelfde major hebben als de database (`postgres:16`). Gaat de database naar een nieuwe major, dan gaat de client in de `Dockerfile` mee.

| Wat | Standaard in `docker/compose.prod.yml` | Instelbaar via `.env` |
|---|---|---|
| Schema | elke nacht om 00:00 UTC, dus 01:00 of 02:00 Nederlandse tijd | `BACKUP_SCHEDULE` |
| Bewaartermijn | 14 dagen | `BACKUP_RETENTION_DAYS` |
| Bestandsnaam | `prod-db-JJJJMMDD-UUMMSS.sql.gz` | `BACKUP_PREFIX_PROD` |
| Locatie | `/backups` in de container, volume `db_backups_prod` | |
| Log | `/backups/cron.log` | |
| Rijtelling | `prod-db-JJJJMMDD-UUMMSS.rijen.txt`, naast elke dump | |
| Hartslag na een geslaagde dump | uit | `BACKUP_HARTSLAG_URL` |
| Wekelijkse controle | zondag 01:00 UTC | `CONTROLE_SCHEDULE` |
| Hartslag na een geslaagde controle | uit | `CONTROLE_HARTSLAG_URL` |

De container draait in UTC. Het tijdstip is zo gekozen dat de dump het hele jaar klaar is voordat de backup van de VM om 03:00 Nederlandse tijd begint, zodat die de verse dump meeneemt.

De dump is platte SQL, gezipt, gemaakt met `--no-owner --no-privileges`. Hij bevat alleen de database. De uploads in `storage` (volume `app_storage`) en de `.env` zitten er niet in; die komen alleen terug via de backup van de hele VM.

Een dump krijgt zijn naam pas als hij compleet is: `pg_dump` slaagde, de eindregel `dump complete` staat erin en er zit minstens een tabel in. Mislukt een van die drie, dan blijft er niets achter, eindigt de run met `MISLUKT` in het log en gaat er geen hartslag uit. De oude dumps blijven dan staan, want de retentie draait alleen na een geslaagde dump. Losse `.sql`-bestanden op het volume zijn restanten van vóór deze controle en mogen weg.

### Melding als er iets misgaat

De dienst stuurt alleen na succes een hartslag, naar een pulse-check bij een externe bewaking. Blijft die uit, dan mailt de bewaking. Zo valt ook een container die niet draait op, en dat kan de dienst zelf nooit melden. Zonder ingestelde URL gaat er niets uit en is er dus ook geen melding; het log zegt dat dan bij elke run. De URL is een geheim: wie hem heeft, kan de check groen houden. Zet hem in `.env` en niet in de repo. Neem als periode iets ruimer dan het schema, bijvoorbeeld 26 uur voor de dump en 8 dagen voor de controle.

### Wekelijkse controle

`docker/backup/controleer-dump.sh` zet elke week de nieuwste dump terug in `dumpcontrole-db`, een lege Postgres die alles in het geheugen houdt en alleen voor de `backup`-dienst bereikbaar is. Daarna telt het script de rijen per tabel en vergelijkt die met de rijtelling die bij de dump is gemaakt. De kopie gaat altijd weer weg, ook na een fout. De controle faalt als de nieuwste dump ouder is dan 48 uur, niet terug te zetten is, andere aantallen geeft, of als een van de tabellen `users`, `sessions`, `session_shots` en `weapons` leeg is.

Dit bewijst dat de dump bruikbaar is. Het zegt niets over de uploads, de `.env` of een kopie buiten de deur; daarvoor is de herstelproef van de hele VM.

De database moet in het geheugen passen (512 MB, inclusief ongeveer 55 MB voor een lege Postgres). Groeit hij daaroverheen, dan faalt de controle zichtbaar en moet `size` in `docker/compose.prod.yml` omhoog.

De dumps staan onversleuteld op het volume, op dezelfde VM als de database. Ze beschermen tegen een fout in de applicatie of een verkeerde migratie, niet tegen het verlies van de VM. Daarvoor is de backup van de hele VM, en tegen het verlies van de host helpt pas de offsite-kopie die er nog niet is.

## Controleren of de dump werkt

De commando's hieronder draai je in bash vanuit de map met de stack. `C` is een korte functie voor de compose-aanroep; zet die eerst in je shell:

```bash
C() { docker compose -f docker/compose.prod.yml --env-file .env "$@"; }
```

Op de VM is de aanroep iets anders (een eigen compose-bestand en een extra env-bestand); pas de functie daarop aan, zie het runbook.

```bash
# Welke dumps er zijn en wat de laatste runs meldden
C exec backup sh -c 'ls -l /backups; tail -n 20 /backups/cron.log'

# Is de nieuwste dump compleet? Moet 1 geven.
C exec backup sh -c 'zcat "$(ls -t /backups/*.sql.gz | head -n 1)" | tail -n 8 | grep -c "dump complete"'
```

Een bestand alleen zegt niets, kijk naar de eindregel. Sinds `pg_dump` 16.10 eindigt een dump op een regel `\unrestrict <token>` en staat `PostgreSQL database dump complete` een paar regels daarboven. Vandaar `tail -n 8` en niet `tail -n 3`.

Een dump buiten het schema om, bijvoorbeeld vlak voor een riskante migratie, en de controle van de nieuwste dump:

```bash
C exec backup /usr/local/bin/run-backup
C exec backup /usr/local/bin/controleer-dump
```

De scripts en het cron-bestand worden bij het starten van de container klaargezet. Na een uitrol die de backup raakt, start je `backup` daarom opnieuw en kijk je of beide regels erin staan:

```bash
C restart backup
C exec backup grep root /etc/cron.d/aimtrack-backup
```

## Een dump terugzetten

Zet een dump altijd eerst terug in een **nieuwe** database naast de bestaande, controleer die, en wissel pas daarna om. Een restore zonder foutmelding is nog geen restore die klopt.

```bash
set -o pipefail
DUMP=prod-db-JJJJMMDD-UUMMSS.sql.gz   # kies de dump uit de lijst hierboven

# 1. Lege database naast de bestaande
C exec -T db sh -c 'createdb -U "$POSTGRES_USER" -O "$DB_USERNAME" aimtrack_restore'

# 2. De dump erin, in één transactie, stoppen bij de eerste fout
C exec -T backup cat "/backups/${DUMP}" | gunzip -c \
  | C exec -T db sh -c 'psql -U "$DB_USERNAME" -d aimtrack_restore -v ON_ERROR_STOP=1 --single-transaction --quiet -o /dev/null'
```

De database maak je aan als de beheerrol van de container (`POSTGRES_USER`), de inhoud zet je terug als de rol van de app (`DB_USERNAME`). Dan is de app eigenaar van alles wat de dump aanmaakt, want de dump zelf zet geen eigenaren (`--no-owner`). In `docker/compose.prod.yml` zijn die twee dezelfde rol, en krijgt de `db`-dienst de `.env` mee, zodat `DB_USERNAME` in die container bestaat. Op de VM is de app-rol bewust geen superuser en staat die variabele niet in de `db`-container; gebruik daar de rolnamen uit het runbook. Zet je daar terug als de beheerrol, dan wordt die eigenaar van alle tabellen en loopt de app bij de eerste query tegen `permission denied`. `-o /dev/null` houdt de uitvoer van de `setval`-regels uit de dump stil; fouten komen gewoon op het scherm.

`pipefail` en `--single-transaction` zijn niet optioneel. Zonder `pipefail` telt alleen de exitcode van `psql`: ontbreekt de dump of breekt `gunzip` af, dan krijgt `psql` een lege of halve invoer en meldt het gewoon succes. Met `--single-transaction` en `ON_ERROR_STOP` blijft er bij een fout niets half staan.

Controleer daarna de inhoud, bijvoorbeeld het aantal rijen in de kerntabellen, tegen wat je verwacht of tegen de live database:

```bash
C exec -T db sh -c 'psql -U "$POSTGRES_USER" -d aimtrack_restore -c "
  SELECT (SELECT count(*) FROM users) AS users,
         (SELECT count(*) FROM sessions) AS sessions,
         (SELECT count(*) FROM session_shots) AS session_shots,
         (SELECT count(*) FROM weapons) AS weapons;"'
```

Klopt dat, wissel dan om. Zet eerst alles stil wat met de database praat, want een database met open verbindingen kun je niet hernoemen:

```bash
C stop app queue backup
C exec -T db sh -c 'psql -U "$POSTGRES_USER" -d postgres -v ON_ERROR_STOP=1 \
  -c "ALTER DATABASE aimtrack RENAME TO aimtrack_oud" \
  -c "ALTER DATABASE aimtrack_restore RENAME TO aimtrack"'
C up -d
```

Gebruik de naam uit `DB_DATABASE` als die niet `aimtrack` is. Laat `aimtrack_oud` staan tot vaststaat dat de herstelde database goed is; dat is de weg terug. Controleer daarna `/health`, een login en een sessieoverzicht.

Alles tussen het moment van de dump en het herstel is weg. Bij een dagelijkse dump is dat in het slechtste geval een dag invoer. Overleg daarom met de eigenaar voordat je omwisselt.

Het hele pad bij een mislukte release, inclusief het terugrollen van de code, staat in `docs/operations.md` onder *Als de database ook terug moet*.

## Hoeveel mag er weg zijn, en hoe lang mag herstel duren

Dit zijn de doelen (#142), geen gemeten waarden:

| Wat | Doel |
|---|---|
| Hoeveel invoer er hooguit verloren gaat (RPO) | 24 uur |
| Hersteltijd als de host nog werkt (RTO) | 4 uur |
| Hersteltijd als er nieuwe hardware nodig is (RTO) | 3 dagen |

Het doel van 3 dagen is nu niet haalbaar, want zonder offsite-kopie is er na het verlies van de host niets om terug te zetten. De eerste volledige herstelproef levert de gemeten tijd, en die komt dan hier te staan.

## Wat niet in deze repo staat

- **De backup van de hele VM, de offsite-kopie en de herstelproef.** Homelab-werk, zie `docs/runbooks/backups.md` en `docs/runbooks/aimtrack.md` in `Marcvdc/homelab`.
- **Uploads en `.env`.** Geen aparte backup in deze stack; ze komen terug via de backup van de hele VM. In de `.env` staat ook de `APP_KEY`. Zonder die sleutel blijven versleutelde velden, zoals de opgeslagen Anthropic-keys, na een herstel onleesbaar. Bewaar hem daarom ook buiten de VM, in de wachtwoordmanager.

## Lokale ontwikkeling

`scripts/backup-dev-db.sh` werkt ook los op de dev-stack. Zonder `BACKUP_MODE` gebruikt het `docker compose exec` op de `db`-dienst uit `docker/compose.dev.yml` en schrijft het naar `backups/` in de repo, met een bewaartermijn van 7 dagen. Met `BACKUP_DRY_RUN=1` maakt het alleen een placeholder, zonder `pg_dump`. Meer over de opbouw van de dienst en de variabelen staat in `docs/AimTrack/tech/backups.md`.
