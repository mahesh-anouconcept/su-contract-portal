<?php

use App\Auth\ClientPermissions as P;
use App\Auth\StaffRoles;
use App\ContractEngine\AccountTree;
use App\ContractEngine\Components\RequiredFieldGroups;
use App\Enums\ContractStatus;
use App\Filament\Staff\Pages\ContractBlueprint;
use App\Models\Audit;
use App\Models\Contract;
use App\Models\ContractPart;
use Illuminate\Support\Facades\Notification;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * The Details tab is where values are filled in: every value is an input, the main admin ticks save, an approval mode that is no longer a
 * choice is mapped to a current one on open, and Who can order has no change window.
 */

const LANE_B_PERMISSIONS = ['ViewAny:Contract', 'Update:Contract', 'Create:Contract', 'Publish:Contract', 'Create:Membership', 'ViewAny:Membership', 'ViewAny:Account', 'Create:Account', 'Update:Account', 'ViewAny:ContractCatalogue', 'Update:ContractProduct', 'Update:ContractPrice', 'Create:Product', 'Update:Product', 'ViewAny:Product'];

beforeEach(function () {
    Notification::fake();
    fakeBreachCheck();
    app(StaffRoles::class)->seedRoles();
    usePanel('lunar');
    $this->admin = staffWith(LANE_B_PERMISSIONS);
    $this->a = Contract::factory()->create(['name' => 'Grace Care', 'status' => ContractStatus::Draft]);
    $this->b = Contract::factory()->create(['name' => 'Bravo', 'status' => ContractStatus::Draft]);

    foreach ([$this->a, $this->b] as $contract) {
        app(AccountTree::class)->createHeadOffice($contract);
        inContract($contract, fn () => asStaff($this->admin, fn () => app(RequiredFieldGroups::class)->ensure($this->admin)));
    }
});

function laneStep(Contract $contract, string $step): Testable
{
    return Livewire::withQueryParams(['tab' => 'details', 'step' => $step])->test(ContractBlueprint::class, ['contract' => $contract->slug]);
}

function laneStored(Contract $contract, string $part, string $type): array
{
    return collect(inContract($contract, fn () => ContractPart::query()->where('part', $part)->first()?->blocks ?? []))->firstWhere('type', $type)['data'] ?? [];
}

describe('Main admin', function () {
    it('saves and reloads several ticks, and unticking one saves too', function () {
        signedIn($this->admin);
        $ticks = [P::ORDER_OWN, P::VIEW_ORDERS, P::VIEW_PEOPLE, P::INVITE_PEOPLE];
        $page = laneStep($this->a, 'access_ceiling');
        $page->set('data.access_ceiling.permissions', $ticks)->call('saveDetails', 'access_ceiling')->assertNotified('Main admin saved');

        expect(laneStored($this->a, 'client_access', 'access_ceiling')['permissions'])->toEqualCanonicalizing($ticks);
        laneStep($this->a, 'access_ceiling')->assertSet('data.access_ceiling.permissions', laneStored($this->a, 'client_access', 'access_ceiling')['permissions']);

        $less = [P::ORDER_OWN, P::VIEW_PEOPLE];
        laneStep($this->a, 'access_ceiling')->set('data.access_ceiling.permissions', $less)->call('saveDetails', 'access_ceiling')->assertNotified('Main admin saved');
        expect(laneStored($this->a, 'client_access', 'access_ceiling')['permissions'])->toEqualCanonicalizing($less)
            ->and(laneStored($this->b, 'client_access', 'access_ceiling')['permissions'] ?? [])->toBe([]);
    });

    it('keeps ticks as a list even when the browser sends gaps', function () {
        signedIn($this->admin);
        laneStep($this->a, 'access_ceiling')->set('data.access_ceiling.permissions', [0 => P::ORDER_OWN, 3 => P::VIEW_PEOPLE])->call('saveDetails', 'access_ceiling')->assertNotified('Main admin saved');

        expect(laneStored($this->a, 'client_access', 'access_ceiling')['permissions'])->toBe([P::ORDER_OWN, P::VIEW_PEOPLE]);
    });

    it('shows no dotted box and no extra link buttons', function () {
        signedIn($this->admin);
        expect(file_get_contents(resource_path('views/filament/staff/contract-builder/_details-styles.blade.php')))->not->toContain('dashed')->not->toContain('dotted');
        laneStep($this->a, 'access_ceiling')->assertDontSee('Open People');
    });
});

describe('Approval', function () {
    it('maps a stored mode that is no longer a choice to the current one on open, audited, and never lists it', function () {
        signedIn($this->admin);
        inContract($this->a, fn () => saveBuilderPart('payments', [['type' => 'who_pays', 'data' => ['payer_model' => 'allowance', 'card_extras_allowed' => true]]], $this->admin));
        inContract($this->a, fn () => saveBuilderPart('ordering', [['type' => 'who_can_order', 'data' => ['who_orders' => 'both', 'order_edit_hours' => 24]], ['type' => 'approval', 'data' => ['mode' => 'su', 'expiry_days' => 14]]], $this->admin));

        laneStep($this->a, 'approval')->assertDontSee('not a current choice');

        $stored = laneStored($this->a, 'ordering', 'approval');
        expect($stored['mode'])->toBe('over_allocation_only')->and($stored['over_allocation_approver'])->toBe('su')
            ->and(Audit::query()->where('contract_id', $this->a->id)->where('auditable_type', ContractPart::class)->where('event', 'updated')->count())->toBeGreaterThan(0);
        expect(laneStored($this->b, 'ordering', 'approval')['mode'])->toBe('su');
    });
});

describe('Who can order', function () {
    it('has no change window', function () {
        signedIn($this->admin);
        inContract($this->a, fn () => saveBuilderPart('ordering', [['type' => 'who_can_order', 'data' => ['who_orders' => 'both', 'order_edit_hours' => 12]], ['type' => 'approval', 'data' => ['mode' => 'none', 'expiry_days' => 14]]], $this->admin));
        laneStep($this->a, 'who_can_order')->assertDontSee('can be changed')->assertDontSee('order_edit_hours')->assertDontSee('hours')->call('saveStep');

        expect(laneStored($this->a, 'ordering', 'who_can_order')['order_edit_hours'])->toBe(12);
    });
});
