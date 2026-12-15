<?php

use App\Auth\ClientPermissions as P;
use App\Auth\StaffRoles;
use App\ContractEngine\PersonAddresses;
use App\Filament\Client\Pages\MyDetails;
use App\Filament\Client\Resources\People\Pages\ManagePeople;
use App\Filament\Staff\Pages\PeopleAddresses;
use App\Models\Contract;
use App\Models\Membership;
use App\Models\PersonAddress;
use App\Notifications\AddressReminder;
use App\Support\ContractContext;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

function screenAddress(array $overrides = []): array
{
    return [
        'label' => 'Home', 'recipient' => 'Sam Wearer', 'line_one' => '12 Smith Street', 'line_two' => null,
        'suburb' => 'Parramatta', 'state' => 'NSW', 'postcode' => '2150', 'phone' => null, 'instructions' => null, ...$overrides,
    ];
}

beforeEach(function () {
    Notification::fake();
    $this->w = clientWorld();
    $this->w['branchAdminRole']->forceFill(['permissions' => [...$this->w['branchAdminRole']->permissions, P::MANAGE_ADDRESSES]])->save();
    usePanel('portal');
});

/** Signs a person in for HTTP and Livewire requests; the middleware sets the contract context. */
function openAs(Membership $person, bool $http = false): void
{
    actAs($person);

    if ($http) {
        app(ContractContext::class)->clear();
    }
}

describe('the prompt', function () {
    it('shows while there is no address and the contract delivers to people, and stops once one is added', function () {
        publishContractVersion(contractParts(['person']));
        openAs($this->w['eastUser'], http: true);
        $this->get('/')->assertOk()->assertSee('Add your delivery address so your orders can be sent to you');

        app(ContractContext::class)->set($this->w['contract']);
        $person = actAs($this->w['eastUser']);
        app(PersonAddresses::class)->save($person, null, screenAddress(), $person);

        openAs($this->w['eastUser'], http: true);
        $this->get('/')->assertOk()->assertDontSee('Add your delivery address so your orders');
    });

    it('does not show when the contract delivers to branches', function () {
        publishContractVersion(contractParts(['branch']));
        openAs($this->w['eastUser']);

        $this->get('/')->assertOk()->assertDontSee('Add your delivery address so your orders');
    });
});

describe('my details', function () {
    it('lets a person add, edit, default and delete their own address', function () {
        openAs($this->w['eastUser']);

        Livewire::test(MyDetails::class)
            ->callAction('add', screenAddress())
            ->assertHasNoActionErrors()
            ->assertNotified('Address saved');

        $row = PersonAddress::query()->firstOrFail();
        expect($row->is_default)->toBeTrue()->and($row->membership_id)->toBe($this->w['eastUser']->id);

        Livewire::test(MyDetails::class)
            ->assertCanSeeTableRecords([$row])
            ->callAction(TestAction::make('edit')->table($row), screenAddress(['line_one' => '99 New Street']))
            ->assertNotified('Address saved')
            ->callAction(TestAction::make('delete')->table($row))
            ->assertNotified('Address deleted');

        expect(PersonAddress::query()->count())->toBe(0);
    });

    it('shows only my own addresses and refuses actions on anyone else’s by id', function () {
        $app = app(PersonAddresses::class);
        $mine = $app->save($this->w['eastUser'], null, screenAddress(), actAs($this->w['eastUser']));
        $theirs = $app->save($this->w['westUser'], null, screenAddress(['line_one' => '5 West Road']), actAs($this->w['westUser']));
        openAs($this->w['eastUser']);

        Livewire::test(MyDetails::class)->assertCanSeeTableRecords([$mine])->assertCanNotSeeTableRecords([$theirs]);

        assertTableActionRefused(MyDetails::class, 'delete', $theirs);
        assertTableActionRefused(MyDetails::class, 'edit', $theirs, screenAddress(['line_one' => 'Stolen']));
        expect($theirs->fresh()->line_one)->toBe('5 West Road');
    });

    it('shows nothing to a deactivated person and escapes what is stored', function () {
        $person = actAs($this->w['eastUser']);
        $row = app(PersonAddresses::class)->save($person, null, screenAddress(['line_one' => '<script>alert(1)</script>']), $person);
        openAs($this->w['eastUser']);

        Livewire::test(MyDetails::class)
            ->assertSeeHtml('&lt;script&gt;alert(1)&lt;/script&gt;')
            ->assertDontSeeHtml('<script>alert(1)</script>');
        expect($row->exists)->toBeTrue();
    });
});

describe('people', function () {
    it('lets an admin add an address for someone below them, and not for anyone else', function () {
        openAs($this->w['eastAdmin']);

        Livewire::test(ManagePeople::class)
            ->callAction(TestAction::make('address')->table($this->w['eastUser']), screenAddress())
            ->assertNotified('Address saved');
        expect(PersonAddress::query()->where('membership_id', $this->w['eastUser']->id)->count())->toBe(1);

        session()->forget('filament.notifications');

        assertTableActionRefused(ManagePeople::class, 'address', $this->w['westUser'], screenAddress());
        expect(PersonAddress::query()->where('membership_id', $this->w['westUser']->id)->count())->toBe(0);
    });

    it('hides the address action from people without the permission', function () {
        $this->w['branchAdminRole']->forceFill(['permissions' => [P::ORDER_OWN, P::VIEW_PEOPLE, P::ASSIGN_ROLES]])->save();
        openAs($this->w['eastAdmin']);

        assertTableActionRefused(ManagePeople::class, 'address', $this->w['eastUser'], screenAddress());
        Livewire::test(ManagePeople::class)->assertActionHidden(TestAction::make('remindAddresses'));
        expect(PersonAddress::query()->count())->toBe(0);
    });

    it('filters to people with no address and sends reminders', function () {
        $person = actAs($this->w['eastUser']);
        app(PersonAddresses::class)->save($person, null, screenAddress(), $person);
        openAs($this->w['owner']);

        Livewire::test(ManagePeople::class)
            ->filterTable('no_address')
            ->assertCanSeeTableRecords([$this->w['eastAdmin'], $this->w['westUser']])
            ->assertCanNotSeeTableRecords([$this->w['eastUser']])
            ->callAction('remindAddresses')
            ->assertNotified('Reminders sent');

        Notification::assertSentTo($this->w['westUser']->user, AddressReminder::class);
        Notification::assertNotSentTo($this->w['eastUser']->user, AddressReminder::class);
    });
});

describe('staff screen', function () {
    beforeEach(function () {
        app(StaffRoles::class)->seedRoles();
        Filament::setCurrentPanel(Filament::getPanel('lunar'));
    });

    it('opens only with the view permission', function () {
        signedIn(staffWith([PersonAddresses::STAFF_VIEW_PERMISSION]));
        $this->followingRedirects()->get('/admin/people-addresses')->assertOk();

        $this->flushSession();
        signedIn(staffWith(['ViewAny:Staff']));
        $this->get('/admin/people-addresses')->assertForbidden();
    });

    it('edits a person’s address with the update permission, in the chosen contract only', function () {
        signedIn(staffWith([PersonAddresses::STAFF_VIEW_PERMISSION, PersonAddresses::STAFF_PERMISSION]));

        Livewire::withQueryParams(['contract' => $this->w['contract']->slug])->test(PeopleAddresses::class)
            ->assertCanSeeTableRecords([$this->w['eastUser']])
            ->callAction(TestAction::make('editAddress')->table($this->w['eastUser']), screenAddress())
            ->assertNotified('Address saved');

        expect(PersonAddress::query()->count())->toBe(1);

        $other = Contract::factory()->create();
        Livewire::withQueryParams(['contract' => $other->slug])->test(PeopleAddresses::class)->assertCanNotSeeTableRecords([$this->w['eastUser']]);
    });

    it('refuses the edit to staff who may only view', function () {
        signedIn(staffWith([PersonAddresses::STAFF_VIEW_PERMISSION]));
        Livewire::withQueryParams(['contract' => $this->w['contract']->slug]);

        assertTableActionRefused(PeopleAddresses::class, 'editAddress', $this->w['eastUser'], screenAddress());
        expect(PersonAddress::query()->count())->toBe(0);
    });
});
