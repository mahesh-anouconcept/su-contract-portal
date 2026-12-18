<?php

use App\Auth\StepUp;
use App\ContractEngine\ContractLifecycle;
use App\Models\Contract;
use App\Restore\RecycleBin;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Lunar\Admin\Models\Staff;

/*
 * Task G2 test helpers: the Sydney clock, the daily command, a contract's status and the live version's end date.
 */

function lifecycleClock(string $dateTime): void
{
    test()->travelTo(CarbonImmutable::parse($dateTime, 'Australia/Sydney'));
}

function lifecycleAdvance(): string
{
    Artisan::call('contracts:advance');

    return Artisan::output();
}

function lifecycleStatusOf(Contract $contract): string
{
    return Contract::query()->findOrFail($contract->id)->status->value;
}

/**
 * A fresh one-time code to move the end date earlier (or set one), confirmed for this contract as the staff member who will publish.
 * Harmless when the publish does not need it: an unused grant just expires.
 */
function lifecycleConfirmEndCode(Staff $by, Contract $contract): void
{
    asStaff($by, fn () => expect(app(StepUp::class)->confirm('staff', ContractLifecycle::END_STEP_UP, RecycleBin::target($contract), totp($by)))->toBeTrue());
}

/** Publishes a version of the current contract whose Contract dates block holds this end date, as the builder would. */
function lifecycleSetDates(Contract $contract, ?string $ends, ?string $on = null): void
{
    $by = builderStaff(['End:Contract']);
    lifecycleConfirmEndCode($by, $contract);

    inContract($contract, fn () => publishContractVersion([
        ...orderRuleParts(approvals: ['mode' => 'su']),
        'basic_info' => [['type' => 'client_details', 'data' => ['client_name' => 'Alpha']], ['type' => 'contract_dates', 'data' => ['ends_on' => $ends]]],
    ], on: $on, by: $by, legacy: true)); // an older stored version: the company pays up to a limit, and every order needs approval
}

/** Staff with End:Contract confirm a fresh code and end the contract now. Returns the orders cancelled. */
function lifecycleEndNow(Contract $contract): int
{
    $staff = signedIn(staffWith(['End:Contract']));
    expect(app(StepUp::class)->confirm('staff', ContractLifecycle::END_STEP_UP, RecycleBin::target($contract), totp($staff)))->toBeTrue();

    return inContract($contract, fn () => app(ContractLifecycle::class)->endNow($staff));
}
