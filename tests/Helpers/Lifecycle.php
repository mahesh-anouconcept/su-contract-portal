<?php

use App\Auth\StepUp;
use App\ContractEngine\ContractLifecycle;
use App\Models\Contract;
use App\Restore\RecycleBin;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;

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

/** Publishes a version of the current contract whose Contract dates block holds these dates, as the builder would. */
function lifecycleSetDates(Contract $contract, ?string $ends, ?string $on = null): void
{
    inContract($contract, fn () => publishContractVersion([
        ...orderRuleParts(approvals: ['mode' => 'su']),
        'basic_info' => [['type' => 'client_details', 'data' => ['client_name' => 'Alpha']], ['type' => 'contract_dates', 'data' => ['ends_on' => $ends]]],
    ], on: $on, by: builderStaff(['End:Contract'])));
}

/** Staff with End:Contract confirm a fresh code and end the contract now. Returns the orders cancelled. */
function lifecycleEndNow(Contract $contract): int
{
    $staff = signedIn(staffWith(['End:Contract']));
    expect(app(StepUp::class)->confirm('staff', ContractLifecycle::END_STEP_UP, RecycleBin::target($contract), totp($staff)))->toBeTrue();

    return inContract($contract, fn () => app(ContractLifecycle::class)->endNow($staff));
}
