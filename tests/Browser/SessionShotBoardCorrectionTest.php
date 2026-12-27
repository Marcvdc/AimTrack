<?php

use App\Models\Session;
use App\Models\SessionShot;
use App\Models\SessionTurnAnalysis;
use App\Models\User;
use App\Services\Sessions\SessionShotService;
use Pest\Browser\Api\AwaitableWebpage;

/*
 * De correctie van een foto-analyse in een echte browser (#55): een marker slepen met
 * muis en vinger, een schot toevoegen en verwijderen, en de beurt bevestigen. De
 * helpers voor het bord staan in SessionShotBoardTapTest.php.
 */

/**
 * Een beurt zoals die na een geslaagde analyse op het bord staat.
 *
 * @return array{0: Session, 1: SessionShot}
 */
function sessieMetFotoschot(float $x = 0.5, float $y = 0.5): array
{
    $user = User::factory()->create();
    $session = Session::factory()->create(['user_id' => $user->id]);
    $shot = app(SessionShotService::class)->recordShot($session, 0, $x, $y, source: SessionShotService::SOURCE_PHOTO);
    SessionTurnAnalysis::create([
        'session_id' => $session->id,
        'turn_index' => 0,
        'status' => SessionTurnAnalysis::STATUS_DONE,
        'needs_review' => true,
        'review_reason' => 'Controleer de markers en bevestig de beurt.',
    ]);
    test()->actingAs($user);

    return [$session, $shot];
}

/**
 * Een veeg over het bord als reeks pointer-events, in fracties van de bordgrootte.
 * Geeft terug of de browser bij het neerzetten van de vinger mocht scrollen.
 */
function veegScript(string $pointerType, float $vanX, float $vanY, float $naarX, float $naarY): string
{
    return <<<JS
        () => {
            const canvas = document.querySelector('canvas[x-ref=canvas]');
            const rect = canvas.getBoundingClientRect();
            const punt = (deel) => ({
                clientX: rect.left + rect.width * ({$vanX} + ({$naarX} - {$vanX}) * deel),
                clientY: rect.top + rect.height * ({$vanY} + ({$naarY} - {$vanY}) * deel),
            });
            const stuur = (type, deel, target = canvas) => target.dispatchEvent(new PointerEvent(type, {
                bubbles: true, cancelable: true, pointerId: 5, pointerType: '{$pointerType}',
                isPrimary: true, button: 0, ...punt(deel),
            }));

            stuur('pointerdown', 0);

            let magScrollen = true;

            if ('{$pointerType}' === 'touch') {
                const touch = new Touch({ identifier: 5, target: canvas, ...punt(0) });
                magScrollen = canvas.dispatchEvent(new TouchEvent('touchstart', {
                    bubbles: true, cancelable: true, touches: [touch], targetTouches: [touch], changedTouches: [touch],
                }));
            }

            [0.25, 0.5, 0.75, 1].forEach((deel) => stuur('pointermove', deel));
            stuur('pointerup', 1);
            stuur('click', 1);

            return magScrollen;
        }
        JS;
}

/**
 * Wacht tot de server de verplaatsing heeft verwerkt en het bord de sleep loslaat.
 */
function wachtOpVerplaatsing(AwaitableWebpage $page, SessionShot $shot): SessionShot
{
    for ($poging = 0; $poging < 40; $poging++) {
        if ($shot->fresh()->source === SessionShotService::SOURCE_PHOTO_CORRECTED) {
            break;
        }

        $page->wait(0.1);
    }

    return $shot->fresh();
}

it('verplaatst een marker door te slepen, zonder extra schot of verwijdermodal', function (string $pointerType) {
    [$session, $shot] = sessieMetFotoschot();

    $page = $pointerType === 'touch'
        ? visit(shotBoardUrl($session))->on()->mobile()->assertNoJavaScriptErrors()
        : visit(shotBoardUrl($session))->assertNoJavaScriptErrors();
    waitForMarkers($page, 1);

    $magScrollen = $page->script(veegScript($pointerType, 0.5, 0.5, 0.7, 0.3));
    $verplaatst = wachtOpVerplaatsing($page, $shot);

    // De oude fout opende de verwijdermodal pas 2 seconden na het loslaten.
    $page->wait(2.5);

    expect($verplaatst->source)->toBe(SessionShotService::SOURCE_PHOTO_CORRECTED)
        ->and((float) $verplaatst->x_normalized)->toEqualWithDelta(0.7, 0.01)
        ->and((float) $verplaatst->y_normalized)->toEqualWithDelta(0.3, 0.01)
        ->and($session->shots()->count())->toBe(1)
        ->and(deleteModalIsVisible($page))->toBeFalse();

    if ($pointerType === 'touch') {
        expect($magScrollen)->toBeFalse('De pagina scrolt mee tijdens het slepen van een marker.');
    }

    $page->assertNoJavaScriptErrors();
})->with(['mouse', 'touch']);

it('laat een veeg naast de markers de pagina scrollen en verandert niets aan de beurt', function () {
    [$session, $shot] = sessieMetFotoschot();

    $page = visit(shotBoardUrl($session))->on()->mobile()->assertNoJavaScriptErrors();
    waitForMarkers($page, 1);

    $magScrollen = $page->script(veegScript('touch', 0.2, 0.8, 0.2, 0.3));
    $page->wait(1);

    expect($magScrollen)->toBeTrue()
        ->and($session->shots()->count())->toBe(1)
        ->and((float) $shot->fresh()->x_normalized)->toBe(0.5);
});

it('corrigeert een beurt op telefoonformaat: toevoegen, verwijderen via de tabel en bevestigen', function () {
    [$session, $shot] = sessieMetFotoschot();

    $page = visit(shotBoardUrl($session))->on()->mobile()->assertNoJavaScriptErrors();
    waitForMarkers($page, 1);

    [$canvas, $box] = shotBoardCanvas($page);
    $canvas->elementHandle()->tap(['position' => ['x' => $box['width'] * 0.3, 'y' => $box['height'] * 0.3]]);
    waitForMarkers($page, 2);

    $page->page()->getByRole('button', ['name' => 'Verwijderen', 'exact' => true])->first()->click();
    // De tabel staat op een telefoon los van de roos; het nummer zegt welk schot het is.
    $page->page()->getByText('Schot 1 verwijderen?')->waitFor(['state' => 'visible']);
    $page->page()->getByRole('button', ['name' => 'Bevestigen', 'exact' => true])->click();
    waitForMarkers($page, 1);

    expect(SessionShot::query()->whereKey($shot->id)->exists())->toBeFalse();

    $page->page()->getByRole('button', ['name' => 'Beurt bevestigen'])->click();
    $page->page()->getByText('Controleer de markers en bevestig de beurt.')->waitFor(['state' => 'hidden']);

    expect(SessionTurnAnalysis::query()->first()->needs_review)->toBeFalse();

    $page->assertNoJavaScriptErrors();
});
