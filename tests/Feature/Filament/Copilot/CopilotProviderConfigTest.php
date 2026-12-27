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

/*
 * Het paneel eist een string als model. Een lege of null AI_MODEL mag het paneel
 * dus niet breken en de chat niet met een leeg model laten draaien.
 */
it('valt terug op het standaardmodel als AI_MODEL leeg of null is', function (string $waarde): void {
    putenv("AI_MODEL={$waarde}");
    $_ENV['AI_MODEL'] = $_SERVER['AI_MODEL'] = $waarde;

    try {
        $this->refreshApplication();

        expect(config('ai.model'))->toBe('claude-haiku-4-5-20251001')
            ->and(Filament::getPanel('admin')->getPlugin('filament-copilot')->getModel())
            ->toBe('claude-haiku-4-5-20251001');
    } finally {
        putenv('AI_MODEL');
        unset($_ENV['AI_MODEL'], $_SERVER['AI_MODEL']);
    }
})->with([
    'leeg' => '',
    'null' => 'null',
]);
