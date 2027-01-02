<?php

/**
 * Draait de backupscripts echt, met nagemaakte pg_dump, psql, createdb, dropdb en curl op
 * het PATH (#142). Een mislukte, afgekapte of lege dump mag nooit als backup blijven staan
 * en mag nooit een hartslag geven: het uitblijven daarvan is de melding.
 */

use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;

const HARTSLAG_URL = 'https://pulse.example.test/geheim-token';

const VOLLEDIGE_DUMP = <<<'SQL'
--
-- PostgreSQL database dump
--

\restrict abc

CREATE TABLE public.users (id bigint, name text);

COPY public.weapons (id) FROM stdin;
1
\.

COPY public.migrations (id) FROM stdin;
\.

COPY public.sessions (id) FROM stdin;
1
\.

COPY public.session_shots (id) FROM stdin;
1
\.

COPY public.users (id, name) FROM stdin;
1	Jan
2	COPY public.nep (id) FROM stdin;
\.

--
-- PostgreSQL database dump complete
--

\unrestrict abc

SQL;

const RIJEN = "public.migrations\t0\npublic.session_shots\t1\npublic.sessions\t1\npublic.users\t2\npublic.weapons\t1\n";

beforeEach(function () {
    $this->map = sys_get_temp_dir().'/aimtrack-backup-'.bin2hex(random_bytes(6));
    $this->bin = $this->map.'/bin';
    $this->backups = $this->map.'/backups';
    File::makeDirectory($this->bin, recursive: true);
    File::makeDirectory($this->backups);

    nepCommando($this->bin, 'pg_dump', 'cat "$NEP_DUMP"; exit "${NEP_DUMP_EXIT:-0}"');
    nepCommando($this->bin, 'curl', 'echo "args: $*" >> "$NEP_LOG"; cat >> "$NEP_LOG"; exit "${NEP_CURL_EXIT:-0}"');
    nepCommando($this->bin, 'createdb', 'echo "createdb $*" >> "$NEP_LOG"');
    nepCommando($this->bin, 'dropdb', 'echo "dropdb $*" >> "$NEP_LOG"; exit "${NEP_DROP_EXIT:-0}"');
    nepCommando($this->bin, 'psql', <<<'BASH'
        case "$*" in
          *--tuples-only*) cat "$NEP_RIJEN" ;;
          *) echo "restore $*" >> "$NEP_LOG"; cat > /dev/null; exit "${NEP_RESTORE_EXIT:-0}" ;;
        esac
        BASH);

    file_put_contents($this->map.'/dump.sql', VOLLEDIGE_DUMP);
    file_put_contents($this->map.'/rijen', RIJEN);
    touch($this->map.'/log');
});

afterEach(function () {
    File::deleteDirectory($this->map);
});

function nepCommando(string $bin, string $naam, string $inhoud): void
{
    file_put_contents("{$bin}/{$naam}", "#!/usr/bin/env bash\n{$inhoud}\n");
    chmod("{$bin}/{$naam}", 0755);
}

/**
 * @param  array<string, string>  $omgeving
 */
function draaiBackupscript(string $script, array $omgeving = []): Process
{
    $map = test()->map;

    $process = new Process(['bash', base_path($script)], env: [
        'PATH' => "{$map}/bin:".getenv('PATH'),
        'BACKUP_MODE' => 'direct',
        'BACKUP_SCRIPT' => base_path('scripts/backup-dev-db.sh'),
        'HARTSLAG_SCRIPT' => base_path('docker/backup/hartslag.sh'),
        'BACKUP_DIR' => "{$map}/backups",
        'BACKUP_PREFIX' => 'prod-db',
        'BACKUP_HARTSLAG_URL' => HARTSLAG_URL,
        'CONTROLE_HARTSLAG_URL' => HARTSLAG_URL,
        'CONTROLE_DB_HOST' => 'dumpcontrole-db',
        'DB_HOST' => 'db',
        'NEP_DUMP' => "{$map}/dump.sql",
        'NEP_RIJEN' => "{$map}/rijen",
        'NEP_LOG' => "{$map}/log",
        ...$omgeving,
    ]);
    $process->run();

    return $process;
}

function zetDumpKlaar(string $tijdstip = '20260101-000000', ?string $rijen = RIJEN): string
{
    $basis = test()->backups."/prod-db-{$tijdstip}";
    file_put_contents("{$basis}.sql.gz", gzencode(VOLLEDIGE_DUMP));

    if ($rijen !== null) {
        file_put_contents("{$basis}.rijen.txt", $rijen);
    }

    return "{$basis}.sql.gz";
}

function nepLog(): string
{
    return file_get_contents(test()->map.'/log');
}

test('een geslaagde dump staat er compleet, met een rijtelling en een hartslag', function () {
    $process = draaiBackupscript('docker/backup/run-backup.sh');

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput());

    $dumps = glob($this->backups.'/prod-db-*.sql.gz');
    $tellingen = glob($this->backups.'/prod-db-*.rijen.txt');

    expect($dumps)->toHaveCount(1)
        ->and(gzdecode(file_get_contents($dumps[0])))->toBe(VOLLEDIGE_DUMP)
        ->and($tellingen)->toHaveCount(1)
        ->and(file_get_contents($tellingen[0]))->toBe(RIJEN)
        ->and(File::files($this->backups))->toHaveCount(2)
        ->and(nepLog())->toContain(HARTSLAG_URL);
});

test('een mislukte dump laat niets achter, geeft geen hartslag en spaart de oude dumps', function (string $dump, string $exit) {
    $oud = zetDumpKlaar('20200101-000000');
    touch($oud, strtotime('-60 days'));
    file_put_contents($this->map.'/dump.sql', $dump);

    $process = draaiBackupscript('docker/backup/run-backup.sh', ['NEP_DUMP_EXIT' => $exit]);

    expect($process->getExitCode())->not->toBe(0)
        ->and($process->getErrorOutput())->toContain('MISLUKT')
        ->and($process->getOutput())->not->toContain('Done')
        ->and(glob($this->backups.'/*.sql.gz'))->toBe([$oud])
        ->and(File::files($this->backups))->toHaveCount(2)
        ->and(nepLog())->toBe('');
})->with([
    'pg_dump geeft een fout' => ["COPY public.users (id) FROM stdin;\n1\n", '1'],
    'pg_dump geeft niets terug' => ['', '0'],
    'afgekapte dump met exitcode 0' => [substr(VOLLEDIGE_DUMP, 0, 220), '0'],
    'complete dump zonder tabellen' => ["--\n-- PostgreSQL database dump\n--\n\n--\n-- PostgreSQL database dump complete\n--\n", '0'],
]);

test('de retentie ruimt een oude dump samen met zijn rijtelling op', function () {
    $oud = zetDumpKlaar('20200101-000000');
    touch($oud, strtotime('-60 days'));
    touch(str_replace('.sql.gz', '.rijen.txt', $oud), strtotime('-60 days'));

    $process = draaiBackupscript('docker/backup/run-backup.sh', ['RETENTION_DAYS' => '14']);

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
        ->and(glob($this->backups.'/prod-db-20200101-*'))->toBe([])
        ->and(File::files($this->backups))->toHaveCount(2);
});

test('een dry-run geeft geen hartslag', function () {
    $process = draaiBackupscript('docker/backup/run-backup.sh', ['BACKUP_DRY_RUN' => '1']);

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
        ->and(nepLog())->toBe('');
});

test('zonder hartslag-url slaagt de dump en meldt het log dat er geen hartslag is', function () {
    $process = draaiBackupscript('docker/backup/run-backup.sh', ['BACKUP_HARTSLAG_URL' => '']);

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
        ->and($process->getErrorOutput())->toContain('BACKUP_HARTSLAG_URL is leeg')
        ->and(nepLog())->toBe('');
});

test('een mislukte hartslag is zichtbaar en de url komt niet in het log of de argumenten', function () {
    $process = draaiBackupscript('docker/backup/run-backup.sh', ['NEP_CURL_EXIT' => '22']);

    $argumenten = collect(explode("\n", nepLog()))->first(fn (string $regel) => str_starts_with($regel, 'args:'));

    expect($process->getExitCode())->not->toBe(0)
        ->and($process->getErrorOutput())->toContain('hartslag versturen mislukt')
        ->and($process->getOutput().$process->getErrorOutput())->not->toContain('geheim-token')
        ->and($argumenten)->not->toContain('geheim-token')
        ->and(glob($this->backups.'/*.sql.gz'))->toHaveCount(1);
});

test('de wekelijkse controle zet de nieuwste dump terug, ruimt op en geeft een hartslag', function () {
    zetDumpKlaar('20260101-000000', "public.users\t9\n");
    zetDumpKlaar('20260102-000000');

    $process = draaiBackupscript('docker/backup/controleer-dump.sh');

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
        ->and($process->getOutput())->toContain('prod-db-20260102-000000.sql.gz')
        ->and(nepLog())
        ->toContain('createdb')
        ->toContain('dropdb')
        ->toContain('--host dumpcontrole-db')
        ->toContain(HARTSLAG_URL);

    $restore = collect(explode("\n", nepLog()))->first(fn (string $regel) => str_starts_with($regel, 'restore'));

    expect($restore)->toContain('--set ON_ERROR_STOP=1')->toContain('--single-transaction')
        ->and(strpos(nepLog(), 'dropdb'))->toBeLessThan(strpos(nepLog(), HARTSLAG_URL));
});

test('de wekelijkse controle faalt zonder hartslag', function (Closure $klaarzetten, array $omgeving, string $melding) {
    $klaarzetten();

    $process = draaiBackupscript('docker/backup/controleer-dump.sh', $omgeving);

    expect($process->getExitCode())->not->toBe(0)
        ->and($process->getErrorOutput())->toContain($melding)
        ->and(nepLog())->not->toContain(HARTSLAG_URL);

    if (str_contains(nepLog(), 'createdb')) {
        expect(nepLog())->toContain('dropdb');
    }
})->with([
    'geen dump' => [fn () => null, [], 'geen dump gevonden'],
    'dump te oud' => [fn () => touch(zetDumpKlaar(), strtotime('-3 days')), [], 'ouder dan 48 uur'],
    'geen rijtelling' => [fn () => zetDumpKlaar(rijen: null), [], 'rijtelling ontbreekt'],
    'terugzetten mislukt' => [fn () => zetDumpKlaar(), ['NEP_RESTORE_EXIT' => '3'], 'MISLUKT'],
    'kapot gzip-bestand' => [fn () => file_put_contents(zetDumpKlaar(), 'geen gzip'), [], 'MISLUKT'],
    'andere aantallen' => [fn () => zetDumpKlaar(rijen: str_replace("users\t2", "users\t3", RIJEN)), [], 'wijkt af'],
    'opruimen mislukt' => [fn () => zetDumpKlaar(), ['NEP_DROP_EXIT' => '1'], 'opruimen mislukt'],
    'geen controle-database ingesteld' => [fn () => zetDumpKlaar(), ['CONTROLE_DB_HOST' => ''], 'CONTROLE_DB_HOST'],
]);

test('de wekelijkse controle weigert de database van de app', function () {
    zetDumpKlaar();

    $process = draaiBackupscript('docker/backup/controleer-dump.sh', ['CONTROLE_DB_HOST' => 'db']);

    expect($process->getExitCode())->not->toBe(0)
        ->and($process->getErrorOutput())->toContain('dezelfde host als DB_HOST')
        ->and(nepLog())->toBe('');
});

test('de wekelijkse controle faalt als een kerntabel leeg is', function (string $tabel) {
    $rijen = preg_replace("/^public\\.{$tabel}\t\\d+$/m", "public.{$tabel}\t0", RIJEN);
    zetDumpKlaar(rijen: $rijen);
    file_put_contents($this->map.'/rijen', $rijen);

    $process = draaiBackupscript('docker/backup/controleer-dump.sh');

    expect($process->getExitCode())->not->toBe(0)
        ->and($process->getErrorOutput())->toContain("de tabel {$tabel} is leeg")
        ->and(nepLog())->toContain('dropdb')->not->toContain(HARTSLAG_URL);
})->with(['users', 'sessions', 'session_shots', 'weapons']);

test('de entrypoint plant de controle alleen met een wegwerp-database', function (string $host, bool $gepland) {
    nepCommando($this->bin, 'cron', 'exit 0');

    $process = draaiBackupscript('docker/backup/entrypoint.sh', [
        'CONTROLE_DB_HOST' => $host,
        'BACKUP_LOG' => $this->map.'/cron.log',
        'CRON_FILE' => $this->map.'/cron',
        'BACKUP_RUNNER_SOURCE' => base_path('docker/backup/run-backup.sh'),
        'BACKUP_RUNNER_TARGET' => $this->map.'/run-backup',
        'CONTROLE_SOURCE' => base_path('docker/backup/controleer-dump.sh'),
        'CONTROLE_TARGET' => $this->map.'/controleer-dump',
    ]);

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput());

    $cron = file_get_contents($this->map.'/cron');

    expect($cron)->toContain("0 0 * * * root {$this->map}/run-backup")
        ->toContain('BACKUP_HARTSLAG_URL='.HARTSLAG_URL)
        ->and(str_contains($cron, "0 1 * * 0 root {$this->map}/controleer-dump"))->toBe($gepland)
        ->and(file_exists($this->map.'/controleer-dump'))->toBe($gepland);
})->with([
    'productie' => ['dumpcontrole-db', true],
    'staging' => ['', false],
]);
