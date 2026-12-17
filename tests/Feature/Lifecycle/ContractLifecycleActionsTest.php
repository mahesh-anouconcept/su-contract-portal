<?php

use App\Auth\StepUp;
use App\ContractEngine\ContractLifecycle;
use App\ContractEngine\ContractRulesRefused;
use App\Enums\ContractStatus;
use App\Filament\Staff\Pages\ContractHub;
use App\Models\Audit;
use App\Models\Contract;
use App\Restore\RecycleBin;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Livewire\Livewire;

/*
 * Task G2: the staff actions on the contract hub. Suspend and Resume need Suspend:Contract, End needs
 * End:Contract and a fresh one-time code. Each is audited, and a person who may not see the contract finds nothing.
 */

const LIFECYCLE_VIEW = ['ViewAny:Contract'];

function lifecycleHub(Contract $contract)
{
    return Livewire::test(ContractHub::class, ['contract' => $contract->slug]);
}

function lifecycleStatus(Contract $contract): ContractStatus
{
    return Contract::query()->findOrFail($contract->id)->status;
}

beforeEach(function () {
    Filament::setCurrentPanel(Filament::getPanel('lunar'));
    $this->travelTo(now('Australia/Sydney')->setDate(2026, 12, 10)->setTime(10, 0));
    $this->a = Contract::factory()->create(['name' => 'Alpha']);
    $this->b = Contract::factory()->create(['name' => 'Bravo']);
});

describe('suspend and resume', function () {
    it('suspends a live contract for staff with the permission, audits it, and resumes it', function () {
        signedIn(staffWith([...LIFECYCLE_VIEW, 'Suspend:Contract']));

        lifecycleHub($this->a)->assertActionVisible('suspendContract')->assertActionHidden('resumeContract')
            ->callAction('suspendContract')->assertNotified('Ordering suspended');

        expect(lifecycleStatus($this->a))->toBe(ContractStatus::Suspended);
        $entry = Audit::query()->where('auditable_type', (new Contract)->getMorphClass())->where('auditable_id', $this->a->id)->latest('id')->firstOrFail();
        expect($entry->old_values['status'])->toBe('live')->and($entry->new_values['status'])->toBe('suspended')->and($entry->user_id)->not->toBeNull();

        lifecycleHub($this->a)->assertActionVisible('resumeContract')->assertActionHidden('suspendContract')
            ->callAction('resumeContract')->assertNotified('Ordering resumed');
        expect(lifecycleStatus($this->a))->toBe(ContractStatus::Live);
    });

    it('tells staff in the dialog that approvals are paused and may expire', function () {
        signedIn(staffWith([...LIFECYCLE_VIEW, 'Suspend:Contract']));

        lifecycleHub($this->a)->mountAction('suspendContract')
            ->assertMountedActionModalSee('Orders waiting for approval can’t be approved while paused and may expire.')
            ->assertMountedActionModalSee('Delivery, invoicing and returns of approved orders carry on.');
    });

    it('resumes straight to Ending when the end date is near, and to Ended when it has passed', function () {
        lifecycleSetDates($this->a, '2026-12-20');
        Contract::query()->findOrFail($this->a->id)->forceFill(['status' => ContractStatus::Suspended])->save();
        signedIn(staffWith([...LIFECYCLE_VIEW, 'Suspend:Contract']));

        lifecycleHub($this->a)->callAction('resumeContract');
        expect(lifecycleStatus($this->a))->toBe(ContractStatus::Ending);

        lifecycleClock('2026-12-21 08:00'); // the end date has now passed
        Contract::query()->findOrFail($this->a->id)->forceFill(['status' => ContractStatus::Suspended])->save();
        lifecycleHub($this->a)->callAction('resumeContract');
        expect(lifecycleStatus($this->a))->toBe(ContractStatus::Ended);
    });

    it('is hidden and refused without the permission, in both directions', function () {
        signedIn(staffWith(LIFECYCLE_VIEW));

        lifecycleHub($this->a)->assertActionHidden('suspendContract')->assertActionHidden('resumeContract');

        $staff = signedIn(staffWith(LIFECYCLE_VIEW));
        inContract($this->a, function () use ($staff) {
            expect(fn () => app(ContractLifecycle::class)->suspend($staff))->toThrow(AuthorizationException::class);
        });
        expect(lifecycleStatus($this->a))->toBe(ContractStatus::Live);

        $holder = signedIn(staffWith(['Suspend:Contract']));
        inContract($this->a, fn () => app(ContractLifecycle::class)->suspend($holder));
        expect(lifecycleStatus($this->a))->toBe(ContractStatus::Suspended);
    });

    it('refuses to suspend a draft, resume a live contract, or suspend twice', function () {
        $staff = signedIn(staffWith(['Suspend:Contract']));
        $draft = Contract::factory()->create(['status' => ContractStatus::Draft]);

        inContract($draft, fn () => expect(fn () => app(ContractLifecycle::class)->suspend($staff))->toThrow(ContractRulesRefused::class, 'live contract'));
        inContract($this->a, fn () => expect(fn () => app(ContractLifecycle::class)->resume($staff))->toThrow(ContractRulesRefused::class, 'suspended contract'));
        inContract($this->a, fn () => app(ContractLifecycle::class)->suspend($staff));
        inContract($this->a, fn () => expect(fn () => app(ContractLifecycle::class)->suspend($staff))->toThrow(ContractRulesRefused::class));
    });

    it('finds nothing for a contract outside the person’s access scope', function () {
        $staff = limitedStaff([...LIFECYCLE_VIEW, 'Suspend:Contract'], [$this->a]);
        signedIn($staff);

        Livewire::test(ContractHub::class, ['contract' => $this->b->slug])->assertNotFound();
        inContract($this->b, fn () => expect(fn () => app(ContractLifecycle::class)->suspend($staff))->toThrow(AuthorizationException::class));
        expect(lifecycleStatus($this->b))->toBe(ContractStatus::Live);

        lifecycleHub($this->a)->callAction('suspendContract');
        expect(lifecycleStatus($this->a))->toBe(ContractStatus::Suspended)->and(lifecycleStatus($this->b))->toBe(ContractStatus::Live);
    });
});

describe('end contract', function () {
    it('needs the permission', function () {
        signedIn(staffWith([...LIFECYCLE_VIEW, 'Suspend:Contract']));

        lifecycleHub($this->a)->assertActionHidden('endContract')->assertActionHidden('endContractLater');
        expect(lifecycleStatus($this->a))->toBe(ContractStatus::Live);
    });

    it('asks in a centred danger dialog like the other confirmations, with a code field and clear labels', function () {
        signedIn(staffWith([...LIFECYCLE_VIEW, 'End:Contract']));

        $dialog = lifecycleHub($this->a)->mountAction('endContract')
            ->assertMountedActionModalSee('End this contract now?')->assertMountedActionModalSee('Cancel')->assertMountedActionModalSee('End contract');
        $action = $dialog->instance()->getMountedAction();

        expect($action->isConfirmationRequired())->toBeTrue()
            ->and($action->getModalIcon())->toBe('heroicon-o-exclamation-triangle')
            ->and($action->getModalIconColor())->toBe('danger')
            ->and($action->getModalSubmitActionLabel())->toBe('End contract');
        $dialog->assertSchemaComponentExists('code', 'mountedActionSchema0');
    });

    it('needs a fresh one-time code: none, or a wrong one, ends nothing', function () {
        signedIn(staffWith([...LIFECYCLE_VIEW, 'End:Contract']));

        lifecycleHub($this->a)->callAction('endContract', ['code' => ''])->assertHasActionErrors(['code' => 'required']);
        lifecycleHub($this->a)->callAction('endContract', ['code' => '000000'])->assertNotified('Code not accepted');

        expect(lifecycleStatus($this->a))->toBe(ContractStatus::Live);
    });

    it('refuses the service without a confirmed code, even for staff who hold the permission', function () {
        $staff = signedIn(staffWith(['End:Contract']));

        inContract($this->a, fn () => expect(fn () => app(ContractLifecycle::class)->endNow($staff))->toThrow(ContractRulesRefused::class, 'fresh code'));

        // A code for another action is not enough.
        stepUp($staff, 'delete-contract', 0);
        inContract($this->a, fn () => expect(fn () => app(ContractLifecycle::class)->endNow($staff))->toThrow(ContractRulesRefused::class, 'fresh code'));
        expect(lifecycleStatus($this->a))->toBe(ContractStatus::Live);
    });

    it('ends the contract at once with a code, audits it, cancels open orders and leaves the other contract alone', function () {
        $staff = signedIn(staffWith([...LIFECYCLE_VIEW, 'End:Contract']));

        lifecycleHub($this->a)->assertActionVisible('endContract')->callAction('endContract', ['code' => totp($staff)])->assertNotified('Contract ended');

        expect(lifecycleStatus($this->a))->toBe(ContractStatus::Ended)->and(lifecycleStatus($this->b))->toBe(ContractStatus::Live);
        $entry = Audit::query()->where('auditable_type', (new Contract)->getMorphClass())->where('auditable_id', $this->a->id)->latest('id')->firstOrFail();
        expect($entry->old_values['status'])->toBe('live')->and($entry->new_values['status'])->toBe('ended')->and($entry->user_id)->not->toBeNull();
    });

    it('cancels the orders waiting for approval when it ends the contract, and keeps the approved ones', function () {
        $w = orderWorld(approvals: ['mode' => 'su'], legacy: true);
        $waiting = submitOrder($w['eastUser'], $w['eastUser'], [plannedLine($w['product'], 1, group: $w['tops']->id)]);
        $approved = submitOrder($w['eastUser'], $w['eastUser'], [plannedLine($w['product'], 1, group: $w['tops']->id)]);
        forceState($approved, 'approved');
        $staff = signedIn(staffWith(['End:Contract']));
        expect(app(StepUp::class)->confirm('staff', ContractLifecycle::END_STEP_UP, RecycleBin::target($w['contract']), totp($staff)))->toBeTrue();

        $cancelled = inContract($w['contract'], fn () => app(ContractLifecycle::class)->endNow($staff));

        expect($cancelled)->toBe(1)->and(stateOf($waiting))->toBe('cancelled')->and(stateOf($approved))->toBe('approved')->and(figures($w['eastUser'], $w['tops']))->toBe([1, 1, 0]);
    });

    it('refuses the service for in-scope staff with a confirmed code but without End:Contract', function () {
        $staff = signedIn(staffWith(['Suspend:Contract', 'ViewAny:Contract']));
        expect(app(StepUp::class)->confirm('staff', ContractLifecycle::END_STEP_UP, RecycleBin::target($this->a), totp($staff)))->toBeTrue();

        inContract($this->a, fn () => expect(fn () => app(ContractLifecycle::class)->endNow($staff))->toThrow(AuthorizationException::class));

        expect(lifecycleStatus($this->a))->toBe(ContractStatus::Live);
    });

    it('refuses refused staff at the resume service too, without touching the contract', function () {
        Contract::query()->findOrFail($this->a->id)->forceFill(['status' => ContractStatus::Suspended])->save();
        $staff = signedIn(staffWith(['End:Contract', 'ViewAny:Contract']));

        inContract($this->a, fn () => expect(fn () => app(ContractLifecycle::class)->resume($staff))->toThrow(AuthorizationException::class));

        expect(lifecycleStatus($this->a))->toBe(ContractStatus::Suspended);
    });

    it('refuses a contract that is not running', function () {
        $staff = signedIn(staffWith(['End:Contract']));
        $draft = Contract::factory()->create(['status' => ContractStatus::Draft]);
        expect(app(StepUp::class)->confirm('staff', ContractLifecycle::END_STEP_UP, RecycleBin::target($draft), totp($staff)))->toBeTrue();

        inContract($draft, fn () => expect(fn () => app(ContractLifecycle::class)->endNow($staff))->toThrow(ContractRulesRefused::class, 'live or suspended'));
    });

    it('offers "End on a later date", which saves the end date to the draft rules and does not end the contract', function () {
        $staff = signedIn(staffWith([...LIFECYCLE_VIEW, 'End:Contract', 'Update:Contract']));
        inContract($this->a, fn () => completeContract($staff));

        inContract($this->a, fn () => lifecycleHub($this->a)->assertActionVisible('endContractLater')->callAction('endContractLater', ['ends_on' => '2027-06-30'])->assertNotified('End date saved. It takes effect when you publish.'));
        expect(lifecycleStatus($this->a))->toBe(ContractStatus::Live);
    });

    it('finds nothing for a contract outside the person’s access scope', function () {
        $staff = limitedStaff([...LIFECYCLE_VIEW, 'End:Contract'], [$this->a]);
        signedIn($staff);

        Livewire::test(ContractHub::class, ['contract' => $this->b->slug])->assertNotFound();
        inContract($this->b, fn () => expect(fn () => app(ContractLifecycle::class)->endNow($staff))->toThrow(AuthorizationException::class));
        expect(lifecycleStatus($this->b))->toBe(ContractStatus::Live);
    });
});
