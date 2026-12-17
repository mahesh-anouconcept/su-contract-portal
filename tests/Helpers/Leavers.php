<?php

use App\Enums\Payer;
use App\Exceptions\Refusal;
use App\Models\Audit;
use App\Models\Membership;
use App\Models\PersonAddress;
use App\Orders\OrderPayments;
use App\People\LeaverOutcome;
use App\People\Leavers;
use App\Support\ContractContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Lunar\Admin\Models\Staff;
use PHPUnit\Framework\ExpectationFailedException;

/*
 * Leavers (Task 11C).
 */

/** An order world where a client admin approves orders (the east admin and the main admin may). */
function leaverWorld(int $allowance = 6): array
{
    return orderWorld(approvals: ['mode' => 'client_admin'], allowance: $allowance, legacy: true);
}

/** Two funded tops and one $11.00 top paid by card, bought and worn by $person; paid when $paid (then it waits for approval). */
function leaverOrder(array $w, Membership $person, bool $paid = true, int $funded = 2): int
{
    $id = submitOrder($person, $person, [
        ...($funded > 0 ? [plannedLine($w['product'], $funded, group: $w['tops']->id)] : []),
        plannedLine($w['product'], 1, Payer::Employee),
    ]);

    if ($paid) {
        app(OrderPayments::class)->received($id);
    }

    return $id;
}

/** A saved address for the person (written straight to the table, as set-up). */
function leaverAddress(Membership $person, string $label = 'Home'): PersonAddress
{
    $address = new PersonAddress;
    $address->forceFill([
        'membership_id' => $person->id, 'label' => $label, 'recipient' => 'Pat Example', 'line_one' => '1 Smith Street',
        'suburb' => 'Parramatta', 'state' => 'NSW', 'postcode' => '2150', 'country' => 'AU', 'is_default' => $label === 'Home',
    ])->save();

    return $address;
}

/** A client person marks another as a leaver, signed in as the actor. */
function markAsClient(Membership $by, Membership $target, ?DateTimeInterface $on = null): LeaverOutcome
{
    actAs($by);

    return app(Leavers::class)->markAsClient($target, $by, $on);
}

function leaverStaff(array $permissions = ['Leave:Membership'], array $attributes = []): Staff
{
    return staffWith($permissions, $attributes);
}

/** Staff mark a person as a leaver (signed in on the staff guard). */
function markAsStaff(Membership $target, Staff $by, ?DateTimeInterface $on = null): LeaverOutcome
{
    signedIn($by);

    return app(Leavers::class)->markAsStaff($target, $by, $on);
}

/** The person's membership row, read straight from the database. */
function leaverRow(Membership $person): object
{
    return DB::table('contract_user')->where('id', $person->id)->first();
}

/** Everything a leaver action may change, plus the audit count, to prove a refused or repeated action changed nothing. */
function leaverData(): string
{
    return json_encode([
        DB::table('contract_user')->orderBy('id')->get(),
        DB::table('users')->orderBy('id')->get(),
        DB::table('person_addresses')->orderBy('id')->get(),
        DB::table('user_invitations')->orderBy('id')->get(),
        DB::table('allowance_adjustment_requests')->orderBy('id')->get(),
        orderData(),
        DB::table('audits')->count(),
    ]);
}

/** The refunds sent so far are done (Stripe confirmed them). */
function settleRefunds(): void
{
    DB::table('refund_requests')->update(['status' => 'done', 'stripe_refund_id' => DB::raw("'re_' || id")]);
}

/** Audit rows of one event, newest last. */
function leaverAudits(string $event): array
{
    return Audit::query()->withoutGlobalScopes()->where('event', $event)->orderBy('id')->get()->all();
}

function leaverContractClear(): void
{
    app(ContractContext::class)->clear();
}

/** The closure is refused: a permission refusal, a plain-language Refusal, or a record that is not found in this contract. */
expect()->extend('toBeRefused', function () {
    try {
        ($this->value)();
    } catch (AuthorizationException|ModelNotFoundException|Refusal $refused) {
        expect($refused)->not->toBeNull();

        return $this;
    }

    throw new ExpectationFailedException('The action was not refused.');
});
