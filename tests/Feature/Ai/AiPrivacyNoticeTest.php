<?php

declare(strict_types=1);

use App\Enums\VerenigingRol;
use App\Exceptions\Ai\AiKeyMissingException;
use App\Filament\Pages\CoachPage;
use App\Filament\Resources\CoachSessies\CoachSessieResource;
use App\Filament\Resources\CoachSessies\Pages\ListCoachSessies;
use App\Models\Session;
use App\Models\User;
use App\Models\Vereniging;
use App\Models\Weapon;
use App\Services\Ai\ShooterCoach;
use App\Support\Ai\AiPrivacyNotice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Laravel\Pennant\Feature;
use Livewire\Livewire;

uses(RefreshDatabase::class);

// #132: de app beloofde op drie plekken plus in de docs dat data de server niet
// verlaat, terwijl de AI-coach sessie- en wapengegevens naar Anthropic stuurt.
// Deze tests pinnen vast dat die belofte weg is en dat wat er nu staat klopt met
// wat ShooterCoach daadwerkelijk meestuurt.

test('de privacytekst noemt de ontvanger, de uitschakelroute en de gedeelde velden', function (): void {
    $panel = AiPrivacyNotice::panel();

    expect($panel)
        ->toContain('api.anthropic.com')
        ->toContain('FEATURE_AIMTRACK_AI')
        ->toContain('serienummer')
        ->toContain('opslaglocatie')
        ->toContain('vereniging')
        ->toContain('eerdere AI-uitkomsten')
        ->and(AiPrivacyNotice::intro())->toContain('api.anthropic.com')
        ->and(AiPrivacyNotice::intro())->toContain(AiPrivacyNotice::FEATURE_FLAG)
        ->and(AiPrivacyNotice::landingCheckItem())->toContain('Anthropic')
        ->and(AiPrivacyNotice::landingCheckItem())->toContain(AiPrivacyNotice::FEATURE_FLAG);
});

test('de ontvanger volgt de geconfigureerde endpoints', function (): void {
    config([
        'ai.base_url' => 'https://proxy.example.test',
        'ai.providers.anthropic.url' => 'https://gateway.example.test/v1',
    ]);

    expect(AiPrivacyNotice::provider())->toBe('Anthropic (proxy.example.test, gateway.example.test)')
        ->and(AiPrivacyNotice::panel())->not->toContain('api.anthropic.com')
        ->and(AiPrivacyNotice::panel())->toContain('gateway.example.test');
});

test('de openbare landingspagina toont de host van een interne proxy niet', function (): void {
    config([
        'ai.base_url' => 'https://proxy.intern.test',
        'ai.providers.anthropic.url' => 'https://gateway.intern.test/v1',
    ]);

    $this->get('/')
        ->assertOk()
        ->assertSee('naar Anthropic')
        ->assertDontSee('intern.test');
});

test('de uitleg noemt een vraag alleen bij de chat', function (): void {
    expect(AiPrivacyNotice::panel())
        ->toContain('in de chat je vraag, bij een reflectie of wapeninzicht een opdracht die AimTrack zelf opstelt');
});

test('geen enkele privacytekst belooft nog dat data de server niet verlaat', function (): void {
    $teksten = [
        AiPrivacyNotice::intro(),
        AiPrivacyNotice::panel(),
        AiPrivacyNotice::landingCheckItem(),
        AiPrivacyNotice::landingCard(),
    ];

    foreach ($teksten as $tekst) {
        expect($tekst)
            ->not->toContain('verlaat de server')
            ->not->toContain('Alles draait lokaal')
            ->not->toContain('eigen instance');
    }
});

test('de wapenprompt stuurt het serienummer en de opslaglocatie echt mee', function (): void {
    Http::fake([
        'api.anthropic.com/*' => Http::response([
            'content' => [[
                'type' => 'text',
                'text' => json_encode([
                    'summary' => 'Consistent.',
                    'patterns' => [],
                    'suggestions' => [],
                ]),
            ]],
        ], 200),
    ]);

    $user = User::factory()->create(['anthropic_api_key' => 'sk-ant-user-key']);
    $weapon = Weapon::factory()->create([
        'user_id' => $user->id,
        'serial_number' => 'SN-TEST-4711',
        'storage_location' => 'Kluis A',
    ]);

    (new ShooterCoach(
        model: 'claude-haiku-4-5-20251001',
        baseUrl: 'https://api.anthropic.com',
    ))->generateWeaponInsight($weapon);

    // Dit toetst de echte HTTP-body. Welke velden per pad meegaan, in beide
    // richtingen, toetst AiDataFlowTest.
    Http::assertSent(function (Request $r): bool {
        $prompt = $r['messages'][0]['content'];

        return str_contains($prompt, 'SN-TEST-4711')
            && str_contains($prompt, 'Kluis A');
    });

    expect(AiPrivacyNotice::panel())
        ->toContain('serienummer')
        ->toContain('opslaglocatie');
});

test('zonder API-key gaat er geen enkele call naar buiten', function (): void {
    Http::fake();

    $user = User::factory()->create(['anthropic_api_key' => null]);
    $weapon = Weapon::factory()->create(['user_id' => $user->id]);

    expect(fn () => (new ShooterCoach(
        model: 'claude-haiku-4-5-20251001',
        baseUrl: 'https://api.anthropic.com',
    ))->generateWeaponInsight($weapon))->toThrow(AiKeyMissingException::class);

    Http::assertNothingSent();
});

test('de gebruikersdocumentatie vertelt hetzelfde verhaal als de app', function (): void {
    $docs = file_get_contents(base_path('docs/user/README.md'));

    expect($docs)
        ->toContain('api.anthropic.com')
        ->toContain('FEATURE_AIMTRACK_AI')
        ->toContain('serienummer')
        ->toContain('opslaglocatie')
        ->toContain(AiPrivacyNotice::PURGE_COMMAND)
        ->not->toContain('je data verlaat je')
        ->not->toContain('verlaat de server niet')
        ->not->toContain('verlaat er niets')
        ->not->toContain('blijft op je eigen')
        ->not->toContain('alleen de AI-coach');
});

/**
 * Het menu vraagt de vlag bij elke pagina op ({@see CoachPage::shouldRegisterNavigation()}),
 * en Pennant bewaart hem dan. Eén keer /admin openen is dus genoeg om hem vast te leggen.
 */
test('uitzetten geldt pas na een purge voor wie al eens heeft ingelogd, ook zonder de AI te gebruiken', function (): void {
    $zetVlag = function (string $waarde): void {
        putenv(AiPrivacyNotice::FEATURE_FLAG.'='.$waarde);
        $_ENV[AiPrivacyNotice::FEATURE_FLAG] = $waarde;
        $_SERVER[AiPrivacyNotice::FEATURE_FLAG] = $waarde;
        Feature::flushCache();
    };

    $eerder = User::factory()->create();
    $nieuw = User::factory()->create();

    try {
        $zetVlag('true');
        $this->actingAs($eerder)->get('/admin')->assertOk();

        $zetVlag('false');
        expect(Feature::for($eerder)->active('aimtrack-ai'))->toBeTrue()
            ->and(Feature::for($nieuw)->active('aimtrack-ai'))->toBeFalse();

        Artisan::call(str_replace('php artisan ', '', AiPrivacyNotice::PURGE_COMMAND));
        Feature::flushCache();

        expect(Feature::for($eerder)->active('aimtrack-ai'))->toBeFalse();
    } finally {
        putenv(AiPrivacyNotice::FEATURE_FLAG);
        unset($_ENV[AiPrivacyNotice::FEATURE_FLAG], $_SERVER[AiPrivacyNotice::FEATURE_FLAG]);
    }

    $teksten = [
        AiPrivacyNotice::panel(),
        file_get_contents(base_path('docs/user/README.md')),
        file_get_contents(base_path('docs/user/ai-coach.md')),
        file_get_contents(base_path('docs/ai.md')),
    ];

    foreach ($teksten as $tekst) {
        expect(preg_replace('/\s+/', ' ', $tekst))
            ->toContain(AiPrivacyNotice::PURGE_COMMAND)
            ->not->toContain('wie de AI al gebruikte');
    }
});

/**
 * De vlag staat in beide tests aan voor de ingelogde gebruiker zelf. Zo komt de 403
 * van de ontbrekende key en niet van de vlag, en wordt de eerste test rood als de
 * key-check uit AimtrackFeatureToggle::aiEnabled() verdwijnt. Dat de chat dan ook de
 * key van de gebruiker meestuurt en niet de serverkey, toetst
 * InjectUserAnthropicKeyTest door de volledige stack.
 */
test('zonder API-key weigert de chat en gaat er niets naar buiten', function (): void {
    Http::fake();
    config(['ai.providers.anthropic.key' => null]);

    $user = User::factory()->create(['anthropic_api_key' => null]);
    Feature::for($user)->activate('aimtrack-ai');

    $this->actingAs($user)
        ->postJson('/copilot/stream', ['message' => 'Hoe was mijn laatste sessie?', 'panel_id' => 'admin'])
        ->assertForbidden();

    Http::assertNothingSent();
});

test('met een API-key en de vlag aan laat de chat de vraag wel door', function (): void {
    Http::fake();

    $user = User::factory()->create(['anthropic_api_key' => 'sk-ant-heeft-wel-een-key']);
    Feature::for($user)->activate('aimtrack-ai');

    $this->actingAs($user)
        ->postJson('/copilot/stream', ['message' => 'Hoe was mijn laatste sessie?', 'panel_id' => 'admin'])
        ->assertOk();
});

test('de gebruikersdocumentatie noemt de externe bronnen die de browser laadt', function (): void {
    $docs = file_get_contents(base_path('docs/user/README.md'));

    $panel = $this->actingAs(User::factory()->create())->get('/admin')->assertOk()->getContent();
    $landing = $this->get('/')->assertOk()->getContent();

    // Alleen wat de browser zelf laadt: stylesheets, preconnects, scripts en
    // afbeeldingen. Gewone links naar buiten (GitHub, de KNSA) volgt de browser pas
    // als je erop klikt.
    preg_match_all('#<(?:link|script|img)\b[^>]*\b(?:href|src)="https?://([a-z0-9.-]+)#i', $panel.$landing, $matches);
    $appHost = parse_url(config('app.url'), PHP_URL_HOST);
    $hosts = collect($matches[1])
        ->reject(fn (string $host): bool => $host === $appHost)
        ->unique()
        ->values();

    // Precies deze ene: sinds #128 komen de lettertypes van de eigen server.
    expect($hosts->all())->toBe(['ui-avatars.com'])
        ->and($docs)->toContain('ui-avatars.com');

    expect($docs)
        ->not->toContain('Google Fonts')
        ->not->toContain('Bunny Fonts')
        ->not->toContain('Van zichzelf stuurt AimTrack alleen')
        ->not->toContain('gaat er alleen iets naar buiten als');
});

test('elke omgevingsvariabele die de gebruikersdocs noemen bestaat ook in de repo', function (): void {
    $docs = file_get_contents(base_path('docs/user/README.md'));

    preg_match_all('/`([A-Z][A-Z0-9]*_[A-Z0-9_]+)`/', $docs, $matches);
    $variabelen = array_unique($matches[1]);

    expect($variabelen)->not->toBeEmpty();

    // ANTHROPIC_URL komt uit de config van laravel/ai zelf, die Laravel samenvoegt.
    $bronnen = collect([base_path('.env.example'), base_path('docker/compose.prod.yml'), base_path('vendor/laravel/ai/config/ai.php')])
        ->merge(glob(base_path('config/*.php')))
        ->merge(glob(base_path('app/Providers/*.php')))
        ->map(fn (string $pad): string => (string) file_get_contents($pad))
        ->implode("\n");

    foreach ($variabelen as $variabele) {
        expect($bronnen)->toContain($variabele);
    }
});

/**
 * De docs beloofden dat je data binnen je eigen account blijft. Coaches en beheerders
 * van je vereniging lezen je sessies mee, dus de docs moeten dat zeggen.
 */
test('de docs zeggen dat een coach van je vereniging je sessies kan inzien', function (): void {
    $vereniging = Vereniging::factory()->create();
    [$lid, $coach] = User::factory()->count(2)->create()->all();
    $vereniging->members()->attach($lid, ['role' => VerenigingRol::Member->value]);
    $vereniging->members()->attach($coach, ['role' => VerenigingRol::Coach->value]);
    $coach->switchVereniging($vereniging);

    $session = Session::factory()->for($lid)->create();

    $this->actingAs($coach);

    // In de lijst zodra je lid bent, openen pas als het je actieve vereniging is.
    expect(CoachSessieResource::getEloquentQuery()->pluck('id')->all())->toBe([$session->id])
        ->and($coach->can('view', $session->fresh()))->toBeFalse();

    $lid->switchVereniging($vereniging);

    expect($coach->can('view', $session->fresh()))->toBeTrue()
        ->and($coach->can('update', $session->fresh()))->toBeFalse();

    // Wat een coach te zien krijgt, moet ook in de docs staan: de naam wel, het e-mailadres niet.
    Livewire::test(ListCoachSessies::class)
        ->assertCanSeeTableRecords([$session])
        ->assertSee($lid->name)
        ->assertDontSee($lid->email);

    $readme = preg_replace('/\s+/', ' ', file_get_contents(base_path('docs/user/README.md')));
    $aiCoach = preg_replace('/\s+/', ' ', file_get_contents(base_path('docs/user/ai-coach.md')));

    expect($readme)->toContain('de coaches en beheerders daarvan je sessies in een lijst, met je naam, datum, baan en score')
        ->and($readme)->toContain('Je e-mailadres ziet alleen een beheerder van de vereniging')
        ->and($aiCoach)->toContain('beheerders van je vereniging kunnen je sessies wel inzien')
        ->and($aiCoach)->not->toContain('blijft je data bij je eigen account');
});
