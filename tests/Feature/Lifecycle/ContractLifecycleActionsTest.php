<?php

use App\Auth\StepUp;
use App\ContractEngine\ContractLifecycle;
use App\ContractEngine\ContractRulesRefused;
use App\Enums\ContractPartName;
use App\Enums\ContractStatus;
use App\Filament\Staff\Pages\ContractHub;
use App\Models\Audit;
use App\Models\Contract;
use App\Models\ContractPart;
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

    it('resumes straight to Ending when the end date is near, and to Ended when it has passed', function () {
        Contract::query()->findOrFail($this->a->id)->forceFill(['status' => ContractStatus::Suspended, 'ends_on' => '2026-12-20'])->save();
        signedIn(staffWith([...LIFECYCLE_VIEW, 'Suspend:Contract']));

        lifecycleHub($this->a)->callAction('resumeContract');
        expect(lifecycleStatus($this->a))->toBe(ContractStatus::Ending);

        Contract::query()->findOrFail($this->a->id)->forceFill(['status' => ContractStatus::Suspended, 'ends_on' => '2026-12-01'])->save();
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

        lifecycleHub($this->a)->assertActionHidden('endContract');
        expect(lifecycleStatus($this->a))->toBe(ContractStatus::Live);
    });

    it('needs a fresh one-time code: none, or a wrong one, ends nothing', function () {
        signedIn(staffWith([...LIFECYCLE_VIEW, 'End:Contract']));

        lifecycleHub($this->a)->callAction('endContract', ['ends_on' => '2026-12-20', 'code' => ''])->assertHasActionErrors(['code' => 'required']);
        lifecycleHub($this->a)->callAction('endContract', ['ends_on' => '2026-12-20', 'code' => '000000'])->assertNotified('Code not accepted');

        expect(Contract::query()->findOrFail($this->a->id)->ends_on)->toBeNull()->and(lifecycleStatus($this->a))->toBe(ContractStatus::Live);
    });

    it('refuses the service without a confirmed code, even for staff who hold the permission', function () {
        $staff = signedIn(staffWith(['End:Contract']));

        inContract($this->a, fn () => expect(fn () => app(ContractLifecycle::class)->end('2026-12-20', $staff))->toThrow(ContractRulesRefused::class, 'fresh code'));

        // A code for another action or another contract is not enough.
        stepUp($staff, 'delete-contract', 0);
        inContract($this->a, fn () => expect(fn () => app(ContractLifecycle::class)->end('2026-12-20', $staff))->toThrow(ContractRulesRefused::class, 'fresh code'));
        expect(Contract::query()->findOrFail($this->a->id)->ends_on)->toBeNull();
    });

    it('sets the end date with a code, moves the status, keeps the Basic info block in step and audits it', function () {
        $staff = signedIn(staffWith([...LIFECYCLE_VIEW, 'End:Contract']));
        inContract($this->a, fn () => saveBuilderPart('basic_info', [['type' => 'client_details', 'data' => ['client_name' => 'Alpha']], ['type' => 'contract_dates', 'data' => ['starts_on' => null, 'ends_on' => null]]], builderStaff()));

        lifecycleHub($this->a)->assertActionVisible('endContract')
            ->callAction('endContract', ['ends_on' => '2026-12-20', 'code' => totp($staff)])->assertNotified('Contract end date set');

        $contract = Contract::query()->findOrFail($this->a->id);
        $dates = collect(inContract($this->a, fn () => ContractPart::query()->where('part', ContractPartName::BasicInfo->value)->firstOrFail()->blocks))->firstWhere('type', 'contract_dates');
        expect($contract->ends_on->toDateString())->toBe('2026-12-20')->and($contract->status)->toBe(ContractStatus::Ending)
            ->and($dates['data']['ends_on'])->toBe('2026-12-20');

        $entry = Audit::query()->where('auditable_type', (new Contract)->getMorphClass())->where('auditable_id', $this->a->id)->latest('id')->firstOrFail();
        expect($entry->new_values)->toMatchArray(['status' => 'ending'])->and($entry->new_values['ends_on'])->toContain('2026-12-20');
        expect(lifecycleStatus($this->b))->toBe(ContractStatus::Live); // the other contract is untouched
    });

    it('refuses a date in the past, a date before the start, and a contract that is not running', function () {
        $staff = signedIn(staffWith(['End:Contract']));
        Contract::query()->findOrFail($this->a->id)->forceFill(['starts_on' => '2027-01-10'])->save();

        inContract($this->a, fn () => expect(fn () => app(ContractLifecycle::class)->end('2026-12-09', $staff))->toThrow(ContractRulesRefused::class, 'today or a later date'));
        inContract($this->a, fn () => expect(fn () => app(ContractLifecycle::class)->end('2027-01-10', $staff))->toThrow(ContractRulesRefused::class, 'after the start date'));

        $draft = Contract::factory()->create(['status' => ContractStatus::Draft]);
        inContract($draft, fn () => expect(fn () => app(ContractLifecycle::class)->end('2026-12-20', $staff))->toThrow(ContractRulesRefused::class, 'live or suspended'));
    });

    it('ends a contract the Sydney day after the last day, and a new end date brings it back', function () {
        $staff = signedIn(staffWith(['End:Contract']));
        expect(app(StepUp::class)->confirm('staff', ContractLifecycle::END_STEP_UP, RecycleBin::target($this->a), totp($staff)))->toBeTrue();
        inContract($this->a, fn () => app(ContractLifecycle::class)->end('2026-12-10', $staff));
        expect(lifecycleStatus($this->a))->toBe(ContractStatus::Ending);

        $this->travelTo(now()->addDay());
        app(ContractLifecycle::class)->run();
        expect(lifecycleStatus($this->a))->toBe(ContractStatus::Ended);

        // Staff extend by changing the date in Basic info: an ended contract accepts that one part, and goes back to Live.
        $by = builderStaff();
        inContract($this->a, function () use ($by) {
            $blocks = builderBlocks(['basic_info' => [
                ['type' => 'client_details', 'data' => ['client_name' => 'Alpha']],
                ['type' => 'contract_dates', 'data' => ['starts_on' => null, 'ends_on' => '2027-06-30']],
            ]])['basic_info'];
            expect(fn () => saveBuilderPart('returns', builderBlocks()['returns'], $by))->toThrow(ContractRulesRefused::class, 'has ended');
            saveBuilderPart('basic_info', $blocks, $by);
        });
        expect(lifecycleStatus($this->a))->toBe(ContractStatus::Live)->and(Contract::query()->findOrFail($this->a->id)->ends_on->toDateString())->toBe('2027-06-30');
    });
});
