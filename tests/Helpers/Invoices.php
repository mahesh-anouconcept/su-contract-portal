<?php

use App\Invoicing\InvoiceGenerator;
use App\Invoicing\InvoiceSender;
use App\Models\BusinessDetails;
use App\Models\Contract;
use App\Models\Invoice;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Lunar\Admin\Models\Staff;

/**
 * One contract (a 14 or 30 day cycle, or none) with one delivered order: an employer line of 1
 * unit at $11.00 ($1.00 GST) and, by default, a card line of 1 unit. Nothing has shipped yet. The
 * order was delivered at 2027-03-01 02:00 UTC, which is 1 March, 1pm in Sydney. The contract is
 * left as the current contract.
 *
 * @return array{world: array<string, mixed>, contract: Contract, orderId: int}
 */
function invoiceWorld(?int $cycle = 14, bool $paidByCard = true, string $deliveredAt = '2027-03-01 02:00:00'): array
{
    $world = orderWorld(legacy: true);
    $orderId = orderUnderCycle($world, $cycle, $paidByCard);
    deliverOrder($orderId, $world['contract'], $deliveredAt);

    return ['world' => $world, 'contract' => $world['contract'], 'orderId' => $orderId];
}

/** The id of the order's line for this payer. */
function lineIdOf(int $orderId, string $payer = 'employer'): int
{
    return (int) DB::table('lunar_order_lines')->where('order_id', $orderId)->where('payer', $payer)->orderBy('id')->value('id');
}

/**
 * Changes an order line's figures for test set-up, keeping its totals consistent. Money is in cents,
 * GST included in the unit price.
 *
 * @param  array<string, int>  $set  quantity, unit_price, tax_total, shipped, returned, employer_units
 */
function setLine(int $lineId, array $set): void
{
    $row = DB::table('lunar_order_lines')->where('id', $lineId)->first();
    $quantity = $set['quantity'] ?? $row->quantity;
    $unit = $set['unit_price'] ?? $row->unit_price;
    $tax = $set['tax_total'] ?? $row->tax_total;

    DB::table('lunar_order_lines')->where('id', $lineId)->update([
        'quantity' => $quantity, 'unit_price' => $unit, 'total' => $quantity * $unit, 'sub_total' => $quantity * $unit - $tax, 'tax_total' => $tax,
        'shipped' => $set['shipped'] ?? $row->shipped, 'returned' => $set['returned'] ?? $row->returned, 'employer_units' => $set['employer_units'] ?? $row->employer_units,
    ]);
}

/** Adds an employer line of another type (freight, decoration or adjustment) to an order, copied from its employer line. */
function addChargeLine(int $orderId, string $type, int $quantity, int $unit, int $tax): int
{
    $row = (array) DB::table('lunar_order_lines')->where('id', lineIdOf($orderId))->first();
    unset($row['id']);

    return (int) DB::table('lunar_order_lines')->insertGetId([
        ...$row, 'line_type' => $type, 'product_id' => null, 'description' => ucfirst($type), 'identifier' => 'SKU-'.strtoupper($type), 'allowance_group_id' => null,
        'quantity' => $quantity, 'unit_price' => $unit, 'total' => $quantity * $unit, 'sub_total' => $quantity * $unit - $tax, 'tax_total' => $tax,
        'shipped' => 0, 'returned' => 0, 'employer_units' => 0,
    ]);
}

/** Our business details, valid and complete, so invoices can be sent. */
function businessDetails(array $overrides = []): BusinessDetails
{
    $details = new BusinessDetails;
    $details->forceFill([
        'legal_name' => 'Southern Uniforms Pty Ltd', 'abn' => '51824753556', 'address' => '1 Example Street, Sydney NSW 2000',
        'email' => 'accounts@example.com', 'phone' => '02 9000 0000', 'payment_details' => 'BSB 000-000, account 12345678', ...$overrides,
    ])->save();

    return $details;
}

/** Runs the billing for the current contract as of this Sydney date and time. */
function runBilling(string $sydney = '2027-03-15 04:00:00'): array
{
    return app(InvoiceGenerator::class)->run(CarbonImmutable::parse($sydney, 'Australia/Sydney'));
}

/** The invoices (and credit notes) of the current contract, oldest first. */
function invoicesNow(): Collection
{
    return Invoice::query()->orderBy('id')->get();
}

/** A raw invoice row in a contract, for tests that need one in another contract (it skips the contract scope). */
function invoiceRowIn(Contract $contract): Invoice
{
    return inContract($contract, fn (): Invoice => invoicesNow()->firstOrFail());
}

/** Sends a draft as a staff member who may, with our business details in place. Returns the sent invoice. */
function asStaffSend(Invoice $draft): Invoice
{
    Notification::fake();
    BusinessDetails::query()->exists() || businessDetails();
    $staff = staffWith([InvoiceSender::PERMISSION]);

    return asStaff($staff, fn (): Invoice => app(InvoiceSender::class)->send($draft->id, $staff));
}

/** Ships the employer line of a world's order, bills it in that contract, and returns the draft. */
function draftFor(array $w): Invoice
{
    return inContract($w['contract'], function () use ($w): Invoice {
        setLine(lineIdOf($w['orderId']), ['shipped' => 1]);
        runBilling();

        return Invoice::query()->where('status', 'draft')->orderByDesc('id')->firstOrFail();
    });
}

/** Staff holding exactly these invoice permissions. */
function invoiceStaff(array $permissions): Staff
{
    return staffWith($permissions);
}

/** Runs $callback as staff in the contract, signed in on the staff guard. */
function asStaffIn(Contract $contract, Staff $staff, Closure $callback): mixed
{
    return inContract($contract, fn () => asStaff($staff, $callback));
}
