<?php

namespace App\Providers\Filament;

use App\Support\Features\AimtrackFeatureToggle;
use EslamRedaDiv\FilamentCopilot\FilamentCopilotPlugin;
use Filament\Actions\Action;
use Filament\Auth\Pages\EmailVerification\EmailVerificationPrompt;
use Filament\Auth\Pages\Register;
use Filament\FontProviders\LocalFontProvider;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\View\PanelsRenderHook;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\HtmlString;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        $registrationEnabled = (bool) config('auth.registration_enabled');

        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->login()
            ->passwordReset()
            ->registration($registrationEnabled ? Register::class : null)
            ->emailVerification(
                $registrationEnabled ? EmailVerificationPrompt::class : null,
                isRequired: $registrationEnabled,
            )
            ->profile()
            ->brandLogo(fn (): HtmlString => new HtmlString(
                Blade::render('<x-aimtrack.wordmark size="28" />')
            ))
            ->darkModeBrandLogo(fn (): HtmlString => new HtmlString(
                Blade::render('<x-aimtrack.wordmark size="28" />')
            ))
            ->favicon(fn (): string => asset('img/aimtrack-logo.svg'))
            ->colors([
                'primary' => Color::hex('#64f4b3'),
            ])
            ->font('Inter', provider: LocalFontProvider::class)
            ->viteTheme('resources/css/filament/admin/theme.css')
            ->darkMode(true, isForced: true)
            ->sidebarWidth('14rem')
            ->navigationGroups(['LOG', 'INZICHT', 'BEHEER'])
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\\Filament\\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\\Filament\\Pages')
            ->pages([])
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\\Filament\\Widgets')
            ->widgets([])
            ->userMenuItems([
                Action::make('landing-page')
                    ->label('Terug naar landingpage')
                    ->icon('heroicon-o-document-text')
                    ->url(fn (): string => route('welcome'))
                    ->openUrlInNewTab(),
            ])
            ->renderHook(
                PanelsRenderHook::AUTH_LOGIN_FORM_AFTER,
                fn (): string => view('filament.auth.login-extras')->render(),
            )
            ->renderHook(
                PanelsRenderHook::SIDEBAR_LOGO_AFTER,
                fn (): string => <<<'HTML'
                    <div style="margin-top: 0.375rem; font-family: var(--at-font-mono); font-size: var(--at-text-micro); letter-spacing: 0.12em; color: var(--at-muted);">
                        self-hosted
                    </div>
                HTML,
            )
            ->renderHook(
                PanelsRenderHook::HEAD_END,
                fn (): string => $this->aimTrackDesignAssets(),
            )
            ->renderHook(
                PanelsRenderHook::HEAD_END,
                fn (): string => <<<'HTML'
                    <style>
                        .copilot-chat-widget { max-width: min(1024px, 70vw) !important; }
                        /* De Copilot-widget heeft eigen CSS waarvan de dark:-varianten
                           niet consistent activeren onder het geforceerde dark panel,
                           wat wit-op-wit input gaf. Forceer leesbaar contrast. */
                        .copilot-chat-widget { background-color: var(--at-panel) !important; color: var(--at-text); }
                        .copilot-chat-widget form { background-color: var(--at-panel-2) !important; }
                        .copilot-chat-widget textarea,
                        .copilot-chat-widget input[type="text"] {
                            color: var(--at-text) !important;
                            -webkit-text-fill-color: var(--at-text) !important;
                            background-color: transparent !important;
                        }
                        .copilot-chat-widget textarea::placeholder,
                        .copilot-chat-widget input[type="text"]::placeholder {
                            color: var(--at-muted) !important;
                        }
                    </style>
                HTML,
            )
            ->middleware([
                // Core Laravel stack; uitbreidbaar met locale middleware.
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                ShareErrorsFromSession::class,
                VerifyCsrfToken::class,
                SubstituteBindings::class,
            ])
            ->authMiddleware([
                Authenticate::class,
            ])
            ->plugins([
                FilamentCopilotPlugin::make()
                    ->provider('anthropic')
                    // Eén plek voor het model: AI_MODEL via config/ai.php (#239).
                    ->model(config('ai.model'))
                    // De system prompt staat in config/filament-copilot.php. Met een lege
                    // "extra" prompt voorkomen we dat het package diezelfde config-prompt
                    // nog een tweede keer als "## Additional Instructions" toevoegt.
                    ->systemPrompt('')
                    ->rateLimitEnabled()
                    ->memoryEnabled()
                    ->authorizeUsing(fn (): bool => app(AimtrackFeatureToggle::class)->aiEnabled()),
            ])
            ->databaseTransactions()
            ->spa();
    }

    /**
     * Inject design-token CSS variables (Signal Mint dark) and the self-hosted
     * webfont stylesheet into the Filament admin panel <head>. The panel font
     * uses LocalFontProvider without a URL, so Filament emits no font link of
     * its own (no Bunny Fonts, #128) and relies on the @font-face from here.
     * Source of truth lives at resources/css/aimtrack-tokens.css and the
     * design handoff under
     * .ai/design-handoff/project/design-tokens.jsx.
     */
    private function aimTrackDesignAssets(): string
    {
        // Single source of truth: de <x-aimtrack.head-assets> component levert
        // dezelfde webfonts + token-CSS aan zowel dit panel als de publieke
        // landingspagina, zodat de twee nooit uit elkaar kunnen lopen.
        return Blade::render('<x-aimtrack.head-assets />');
    }
}
