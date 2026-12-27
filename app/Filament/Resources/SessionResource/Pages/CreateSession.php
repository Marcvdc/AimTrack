<?php

declare(strict_types=1);

namespace App\Filament\Resources\SessionResource\Pages;

use App\Filament\Concerns\AssignsOwnerOnCreate;
use App\Filament\Resources\SessionResource;
use App\Models\User;
use Filament\Resources\Pages\CreateRecord;
use Filament\Resources\Pages\CreateRecord\Concerns\HasWizard;
use Filament\Schemas\Components\View as ViewComponent;
use Filament\Schemas\Components\Wizard\Step;
use Filament\Support\Icons\Heroicon;

class CreateSession extends CreateRecord
{
    use AssignsOwnerOnCreate;
    use HasWizard;

    protected static string $resource = SessionResource::class;

    /**
     * Per-gebruiker bordvoorkeuren, getoond als toggles in de stap
     * "Sessie". Gespiegeld vanuit User::preferences zodat de blade
     * de actuele stand toont en togglePreference() direct persisteert.
     *
     * @var array<string, bool>
     */
    public array $boardPreferences = [];

    public function mount(): void
    {
        parent::mount();

        $this->loadBoardPreferences();
    }

    /**
     * Wissel een bekende bordvoorkeur en persisteer 'm op de gebruiker.
     */
    public function togglePreference(string $key): void
    {
        $user = auth()->user();

        if (! $user || ! array_key_exists($key, User::PREFERENCE_DEFAULTS)) {
            return;
        }

        $value = ! $user->preference($key);

        $user->setPreference($key, $value);
        $this->boardPreferences[$key] = $value;
    }

    private function loadBoardPreferences(): void
    {
        $user = auth()->user();

        $this->boardPreferences = collect(array_keys(User::PREFERENCE_DEFAULTS))
            ->mapWithKeys(fn (string $key): array => [
                $key => (bool) $user?->preference($key),
            ])
            ->all();
    }

    /**
     * Range Console nieuwe-sessie wizard in 3 stappen. Het ontwerp
     * (new-session-wizard.jsx) heeft ook een stap "Schoten"; die is er bewust
     * niet, want schoten loggen kan pas op het schotenbord na opslaan (#240).
     *
     * @return array<int, Step>
     */
    public function getSteps(): array
    {
        return [
            Step::make('Wapen')
                ->icon(Heroicon::OutlinedBolt)
                ->description('Welke wapens gebruik je?')
                ->schema([
                    SessionResource::sessionWeaponsRepeater(),
                ]),

            Step::make('Sessie')
                ->icon(Heroicon::OutlinedCalendarDays)
                ->description('Datum, baan en locatie')
                ->columns(2)
                ->schema([
                    ...SessionResource::sessionDetailFields(),
                    ViewComponent::make('filament.resources.sessions.wizard-board-note')
                        ->columnSpanFull(),
                ]),

            Step::make('Notities')
                ->icon(Heroicon::OutlinedPencilSquare)
                ->description('Reflectie en bijlagen')
                ->schema([
                    ...SessionResource::notesFields(),
                    SessionResource::attachmentsRepeater(),
                ]),
        ];
    }

    /**
     * Na afronden direct naar het schotenbord: daar logt de schutter de
     * werkelijke schoten (de board vereist een opgeslagen sessie).
     */
    protected function getRedirectUrl(): string
    {
        return SessionResource::getUrl('shots', ['record' => $this->getRecord()]);
    }
}
