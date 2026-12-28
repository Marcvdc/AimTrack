<?php

/**
 * Draait in de container, gestart door scripts/controleer-image-assets.sh.
 *
 * Vraagt de inlogpagina op en kijkt of elk eigen bestand waar die naar verwijst bestaat en
 * over https gaat. Daarnaast alle bij Filament geregistreerde bestanden: een deel daarvan
 * (zoals de select en de datumkiezer) laadt pas op de pagina die ze gebruikt.
 */

use Filament\Support\Facades\FilamentAsset;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;

require '/var/www/html/vendor/autoload.php';

$app = require '/var/www/html/bootstrap/app.php';

$fouten = [];
$gecontroleerd = 0;

// Zoals op productie: http van de TLS-proxy, met het echte schema in X-Forwarded-Proto. De
// kernel krijgt het request vóór het booten, net als bij php-fpm. Alleen zo komt een URL in
// beeld die al bij het opbouwen van het paneel is uitgerekend.
$response = $app->make(Kernel::class)->handle(Request::create('http://aimtrack.test/admin/login', server: [
    'REMOTE_ADDR' => '192.0.2.1',
    'HTTP_X_FORWARDED_PROTO' => 'https',
]));

if ($response->getStatusCode() !== 200) {
    fwrite(STDERR, "/admin/login geeft {$response->getStatusCode()}: ".($response->exception ?? null)?->getMessage()."\n");
    exit(1);
}

preg_match_all('~(?:src|href)="(https?)://aimtrack\.test(/[^"?]+\.[a-z0-9]+)(?:\?[^"]*)?"~', $response->getContent(), $treffers, PREG_SET_ORDER);

foreach ($treffers as [, $schema, $pad]) {
    if (str_starts_with($pad, '/livewire')) {
        continue;
    }

    $gecontroleerd++;

    if (! is_file(public_path($pad))) {
        $fouten[] = "ontbreekt (inlogpagina): {$pad}";
    }

    if ($schema !== 'https') {
        $fouten[] = "niet over https (inlogpagina): {$pad}";
    }
}

$geregistreerd = [
    ...FilamentAsset::getAlpineComponents(),
    ...FilamentAsset::getFonts(),
    ...FilamentAsset::getScripts(),
    ...FilamentAsset::getStyles(),
];

foreach ($geregistreerd as $asset) {
    if ($asset->isRemote()) {
        continue;
    }

    $gecontroleerd++;

    if (! file_exists($asset->getPublicPath())) {
        $fouten[] = 'ontbreekt (geregistreerd): '.$asset->getRelativePublicPath();
    }
}

if (! is_link(public_path('storage'))) {
    $fouten[] = 'ontbreekt: de symlink public/storage';
}

if ($treffers === [] || $geregistreerd === []) {
    $fouten[] = 'geen bestanden gevonden om te controleren';
}

foreach ($fouten as $fout) {
    fwrite(STDERR, $fout."\n");
}

echo "{$gecontroleerd} bestanden gecontroleerd, ".count($fouten)." fouten\n";

exit($fouten === [] ? 0 : 1);
