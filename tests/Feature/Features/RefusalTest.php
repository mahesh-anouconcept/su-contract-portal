<?php

use App\Allowances\AllowanceRefused;
use App\Auth\ClientAccessRefused;
use App\Auth\StaffRoleRefused;
use App\ContractEngine\ContractRulesRefused;
use App\Exceptions\ContractMismatch;
use App\Exceptions\Refusal;
use App\Exceptions\StaleRecord;
use App\Filament\Outcome;
use App\Lunar\Cart\CartRefused;
use App\Orders\OrderRefused;
use App\Restore\RestoreRefused;

it('shows the reason of any exception that implements Refusal, and refuses nothing else', function () {
    $refusal = new class('Not today') extends RuntimeException implements Refusal {};

    expect(Outcome::run(fn () => throw $refusal, 'Done'))->toBeFalse()
        ->and(Outcome::run(fn () => null, 'Done'))->toBeTrue()
        ->and(fn () => Outcome::run(fn () => throw new RuntimeException('A real fault'), 'Done'))->toThrow(RuntimeException::class, 'A real fault');
});

arch('the refusal exceptions screens show all implement Refusal')
    ->expect([
        AllowanceRefused::class, ClientAccessRefused::class, StaffRoleRefused::class, ContractRulesRefused::class,
        ContractMismatch::class, StaleRecord::class, CartRefused::class, OrderRefused::class, RestoreRefused::class,
    ])
    ->toImplement(Refusal::class);
