<?php

use App\Auth\StaffRoles;
use App\ContractEngine\AccountAddresses as Addresses;
use App\ContractEngine\ContractVersions;
use App\Filament\Staff\Pages\AccountAddresses;
use App\Filament\Staff\Pages\ContractVersionHistory;
use App\Models\Account;
use App\Models\Audit;
use App\Models\Contract;
use App\Models\ContractVersion;
use App\Support\ContractContext;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function () {
    app(StaffRoles::class)->seedRoles();
    Filament::setCurrentPanel(Filament::getPanel('lunar'));
    $this->a = Contract::factory()->create(['name' => 'Alpha']);
    $this->b = Contract::factory()->create(['name' => 'Bravo']);
    $this->accountA = inContract($this->a, fn () => Account::factory()->create(['name' => 'Alpha branch']));
    $this->accountB = inContract($this->b, fn () => Account::factory()->create(['name' => 'Bravo branch']));
    $this->versionA = inContract($this->a, fn () => publishVersion());
    $this->versionB = inContract($this->b, fn () => publishVersion(contractParts(['sub_agent'])));
});

/** Runs a Livewire test of a contract page as if opened with ?contract=. */
function onContractPage(string $page, Contract $contract): Testable
{
    return Livewire::withQueryParams(['contract' => $contract->id])->test($page);
}

it('opens each page only with its permission', function (string $path, string $permission) {
    signedIn(staffWith([$permission]));
    $this->get($path)->assertOk();

    $this->flushSession();
    signedIn(staffWith(['ViewAny:Staff', ...array_diff([ContractVersions::VIEW_PERMISSION, AccountAddresses::VIEW_PERMISSION], [$permission])]));
    $this->get($path)->assertForbidden();

    $this->flushSession();
    signedIn(staffMember());
    $this->get($path)->assertForbidden();
})->with([
    'contract versions' => ['/admin/contract-versions', ContractVersions::VIEW_PERMISSION],
    'delivery addresses' => ['/admin/delivery-addresses', AccountAddresses::VIEW_PERMISSION],
]);

it('sends guests to sign in and refuses staff without MFA', function (string $path) {
    $this->get($path)->assertRedirect('/admin/login');

    signedIn(staffMember(mfa: false, roles: ['super_admin']));
    $this->get($path)->assertRedirect('/admin/multi-factor-authentication/set-up');
})->with(['/admin/contract-versions', '/admin/delivery-addresses']);

it('shows only the chosen contract’s versions, and 404 for a contract that does not exist', function () {
    signedIn(staffWith([ContractVersions::VIEW_PERMISSION]));

    onContractPage(ContractVersionHistory::class, $this->a)
        ->assertCanSeeTableRecords([$this->versionA])
        ->assertCanNotSeeTableRecords([$this->versionB])
        ->assertSee('Alpha');

    onContractPage(ContractVersionHistory::class, $this->b)->assertCanSeeTableRecords([$this->versionB]);

    $this->get('/admin/contract-versions?contract=999999')->assertNotFound();
});

it('refuses switching contract by tampering with the page state', function () {
    signedIn(staffWith([ContractVersions::VIEW_PERMISSION]));

    onContractPage(ContractVersionHistory::class, $this->a)->set('contractId', $this->b->id);
})->throws(CannotUpdateLockedPropertyException::class);

it('cannot open another contract’s version by id from this contract’s page', function () {
    signedIn(staffWith([ContractVersions::VIEW_PERMISSION]));

    $page = onContractPage(ContractVersionHistory::class, $this->a)
        ->call('mountAction', 'view', [], ['table' => true, 'recordKey' => (string) $this->versionB->id]);

    expect($page->instance()->mountedActions)->toBe([]);

    // The same request for this contract's own version does mount.
    $own = onContractPage(ContractVersionHistory::class, $this->a)
        ->call('mountAction', 'view', [], ['table' => true, 'recordKey' => (string) $this->versionA->id]);
    expect($own->instance()->mountedActions)->toHaveCount(1);
});

it('shows a version’s rules with labels escaped', function () {
    signedIn(staffWith([ContractVersions::VIEW_PERMISSION]));
    $version = inContract($this->a, fn () => publishVersion(contractParts(['branch'], [orderField('x', 'text', false, ['label' => '<script>alert(1)</script>'])])));

    onContractPage(ContractVersionHistory::class, $this->a)
        ->mountAction(TestAction::make('view')->table($version))
        ->assertMountedActionModalSeeHtml('&lt;script&gt;alert(1)&lt;/script&gt;')
        ->assertMountedActionModalDontSeeHtml('<script>alert(1)</script>')
        ->assertMountedActionModalSee('The person’s branch or site');
});

it('publishes a new version from the page, carrying over the latest rules', function () {
    signedIn(staffWith([ContractVersions::VIEW_PERMISSION, ContractVersions::PUBLISH_PERMISSION]));

    onContractPage(ContractVersionHistory::class, $this->a)
        ->mountAction('publish')
        ->assertActionDataSet(['default_destination' => 'branch', 'return_days' => 30])
        ->setActionData([
            'default_destination' => 'sub_agent',
            'other_destinations' => ['branch'],
            'return_days' => 45,
            'fields' => [['label' => 'Cost centre', 'type' => 'text', 'filled_by' => 'orderer', 'shows_on' => ['invoice'], 'required' => true]],
        ])
        ->callMountedAction()
        ->assertHasNoActionErrors()
        ->assertNotified('Version published');

    $latest = inContract($this->a, fn () => ContractVersion::query()->orderByDesc('number')->first());
    expect($latest->number)->toBe(2)
        ->and($latest->snapshot['parts']['delivery'][0]['data']['destinations'])->toBe(['sub_agent', 'branch'])
        ->and($latest->snapshot['windows']['return_days'])->toBe(45)
        ->and($latest->snapshot['parts']['ordering'][0]['data']['fields'][0]['label'])->toBe('Cost centre')
        ->and(inContract($this->b, fn () => ContractVersion::query()->count()))->toBe(1);
});

it('refuses publishing to staff without the publish permission', function () {
    signedIn(staffWith([ContractVersions::VIEW_PERMISSION]));
    Livewire::withQueryParams(['contract' => $this->a->id]);

    assertHeaderActionRefused(ContractVersionHistory::class, 'publish', ['default_destination' => 'branch']);
    expect(inContract($this->a, fn () => ContractVersion::query()->count()))->toBe(1);
});

describe('delivery addresses', function () {
    it('lists only the chosen contract’s accounts', function () {
        signedIn(staffWith([AccountAddresses::VIEW_PERMISSION]));

        onContractPage(AccountAddresses::class, $this->a)
            ->assertCanSeeTableRecords([$this->accountA])
            ->assertCanNotSeeTableRecords([$this->accountB]);
    });

    it('saves an address from the page, audited', function () {
        signedIn(staffWith([AccountAddresses::VIEW_PERMISSION, Addresses::PERMISSION]));

        onContractPage(AccountAddresses::class, $this->a)
            ->callTableAction('editAddress', $this->accountA, [
                'is_sub_agent' => true, 'address_recipient' => 'Reception', 'address_line_one' => '5 King St',
                'address_suburb' => 'Melbourne', 'address_state' => 'VIC', 'address_postcode' => '3000',
            ])
            ->assertNotified('Address saved');

        $saved = inContract($this->a, fn () => Account::query()->findOrFail($this->accountA->id));
        expect($saved->address_line_one)->toBe('5 King St')->and($saved->is_sub_agent)->toBeTrue();

        $audit = Audit::query()->where('auditable_type', Account::class)->where('auditable_id', $this->accountA->id)->latest('id')->first();
        expect($audit->new_values['address_line_one'])->toBe('5 King St')->and($audit->contract_id)->toBe($this->a->id);
    });

    it('refuses editing without the permission, and another contract’s account by id', function () {
        signedIn(staffWith([AccountAddresses::VIEW_PERMISSION]));
        Livewire::withQueryParams(['contract' => $this->a->id]);
        assertTableActionRefused(AccountAddresses::class, 'editAddress', $this->accountA, ['address_line_one' => 'x']);

        signedIn(staffWith([AccountAddresses::VIEW_PERMISSION, Addresses::PERMISSION]));
        assertTableActionRefused(AccountAddresses::class, 'editAddress', $this->accountB, ['address_line_one' => 'x']);

        expect(inContract($this->b, fn () => Account::query()->findOrFail($this->accountB->id)->address_line_one))->toBeNull();
    });
});

describe('the address rules', function () {
    beforeEach(function () {
        app(ContractContext::class)->set($this->a);
        $this->editor = signedIn(staffWith([Addresses::PERMISSION]));
        $this->address = ['address_recipient' => 'Reception', 'address_line_one' => '5 King St', 'address_suburb' => 'Sydney', 'address_state' => 'NSW', 'address_postcode' => '2000'];
    });

    it('refuses a postcode outside the state, a partial address and bad values, changing nothing', function (array $change) {
        expect(fn () => app(Addresses::class)->save($this->accountA, [...$this->address, ...$change], $this->editor))->toThrow(ValidationException::class)
            ->and(Account::query()->findOrFail($this->accountA->id)->address_line_one)->toBeNull();
    })->with([
        'postcode in another state' => [['address_postcode' => '3000']],
        'no suburb' => [['address_suburb' => '']],
        'unknown state' => [['address_state' => 'XX']],
        'postcode not four digits' => [['address_postcode' => '20000']],
        'phone with letters' => [['address_phone' => 'call me']],
        'instructions too long' => [['address_instructions' => str_repeat('a', 201)]],
    ]);

    it('removes the address when every field is empty', function () {
        app(Addresses::class)->save($this->accountA, $this->address, $this->editor);
        app(Addresses::class)->save($this->accountA, [], $this->editor);

        expect(Account::query()->findOrFail($this->accountA->id)->hasAddress())->toBeFalse();
    });

    it('strips control characters', function () {
        app(Addresses::class)->save($this->accountA, [...$this->address, 'address_instructions' => "Leave at\u{0000} reception"], $this->editor);

        expect(Account::query()->findOrFail($this->accountA->id)->address_instructions)->toBe('Leave at reception');
    });

    it('refuses staff without the permission or MFA, and client people', function () {
        foreach ([staffWith([AccountAddresses::VIEW_PERMISSION]), staffWith([Addresses::PERMISSION], ['app_authentication_secret' => null])] as $staff) {
            signedIn($staff);
            expect(fn () => app(Addresses::class)->save($this->accountA, $this->address, $staff))->toThrow(AuthorizationException::class);
        }

        auth('staff')->logout();
        expect(fn () => app(Addresses::class)->save($this->accountA, $this->address, $this->editor))->toThrow(AuthorizationException::class)
            ->and(Account::query()->findOrFail($this->accountA->id)->address_line_one)->toBeNull();
    });

    it('cannot write another contract’s account', function () {
        app(Addresses::class)->save($this->accountB, $this->address, $this->editor);
    })->throws(ModelNotFoundException::class);
});

it('publishes a contract’s first version from the page with the default windows', function () {
    $new = Contract::factory()->create(['name' => 'Charlie']);
    signedIn(staffWith([ContractVersions::VIEW_PERMISSION, ContractVersions::PUBLISH_PERMISSION]));

    onContractPage(ContractVersionHistory::class, $new)
        ->callAction('publish', ['default_destination' => 'branch'])
        ->assertHasNoActionErrors()
        ->assertNotified('Version published');

    $first = inContract($new, fn () => ContractVersion::query()->sole());
    expect($first->number)->toBe(1)->and($first->snapshot['windows']['approval_expiry_days'])->toBe(14);
});
