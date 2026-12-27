<?php

use Illuminate\Support\Facades\Http;
use Mockery\MockInterface;
use Sentry\SentrySdk;
use Sentry\State\HubInterface;
use Tests\TestCase;

uses(TestCase::class)->in('Feature', 'Unit');

/*
 * Browsertests (pest-plugin-browser) draaien tegen de echte pagina, dus met de
 * gebouwde Vite-assets (npm run build) in plaats van de withoutVite() uit de
 * TestCase. Ze vallen buiten de testsuites in phpunit.xml en draaien apart met
 * `vendor/bin/pest tests/Browser`; zie docs/AimTrack/tech/browsertests.md.
 */
uses(TestCase::class)
    ->beforeEach(fn () => $this->withVite())
    ->in('Browser');

/**
 * Vervangt de Sentry-hub door een mock. Integration::handles() meldt via
 * SentrySdk::getCurrentHub(), dus die wordt ook omgezet. Andere hub-methodes
 * (breadcrumbs, scope) worden genegeerd, maar captureException is strikt: elke
 * melding die de test niet met shouldReceive('captureException') verwacht,
 * laat de test falen.
 */
function fakeSentryHub(): MockInterface
{
    $hub = Mockery::mock(HubInterface::class)->shouldIgnoreMissing();
    $hub->shouldReceive('captureException')->never();

    SentrySdk::setCurrentHub($hub);
    app()->instance('sentry', $hub);

    return $hub;
}

/**
 * Vervangt de Anthropic-API door een geldige SSE-stream met het antwoord "ok".
 */
function nepAnthropicStream(): void
{
    Http::fake([
        'api.anthropic.com/*' => Http::response(implode("\n\n", [
            'event: message_start'."\n".'data: {"type":"message_start","message":{"id":"msg_1","type":"message","role":"assistant","model":"claude-haiku-4-5-20251001","content":[],"usage":{"input_tokens":1,"output_tokens":0}}}',
            'event: content_block_start'."\n".'data: {"type":"content_block_start","index":0,"content_block":{"type":"text","text":""}}',
            'event: content_block_delta'."\n".'data: {"type":"content_block_delta","index":0,"delta":{"type":"text_delta","text":"ok"}}',
            'event: content_block_stop'."\n".'data: {"type":"content_block_stop","index":0}',
            'event: message_delta'."\n".'data: {"type":"message_delta","delta":{"stop_reason":"end_turn"},"usage":{"output_tokens":1}}',
            'event: message_stop'."\n".'data: {"type":"message_stop"}',
        ])."\n\n", 200, ['Content-Type' => 'text/event-stream']),
    ]);
}
