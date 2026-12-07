<?php

use App\Providers\Filament\AdminPanelProvider;
use Filament\Facades\Filament;
use Filament\Panel;

/*
 * #239: de Copilot-chat draait op Anthropic en het model komt uit AI_MODEL
 * (config('ai.model')), dezelfde plek als voor reflecties en wapeninzichten.
 */
it('zet de copilot-provider standaard op anthropic', function (): void {
    expect(config('filament-copilot.provider'))->toBe('anthropic');

    $plugin = Filament::getPanel('admin')->getPlugin('filament-copilot');

    expect($plugin->getProvider())->toBe('anthropic');
});

it('haalt het chatmodel uit config ai.model in plaats van uit code', function (): void {
    config(['ai.model' => 'claude-test-model-239']);

    $panel = (new AdminPanelProvider(app()))->panel(Panel::make());

    expect($panel->getPlugin('filament-copilot')->getModel())->toBe('claude-test-model-239');
});

it('geeft de plugin het model uit config ai.model op het echte paneel', function (): void {
    $plugin = Filament::getPanel('admin')->getPlugin('filament-copilot');

    expect($plugin->getModel())->toBeString()->not->toBeEmpty()->toBe(config('ai.model'));
});
