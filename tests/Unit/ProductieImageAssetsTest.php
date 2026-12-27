<?php

use Symfony\Component\Yaml\Yaml;

/**
 * De bestanden van het Filament-paneel staan niet in git en composer draait in het image met
 * --no-scripts, dus de productiestage moet ze zelf neerzetten. Of ze er echt staan meet
 * scripts/controleer-image-assets.sh in de CI, op het gebouwde image; deze tests bewaken dat
 * de build ze publiceert vóór de kopie naar /opt/aimtrack en dat de CI die meting doet.
 */
it('publiceert de Filament-bestanden in de productiestage, vóór de kopie naar /opt/aimtrack', function (): void {
    $productie = explode('FROM base AS production', (string) file_get_contents(base_path('Dockerfile')))[1];
    $kopie = strpos($productie, 'cp -a /var/www/html /opt/aimtrack');

    expect($kopie)->toBeInt()
        ->and(strpos($productie, 'php artisan filament:assets'))->toBeInt()->toBeLessThan($kopie)
        ->and(strpos($productie, 'php artisan storage:link'))->toBeInt()->toBeLessThan($kopie);
});

it('neemt geen lokaal gepubliceerde bestanden mee in de build', function (string $pad): void {
    expect(file(base_path('.dockerignore'), FILE_IGNORE_NEW_LINES))->toContain($pad);
})->with(['/public/css', '/public/js', '/public/fonts', '/public/vendor', '/public/storage']);

it('controleert in de CI het gebouwde image', function (): void {
    $stappen = Yaml::parseFile(base_path('.github/workflows/ci.yml'))['jobs']['build']['steps'];
    $namen = array_column($stappen, 'name');
    $controle = array_search('Check panel assets in production image', $namen, true);

    expect($controle)->toBeInt()->toBeGreaterThan(array_search('Build production image (no push)', $namen, true))
        ->and($stappen[$controle]['run'])->toContain('scripts/controleer-image-assets.sh')
        ->and($stappen[$controle])->not->toHaveKey('continue-on-error');
});
