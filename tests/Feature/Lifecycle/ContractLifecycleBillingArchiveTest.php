<?php

use App\Auth\StepUp;
use App\Enums\ContractStatus;
use App\Jobs\BillContract;
use App\Models\Contract;
use App\Models\Invoice;
use App\Restore\RecycleBin;
use App\Restore\RestoreRefused;
use App\Support\ContractContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeSessions;

/*
 * Task G2: delivered orders of an Ending, Ended or Suspended contract are still billed, and a contract
 * cannot be archived while orders are open or delivered orders are not invoiced.
 */

function lifecycleSetStatus(Contract $contract, ContractStatus $status): void
{
    Contract::query()->findOrFail($contract->id)->forceFill(['status' => $status])->save();
}

/** A fresh delete-contract code for this contract, for the signed-in super admin. */
function lifecycleArchiveCode(Contract $contract, int $steps): void
{
    test()->travel($steps * 30)->seconds();
    expect(app(StepUp::class)->confirm('staff', RecycleBin::DELETE_CONTRACT, RecycleBin::target($contract), totp(test()->admin)))->toBeTrue();
}

describe('billing', function () {
    it('queues the invoice run for Live, Ending, Suspended and Ended contracts, and not for Draft or Archived ones', function () {
        $contracts = collect(ContractStatus::cases())->mapWithKeys(fn (ContractStatus $status) => [$status->value => Contract::factory()->create(['status' => $status])]);
        Queue::fake();

        Artisan::call('invoices:bill');

        $queued = $contracts->filter(fn (Contract $contract) => Queue::pushed(BillContract::class, fn (BillContract $job) => $job->contractId() === $contract->id)->isNotEmpty())->keys()->sort()->values()->all();
        expect($queued)->toBe(['ended', 'ending', 'live', 'suspended']);
    });

    it('bills a delivered order of an Ended contract through the real queued job', function () {
        $w = invoiceWorld();
        inContract($w['contract'], fn () => setLine(lineIdOf($w['orderId']), ['shipped' => 1]));
        lifecycleSetStatus($w['contract'], ContractStatus::Ended);
        app(ContractContext::class)->clear();
        $this->travelTo(CarbonImmutable::parse('2027-03-15 04:00', 'Australia/Sydney'));

        BillContract::dispatchSync($w['contract']->id);

        expect(inContract($w['contract'], fn () => invoicesNow()->count()))->toBe(1);
    });
});

describe('archive', function () {
    beforeEach(function () {
        useStubOrders();
        FakeSessions::use();
        $this->admin = superAdmin();
        $this->actingAs($this->admin, 'staff');
    });

    it('is refused while a delivered order is not invoiced yet, then allowed after the invoice run', function () {
        $w = invoiceWorld();
        $contract = $w['contract'];
        inContract($contract, fn () => setLine(lineIdOf($w['orderId']), ['shipped' => 1]));
        app(ContractContext::class)->clear();

        lifecycleArchiveCode($contract, 1);
        expect(fn () => app(RecycleBin::class)->archiveContract($contract, $this->admin))->toThrow(RestoreRefused::class, 'not invoiced');
        expect(Contract::query()->findOrFail($contract->id)->status)->toBe(ContractStatus::Live);

        lifecycleBillAndClear($contract);

        lifecycleArchiveCode($contract, 2);
        app(RecycleBin::class)->archiveContract($contract, $this->admin);
        expect(Contract::query()->findOrFail($contract->id)->status)->toBe(ContractStatus::Archived);
    });

    it('is refused while an order is on its way, and allowed when every order has finished', function () {
        $w = invoiceWorld();
        $contract = $w['contract'];
        $inFlight = inContract($contract, fn () => submitOrder($w['world']['eastUser'], $w['world']['eastUser'], [plannedLine($w['world']['product'], 1, group: $w['world']['tops']->id)]));
        inContract($contract, fn () => runBilling());
        app(ContractContext::class)->clear();

        lifecycleArchiveCode($contract, 1);
        expect(fn () => app(RecycleBin::class)->archiveContract($contract, $this->admin))->toThrow(RestoreRefused::class, 'open orders');

        forceState($inFlight, 'cancelled');
        lifecycleArchiveCode($contract, 2);
        app(RecycleBin::class)->archiveContract($contract, $this->admin);

        expect(Contract::query()->findOrFail($contract->id)->status)->toBe(ContractStatus::Archived);
    });

    it('is refused while a draft invoice is unsent, then allowed once it is sent', function () {
        $w = invoiceWorld();
        $contract = $w['contract'];
        $draft = draftFor($w);
        app(ContractContext::class)->clear();

        lifecycleArchiveCode($contract, 1);
        expect(fn () => app(RecycleBin::class)->archiveContract($contract, $this->admin))->toThrow(RestoreRefused::class, 'Send or discard its draft invoices first.');
        expect(Contract::query()->findOrFail($contract->id)->status)->toBe(ContractStatus::Live);

        inContract($contract, fn () => asStaffSend($draft));
        $this->actingAs($this->admin, 'staff');
        app(ContractContext::class)->clear();

        lifecycleArchiveCode($contract, 2);
        app(RecycleBin::class)->archiveContract($contract, $this->admin);
        expect(Contract::query()->findOrFail($contract->id)->status)->toBe(ContractStatus::Archived);
    });

    it('looks only at its own contract: another contract’s open order does not block', function () {
        $w = invoiceWorld();
        inContract($w['contract'], fn () => setLine(lineIdOf($w['orderId']), ['shipped' => 1]));
        inContract($w['contract'], fn () => setLine(lineIdOf($w['orderId']), ['shipped' => 1]));
        lifecycleBillAndClear($w['contract']);
        $other = orderWorld(legacy: true);
        inContract($other['contract'], fn () => submitOrder($other['eastUser'], $other['eastUser'], [plannedLine($other['product'], 1, group: $other['tops']->id)]));
        app(ContractContext::class)->clear();

        lifecycleArchiveCode($w['contract'], 1);
        app(RecycleBin::class)->archiveContract($w['contract'], $this->admin);

        expect(Contract::query()->findOrFail($w['contract']->id)->status)->toBe(ContractStatus::Archived)
            ->and(Contract::query()->findOrFail($other['contract']->id)->status)->toBe(ContractStatus::Live);
    });
});

/** Bills the contract and sends every draft invoice, since an unsent draft blocks the archive. */
function lifecycleBillAndClear(Contract $contract): void
{
    inContract($contract, function () {
        runBilling();
        invoicesNow()->each(fn (Invoice $invoice) => $invoice->isDraft() && asStaffSend($invoice));
    });
    app(ContractContext::class)->clear();
}
