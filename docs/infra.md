# Infra

Laatst bijgewerkt: 2026-10-23 (inhoud niet nagelopen in #154)

Overzicht van de infrastructuur en lokale ontwikkelsetup.

## Containers (Docker Compose)
- **app**: PHP 8.4/8.5 FPM met Laravel, Composer, extensies (pdo_pgsql/pdo_mysql, gd, mbstring, intl, zip, exif). Mountt repo naar `/var/www/html`.
- **web**: nginx die `/public/index.php` via FastCGI naar `app:9000` stuurt.
- **db**: PostgreSQL (default). MySQL-alternatief kan met eigen service worden toegevoegd.
- **queue**: zelfde image als `app`, draait `php artisan queue:work --tries=3`.

## Netwerk & poorten
Per compose-bestand publiceren deze services een poort op de host. Een mapping zonder host-adres
(`"80:80"`) bindt aan `0.0.0.0`, dus aan alle interfaces.

| Bestand | Service | Hostpoort | Bedoeld bereik |
|---|---|---|---|
| `docker/compose.prod.yml` | `web` | `${WEB_PORT:-80}` | alleen de TLS-proxy |
| `docker/compose.staging.yml` | `web` | `${WEB_PORT:-8080}` | alleen de TLS-proxy |
| `docker/compose.dev.yml` | `web` | `${WEB_PORT:-8080}` | lokaal |
| `docker/compose.dev.yml` | `db` | `${DB_FORWARD_PORT:-5432}` | lokaal |
| `docker/compose.dev.yml` | `mailpit` | `${MAILPIT_HTTP_PORT:-8025}`, `${MAILPIT_SMTP_PORT:-1025}` | lokaal |
| `docker-compose.yml` (root) | `web` | `18080` | alleen de TLS-proxy (zie #123) |
| `docker-compose.yml` (root) | `mailpit` | `8025`, `1025` | lokaal |

Afspraak voor productie en staging:

- **Publiek:** alleen 80 en 443, en die bedient de TLS-proxy, niet een container uit deze repo.
- **Niet publiek:** alles hierboven. De `web`-poort van de app-stack is er alleen voor de proxy
  en hoort niet aan `0.0.0.0` te hangen; bind hem aan het adres waarop de proxy hem bereikt
  (docker-gateway of LAN-adres). `127.0.0.1` werkt niet zolang de proxy zelf in een container
  draait. Mailpit hoort in productie helemaal niet te draaien.
- **Nooit gepubliceerd:** `app` (php-fpm op `9000`), `queue`, `backup` en in prod/staging ook
  `db` (`5432`). Die zijn alleen op het interne compose-netwerk bereikbaar.

Toets dit van buiten het netwerk, niet alleen met `docker ps`: een poort die daar op
`0.0.0.0` staat, kan nog door een firewall worden tegengehouden, en omgekeerd.

## Configuratie (.env)
Belangrijkste variabelen:
- `APP_ENV`, `APP_DEBUG=false` voor productie.
- `APP_URL=http://localhost:8080` (dev) / prod-URL.
- `DB_CONNECTION=pgsql`, `DB_HOST=db`, `DB_PORT=5432`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`.
- `QUEUE_CONNECTION=database` (default).
- AI: `AI_DRIVER`, `AI_MODEL`, `OPENAI_API_KEY`, `OPENAI_BASE_URL`.
- Logging/monitoring: Sentry DSN indien gebruikt.
- Lokale Docker (WSL): `UID`, `GID` (meestal 1000) om permissies gelijk te trekken met de gebruiker in WSL; `COMPOSE_PROJECT_NAME` om containernaam-conflicten te vermijden; `WEB_PORT` voor hostpoort.
- Mail: standaard `MAIL_FROM_ADDRESS=support@aimtrack.nl` en `MAIL_FROM_NAME="AimTrack Support"` (of `support+local@aimtrack.nl` voor lokale Mailpit). Pas SMTP host/poort aan per omgeving.

## Lifecycle
1. `docker compose -f docker/compose.dev.yml --env-file .env.local up -d` start de lokale stack (WSL).
2. `docker compose -f docker/compose.dev.yml --env-file .env.local exec app composer install` (eerste keer) en `php artisan key:generate`.
3. `docker compose -f docker/compose.dev.yml --env-file .env.local exec app php artisan migrate --seed` om schema op te zetten.
4. Queue worker draait automatisch; anders handmatig starten met `docker compose -f docker/compose.dev.yml --env-file .env.local exec queue php artisan queue:work`.
5. Stoppen met `docker compose -f docker/compose.dev.yml --env-file .env.local down` (optioneel `-v` voor volumes).

## Caching en assets
- Gebruik `php artisan config:cache`, `route:cache`, `view:cache` voor productie (entrypoint kan dit doen).
- Vite build (indien front assets) via `npm install && npm run build` buiten scope van Filament-only UI.

## Monitoring & health
- Health endpoint `/health` controleert DB, queue-config en storage schrijfbaarheid; te gebruiken voor container probes.
- Logs gaan naar stdout/stderr (container-friendly) en/of Sentry wanneer geconfigureerd.

## Backups
- Zie `docs/BACKUPS.md`. De `backup`-dienst in de prod-compose maakt elke nacht een `pg_dump` naar een eigen volume; uploads en `.env` worden niet apart gebackupt, die komen terug via de backup van de hele VM in de homelab. Een offsite-kopie is er nog niet (#142).

## Deploy
- Multi-stage Docker image mogelijk: builder (composer install zonder dev) + runtime (php-fpm + opcache).
- GitHub Actions workflow kan image naar GHCR pushen; zie CI-notities in `docs/PLAN.md` sectie "Release & productiehardening".
