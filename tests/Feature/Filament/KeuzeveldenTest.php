<?php

declare(strict_types=1);

use App\Filament\Resources\SessionResource\Pages\CreateSession;
use App\Filament\Resources\SessionResource\Pages\EditSession;
use App\Filament\Resources\SessionResource\Pages\ListSessions;
use App\Filament\Resources\WeaponResource\Pages\CreateWeapon;
use App\Filament\Resources\WeaponResource\Pages\EditWeapon;
use App\Filament\Resources\WeaponResource\RelationManagers\SessionWeaponsRelationManager;
use App\Models\AmmoType;
use App\Models\Location;
use App\Models\Session;
use App\Models\SessionWeapon;
use App\Models\User;
use App\Models\Weapon;
use Filament\Actions\Testing\TestAction;
use Livewire\Livewire;

/*
 * Keuzevelden en filters van sessies en wapens.
 */

beforeEach(function (): void {
    $this->gebruikerA = User::factory()->create();
    $this->gebruikerB = User::factory()->create();

    $this->actingAs($this->gebruikerA);
});

function locatieVan(User $user, string $naam): Location
{
    return Location::query()->create([
        'user_id' => $user->id,
        'name' => $naam,
        'is_range' => true,
        'is_storage' => true,
    ]);
}

function munitieVan(User $user, string $naam): AmmoType
{
    return AmmoType::query()->create(['user_id' => $user->id, 'name' => $naam, 'caliber' => '9×19 mm']);
}

it('vult bij een sessie de naam van de gekozen locatie in', function (string $veld, string $naamveld): void {
    $recordB = locatieVan($this->gebruikerB, 'Locatie B');
    $recordA = locatieVan($this->gebruikerA, 'Eigen locatie');

    Livewire::test(CreateSession::class)
        ->set("data.{$veld}", $recordB->id)
        ->assertSet("data.{$naamveld}", null)
        ->assertDontSee('Locatie B')
        ->set("data.{$veld}", $recordA->id)
        ->assertSet("data.{$naamveld}", 'Eigen locatie');
})->with([
    'baan' => ['range_location_id', 'range_name'],
    'locatie' => ['location_id', 'location'],
]);

it('vult bij een sessiewapen de naam van de gekozen munitie in', function (): void {
    $recordB = munitieVan($this->gebruikerB, 'Munitie B');
    $recordA = munitieVan($this->gebruikerA, 'Eigen munitie');

    $component = Livewire::test(CreateSession::class)
        ->fillForm(['sessionWeapons' => [['rounds_fired' => 10, 'flyers_count' => 0]]]);

    $rij = 'data.sessionWeapons.'.array_key_first($component->get('data.sessionWeapons'));

    $component
        ->set("{$rij}.ammo_type_id", $recordB->id)
        ->assertSet("{$rij}.ammo_type", null)
        ->assertDontSee('Munitie B')
        ->set("{$rij}.ammo_type_id", $recordA->id)
        ->assertSet("{$rij}.ammo_type", 'Eigen munitie');
});

it('vult bij een wapen de naam van de gekozen opslaglocatie in', function (): void {
    $recordB = locatieVan($this->gebruikerB, 'Kluis B');
    $recordA = locatieVan($this->gebruikerA, 'Eigen kluis');

    Livewire::test(CreateWeapon::class)
        ->set('data.storage_location_id', $recordB->id)
        ->assertSet('data.storage_location', null)
        ->assertDontSee('Kluis B')
        ->set('data.storage_location_id', $recordA->id)
        ->assertSet('data.storage_location', 'Eigen kluis');
});

it('vult bij een sessie van een wapen de naam van de gekozen munitie in', function (): void {
    $weapon = Weapon::factory()->for($this->gebruikerA)->create();
    $recordB = munitieVan($this->gebruikerB, 'Munitie B');
    $recordA = munitieVan($this->gebruikerA, 'Eigen munitie');

    Livewire::test(SessionWeaponsRelationManager::class, [
        'ownerRecord' => $weapon,
        'pageClass' => EditWeapon::class,
    ])
        ->mountAction(TestAction::make('create')->table())
        ->set('mountedActions.0.data.ammo_type_id', $recordB->id)
        ->assertSet('mountedActions.0.data.ammo_type', null)
        ->assertDontSee('Munitie B')
        ->set('mountedActions.0.data.ammo_type_id', $recordA->id)
        ->assertSet('mountedActions.0.data.ammo_type', 'Eigen munitie');
});

it('filtert de sessielijst op wapen', function (): void {
    $sessies = [];

    foreach ([[$this->gebruikerA, 'Eigen wapen'], [$this->gebruikerA, 'Tweede eigen wapen'], [$this->gebruikerB, 'Wapen B']] as [$user, $naam]) {
        $weapon = Weapon::factory()->for($user)->create(['name' => $naam]);
        $session = Session::factory()->create(['user_id' => $user->id]);
        SessionWeapon::factory()->create(['session_id' => $session->id, 'weapon_id' => $weapon->id]);
        $sessies[$naam] = [$weapon, $session];
    }

    Livewire::test(ListSessions::class)
        ->assertSee('Eigen wapen')
        ->assertDontSee('Wapen B')
        ->filterTable('weapon', $sessies['Eigen wapen'][0]->id)
        ->assertCanSeeTableRecords([$sessies['Eigen wapen'][1]])
        ->assertCanNotSeeTableRecords([$sessies['Tweede eigen wapen'][1], $sessies['Wapen B'][1]]);
});

it('valideert de locatie bij het opslaan van een sessie', function (string $veld): void {
    $recordB = locatieVan($this->gebruikerB, 'Locatie B');
    $session = Session::factory()->create(['user_id' => $this->gebruikerA->id]);

    Livewire::test(EditSession::class, ['record' => $session->getKey()])
        ->set("data.{$veld}", $recordB->id)
        ->call('save')
        ->assertHasFormErrors([$veld]);

    expect($session->refresh()->{$veld})->not->toBe($recordB->id);
})->with(['range_location_id', 'location_id']);

it('valideert de opslaglocatie bij het opslaan van een wapen', function (): void {
    $recordB = locatieVan($this->gebruikerB, 'Kluis B');
    $weapon = Weapon::factory()->for($this->gebruikerA)->create(['caliber' => '9×19 mm']);

    Livewire::test(EditWeapon::class, ['record' => $weapon->getKey()])
        ->set('data.storage_location_id', $recordB->id)
        ->call('save')
        ->assertHasFormErrors(['storage_location_id']);

    expect($weapon->refresh()->storage_location_id)->not->toBe($recordB->id);
});

it('valideert wapen en munitie van een sessiewapen', function (): void {
    $wapenA = Weapon::factory()->for($this->gebruikerA)->create();
    $wapenB = Weapon::factory()->for($this->gebruikerB)->create();
    $munitieB = munitieVan($this->gebruikerB, 'Munitie B');

    foreach ([
        ['weapon_id' => $wapenB->id],
        ['weapon_id' => $wapenA->id, 'ammo_type_id' => $munitieB->id],
    ] as $rij) {
        Livewire::test(CreateSession::class)
            ->fillForm([
                'date' => '2026-05-20',
                'sessionWeapons' => [[...$rij, 'rounds_fired' => 10, 'flyers_count' => 0]],
                'attachments' => [],
            ])
            ->call('create')
            ->assertHasFormErrors();
    }

    expect(Session::query()->where('user_id', $this->gebruikerA->id)->count())->toBe(0);
});
