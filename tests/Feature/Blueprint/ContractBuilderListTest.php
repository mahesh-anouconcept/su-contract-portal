<?php

use App\Auth\StaffRoles;
use App\Enums\ContractStatus;
use App\Filament\Staff\Pages\ContractBlueprint;
use App\Filament\Staff\Pages\ContractBuilderList;
use App\Models\Contract;
use Filament\Facades\Filament;
use Livewire\Livewire;

beforeEach(function () {
    app(StaffRoles::class)->seedRoles();
    Filament::setCurrentPanel(Filament::getPanel('lunar'));
    $this->a = Contract::factory()->create(['name' => 'Alpha Hotels', 'status' => ContractStatus::Live]);
    $this->b = Contract::factory()->create(['name' => 'Bravo Hospital', 'status' => ContractStatus::Live]);
});

describe('the Contract builder area', function () {
    it('opens for staff who can see contracts, and lists each contract with a Build link', function () {
        signedIn(staffWith(['ViewAny:Contract']));

        $this->get('/admin/contract-builder')->assertOk()->assertSee('Contract builder')->assertSee('Alpha Hotels')->assertSee('+ New contract');
        Livewire::test(ContractBuilderList::class)->assertCanSeeTableRecords([$this->a, $this->b])
            ->assertTableActionHasUrl('build', ContractBlueprint::urlFor($this->a->slug), $this->a);
    });

    it('is refused for staff without "See contracts"', function () {
        signedIn(staffMember());
        $this->get('/admin/contract-builder')->assertForbidden();
    });

    it('keeps client people out and sends guests to sign in', function () {
        $this->get('/admin/contract-builder')->assertRedirect('/admin');

        $world = clientWorld();
        actAs($world['owner']);
        $this->get('/admin/contract-builder')->assertRedirect('/admin');
    });

    it('shows a limited staff member only their contracts, and refuses the others by address', function () {
        $staff = limitedStaff(['ViewAny:Contract'], [$this->a]);
        signedIn($staff);

        Livewire::test(ContractBuilderList::class)->assertCanSeeTableRecords([$this->a])->assertCanNotSeeTableRecords([$this->b]);
        $this->get("/admin/contract-builder/{$this->a->slug}")->assertOk();
        $this->get("/admin/contract-builder/{$this->b->slug}")->assertNotFound();
    });

    it('keeps "+ New contract" as a disabled placeholder until BP2d', function () {
        signedIn(staffWith(['ViewAny:Contract', 'Create:Contract']));

        Livewire::test(ContractBuilderList::class)->assertActionDisabled('newContract');
        expect(Contract::query()->count())->toBe(2);
    });

    it('sends the canvas back arrow to this list, and shows the menu item only to people who can open it', function () {
        signedIn(staffWith(['ViewAny:Contract']));
        $this->get("/admin/contract-builder/{$this->a->slug}")->assertOk()->assertSee('/admin/contract-builder"', false);
        $this->get('/admin/contract-builder')->assertSee('Contract builder');

        $this->flushSession();
        signedIn(staffMember());
        $this->get('/admin')->assertDontSee('/admin/contract-builder"', false);
    });
});
