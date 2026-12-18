<?php

use App\ContractEngine\ContractLifecycle;
use App\Enums\ContractStatus;
use App\Filament\Staff\Pages\ContractList;
use App\Models\Audit;
use App\Models\Contract;
use App\Restore\RecycleBin;
use App\Restore\RestoreRefused;
use App\Support\ContractContext;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * CON-08: the icon actions on each row of All contracts. Edit renames, Deactivate pauses ordering (the engine's Suspended status; the
 * refusal of a new order is tested in ContractLifecycleTest), Delete archives with a fresh code. Each is audited and shown only with its permission.
 */

function listPage(): Testable
{
    return Livewire::test(ContractList::class);
}

function auditOf(Contract $contract): Audit
{
    return Audit::query()->withoutGlobalScopes()->where('auditable_type', (new Contract)->getMorphClass())->where('auditable_id', $contract->id)->latest('id')->firstOrFail();
}

beforeEach(function () {
    Filament::setCurrentPanel(Filament::getPanel('lunar'));
    $this->a = Contract::factory()->create(['name' => 'Alpha', 'status' => ContractStatus::Live]);
    $this->b = Contract::factory()->create(['name' => 'Bravo', 'status' => ContractStatus::Live]);
});

it('renames a contract from the row, audited, and refuses a name already used', function () {
    signedIn(staffWith(['ViewAny:Contract', 'Update:Contract']));

    listPage()->callTableAction('edit', $this->a, ['name' => 'Alpha Group'])->assertNotified('Contract renamed');
    expect($this->a->fresh()->name)->toBe('Alpha Group')->and(auditOf($this->a)->new_values['name'])->toBe('Alpha Group');

    listPage()->callTableAction('edit', $this->a, ['name' => 'Bravo']);
    expect($this->a->fresh()->name)->toBe('Alpha Group');
});

it('deactivates and activates a contract, audited', function () {
    signedIn(staffWith(['ViewAny:Contract', 'Suspend:Contract']));

    listPage()->assertTableActionVisible('deactivate', $this->a)->assertTableActionHidden('activate', $this->a)
        ->callTableAction('deactivate', $this->a)->assertNotified('Contract deactivated');
    expect($this->a->fresh()->status)->toBe(ContractStatus::Suspended)->and(auditOf($this->a)->new_values['status'])->toBe('suspended');

    listPage()->assertTableActionVisible('activate', $this->a)->assertTableActionHidden('deactivate', $this->a)
        ->callTableAction('activate', $this->a)->assertNotified('Contract activated');
    expect($this->a->fresh()->status)->toBe(ContractStatus::Live);
});

it('deletes by archiving, only with a fresh code, audited, and never removes the row from the database', function () {
    $boss = signedIn(superAdmin());

    listPage()->callTableAction('delete', $this->a, ['code' => '000000']);
    expect($this->a->fresh()->status)->toBe(ContractStatus::Live);

    listPage()->callTableAction('delete', $this->a, ['code' => totp($boss)])->assertNotified('Contract archived');
    expect(Contract::query()->findOrFail($this->a->id)->status)->toBe(ContractStatus::Archived)->and(auditOf($this->a)->new_values['status'])->toBe('archived');

    // The same code does not work a second time, on another contract.
    listPage()->callTableAction('delete', $this->b, ['code' => totp($boss)]);
    expect($this->b->fresh()->status)->toBe(ContractStatus::Live);
});

it('hides each action silently from staff without its permission, and refuses a forced call', function () {
    signedIn(staffWith(['ViewAny:Contract']));
    $page = listPage();

    foreach (['edit', 'deactivate', 'delete'] as $action) {
        $page->assertTableActionHidden($action, $this->a);
    }

    $page->assertDontSee('Deactivate')->assertDontSee('Delete');
    // A forced call is refused by the engine as well, not only hidden by the screen.
    $staff = auth('staff')->user();
    expect(fn () => app(ContractContext::class)->run($this->a, fn () => app(ContractLifecycle::class)->suspend($staff)))->toThrow(AuthorizationException::class)
        ->and(fn () => app(RecycleBin::class)->archiveContract($this->a, $staff))->toThrow(RestoreRefused::class);
    expect($this->a->fresh()->status)->toBe(ContractStatus::Live);
});

it('shows the actions as icons with tooltips in the row', function () {
    signedIn(superAdmin());
    $html = listPage()->html();

    expect($html)->toContain('Edit')->toContain('Deactivate')->toContain('Delete')->toContain('fi-icon-btn');
});
