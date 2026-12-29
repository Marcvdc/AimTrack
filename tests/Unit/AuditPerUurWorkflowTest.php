<?php

use Symfony\Component\Yaml\Yaml;

/**
 * Bewaakt de geplande composer audit. Die moet ook draaien als er niemand pusht, en een
 * mislukte controle mag niet groen worden.
 */

/**
 * @return array<string, mixed>
 */
function auditPerUurWorkflow(): array
{
    return Yaml::parseFile(base_path('.github/workflows/audit.yml'));
}

/**
 * @return array<string, mixed>
 */
function auditPerUurStap(): array
{
    $stap = collect(auditPerUurWorkflow()['jobs']['audit']['steps'] ?? [])
        ->first(fn (array $stap): bool => str_contains((string) ($stap['run'] ?? ''), 'composer audit'));

    expect($stap)->not->toBeNull();

    return $stap;
}

it('draait elk uur en is met de hand te starten', function () {
    $aan = auditPerUurWorkflow()['on'];

    expect($aan)->toHaveKey('workflow_dispatch')
        ->and($aan['schedule'] ?? [])->toHaveCount(1)
        ->and($aan['schedule'][0]['cron'])->toMatch('/^[1-5]?\d \* \* \* \*$/');
});

it('heeft alleen leesrechten', function () {
    expect(auditPerUurWorkflow()['permissions'])->toBe(['contents' => 'read'])
        ->and(auditPerUurWorkflow()['jobs']['audit'])->not->toHaveKey('permissions');
});

it('wordt rood bij een advisory of een mislukte controle', function () {
    $stap = auditPerUurStap();

    expect($stap)->not->toHaveKey('continue-on-error')
        ->and($stap)->not->toHaveKey('if')
        ->and(auditPerUurWorkflow()['jobs']['audit'])->not->toHaveKey('continue-on-error')
        ->and($stap['run'])->toContain('composer audit --locked --abandoned=ignore')
        ->and($stap['run'])->toContain('status=${PIPESTATUS[0]}')
        ->and($stap['run'])->toContain('exit "${status}"')
        ->and($stap['run'])->not->toContain('|| true');
});
