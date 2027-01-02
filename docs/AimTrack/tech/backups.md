# Database Backup Runbook

## Overzicht
Staging en productie draaien dagelijkse PostgreSQL-back-ups via een dedicated `backup`-service in de respectieve Docker Compose stacks. De service gebruikt `scripts/backup-dev-db.sh` (in `direct` mode) met cron (`BACKUP_SCHEDULE`, standaard 00:00 UTC) en bewaart gzipte dumps op een persistent volume (`db_backups_<env>`).

## Architectuur
- **Container:** dezelfde applicatie-image (`php:8.4-fpm-bookworm`, Debian) met Vixie-`cron` en `postgresql-client` (zie `Dockerfile`).
- **EntryPoint:** `docker/backup/entrypoint.sh` (draait onder `bash`) schrijft een cron-job naar `/etc/cron.d/aimtrack-backup`, start de daemon met `cron -f` en logt naar `/backups/cron.log`. Op het Debian-image bestaan de Alpine-conventies `crond` en `/etc/crontabs/` niet.
- **Runner:** `docker/backup/run-backup.sh` (draait onder `bash`) roept `scripts/backup-dev-db.sh` aan met `BACKUP_MODE=direct`. In `direct` mode is dit een volwaardige productie-`pg_dump` tegen `DB_HOST`; de "dev"-naam is historisch.
- **Controle:** `docker/backup/controleer-dump.sh` zet wekelijks de nieuwste dump terug in de dienst `dumpcontrole-db` (Postgres op tmpfs, eigen intern netwerk) en vergelijkt de rijtellingen. Alleen in productie.
- **Hartslag:** `docker/backup/hartslag.sh` stuurt na succes een pulse; het uitblijven daarvan is de melding.
- **Volumes:** `db_backups_staging` / `db_backups_prod` worden op `/backups` gemount en bevatten dumps + `cron.log`.
- **Database connectie:** environment variabelen (`DB_HOST=db`, `DB_PORT=5432`, …) verwijzen naar de interne `db`-service.
- **Env-propagatie:** Debian-cron geeft de container-environment niet door aan jobs. De entrypoint snapshot daarom de backup- en DB-variabelen (`BACKUP_MODE`, `BACKUP_DIR`, `DB_HOST`, `DB_PASSWORD`, …) als regels boven in `/etc/cron.d/aimtrack-backup`, zodat de geplande job met dezelfde configuratie draait als de container.

## Configuratie & Variabelen
| Variabele | Beschrijving | Default |
|-----------|--------------|---------|
| `BACKUP_PREFIX_STAGING` / `BACKUP_PREFIX_PROD` | Prefix voor bestandsnamen | `staging-db` / `prod-db` |
| `BACKUP_RETENTION_DAYS` | Aantal dagen dat dumps bewaard blijven (`find ... -mtime`) | `14` |
| `BACKUP_SCHEDULE` | Cron-expressie voor `cron`, in UTC | `0 0 * * *` |
| `BACKUP_DIR` | Binnen-container pad voor dumps | `/backups` |
| `BACKUP_LOG` | Logbestand met joboutput | `/backups/cron.log` |
| `BACKUP_DRY_RUN` | Zet op `1` voor tests (geen pg_dump, geen hartslag) | `0` |
| `BACKUP_HARTSLAG_URL` | Pulse-URL, aangeroepen na een geslaagde dump | leeg |
| `CONTROLE_DB_HOST` | Host van de wegwerp-database; leeg betekent geen wekelijkse controle (zo in staging) | `dumpcontrole-db` in prod |
| `CONTROLE_SCHEDULE` | Cron-expressie van de wekelijkse controle, in UTC | `0 1 * * 0` |
| `CONTROLE_HARTSLAG_URL` | Pulse-URL, aangeroepen na een geslaagde controle | leeg |

Deze variabelen staan niet in `.env.example`. Wil je van de standaard afwijken, zet ze dan zelf in `.env` voor staging of productie.

## Operaties
1. **Handmatig draaien:**
   ```bash
   docker compose -f docker/compose.staging.yml run --rm \
     -e BACKUP_DRY_RUN=1 backup /usr/local/bin/run-backup
   ```
   Laat `BACKUP_DRY_RUN=0` om een echte dump te maken.
2. **Log controleren:** `docker compose -f docker/compose.staging.yml logs -f backup` of lees `/backups/cron.log` op het gedeelde volume.
3. **Retentie aanpassen:** wijzig `BACKUP_RETENTION_DAYS` in `.env` en herstart de `backup`-service.
4. **Terugzetten:** de dumps zijn platte SQL (gzip), dus `psql` en geen `pg_restore`, en ze staan op het volume van de `backup`-dienst, niet in de `db`-container. De stappen staan in `docs/BACKUPS.md` onder *Een dump terugzetten*.

## Monitoring & Alerts
- Een mislukte of uitgebleven run valt op doordat de hartslag uitblijft; zie `docs/BACKUPS.md`, *Melding als er iets misgaat*. Zonder ingestelde URL controleer je zelf of `cron.log` dagelijks een "Done"-regel bevat.
- Voeg infra-monitoring toe voor volumegebruik en cron failures (bijv. tail `cron.log` of health endpoint).
- De dumps blijven op het backups-volume en worden door de dienst zelf niet offsite gezet. In productie zit dat volume wel in de backup van de hele VM, maar die staat in hetzelfde huis. Een offsite-kopie is er nog niet; zie `docs/BACKUPS.md` (#142).
