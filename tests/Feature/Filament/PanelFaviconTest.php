<?php

use Filament\Facades\Filament;
use Illuminate\Support\Facades\URL;

/**
 * Het paneel wordt gebouwd voordat AppServiceProvider https forceert en voordat TrustProxies
 * het schema van de proxy overneemt. Een URL die daar meteen wordt uitgerekend, houdt http en
 * geeft achter de TLS-proxy mixed content. Een andere root-URL na het bouwen maakt dat
 * verschil zichtbaar, los van de APP_URL waarmee de tests draaien.
 */
afterEach(function (): void {
    URL::forceRootUrl(null);
});

it('rekent de favicon-URL uit bij het request en niet bij het bouwen van het paneel', function (): void {
    $panel = Filament::getPanel('admin');

    URL::forceRootUrl('https://na-het-bouwen.test');

    expect($panel->getFavicon())->toBe('https://na-het-bouwen.test/img/aimtrack-logo.svg');
});
