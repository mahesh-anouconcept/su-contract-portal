<?php

use App\Enums\RefundStatus;
use App\Filament\Staff\Pages\OrderDeskRecord;
use App\Filament\Staff\Pages\OrdersDesk;
use App\Models\RefundRequest;
use App\Orders\OrderRefused;
use App\Orders\StaffRefunds;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
 * Task 11A: staff refunds. They move money, so every refusal is tested: the permission, the person's
 * contracts, the reason, the cap (the shipped value of the item), a repeat, and the audit row.
 */

beforeEach(function () {
    $this->w = deskWorlds();
    $this->a = $this->w['a']['contract'];
    $this->b = $this->w['b']['contract'];
    $this->order = $this->w['orderA'];
    $this->line = shipCardLine($this->order, 2); // $33.00 paid, $22.00 of it shipped
    $this->staff = signedIn(limitedStaff(['Refund:Order'], [$this->a]));
    $this->refunds = app(StaffRefunds::class);
});

function refundRows(int $orderId): array
{
    return DB::table('refund_requests')->where('order_id', $orderId)->orderBy('id')->pluck('amount_cents', 'cause')->all();
}

function refundAudits(): int
{
    return DB::table('audits')->where('event', 'staff_refund')->count();
}

describe('a refund', function () {
    it('is requested for a shipped card-paid item, keyed to a server token, and audited with the reason', function () {
        $token = StaffRefunds::newToken();
        $refund = $this->refunds->refund($this->order, $this->line, 1500, 'Faulty zip', $token, $this->staff);

        expect($refund->amount_cents)->toBe(1500)->and($refund->status)->toBe(RefundStatus::Pending)
            ->and(refundRows($this->order))->toBe(["staff:{$token}:{$this->line}" => 1500]);

        $audit = DB::table('audits')->where('event', 'staff_refund')->first();
        $new = json_decode($audit->new_values, true);
        expect($audit->user_id)->toBe($this->staff->id)->and($audit->contract_id)->toBe($this->a->id)
            ->and($new)->toBe(['staff_id' => $this->staff->id, 'order_id' => $this->order, 'order_line_id' => $this->line, 'amount_cents' => 1500, 'reason' => 'Faulty zip']);
    });

    it('needs a reason of 3 to 500 characters', function (string $reason) {
        expect(fn () => $this->refunds->refund($this->order, $this->line, 500, $reason, StaffRefunds::newToken(), $this->staff))->toThrow(OrderRefused::class)
            ->and(refundRows($this->order))->toBe([])->and(refundAudits())->toBe(0);
    })->with(['empty' => [''], 'blank' => ['   '], 'short' => ['ab'], 'long' => [str_repeat('x', 501)]]);

    it('is capped at the shipped value of the item, and the cap counts earlier staff refunds', function () {
        $this->refunds->refund($this->order, $this->line, 1500, 'First', StaffRefunds::newToken(), $this->staff);

        expect(fn () => $this->refunds->refund($this->order, $this->line, 800, 'Too much', StaffRefunds::newToken(), $this->staff))->toThrow(OrderRefused::class, '$7.00')
            ->and(fn () => $this->refunds->refund($this->order, $this->line, 2201, 'Way too much', StaffRefunds::newToken(), $this->staff))->toThrow(OrderRefused::class)
            ->and(array_sum(refundRows($this->order)))->toBe(1500)->and(refundAudits())->toBe(1);

        $this->refunds->refund($this->order, $this->line, 700, 'The rest', StaffRefunds::newToken(), $this->staff);
        expect(array_sum(refundRows($this->order)))->toBe(2200)
            ->and(fn () => $this->refunds->refund($this->order, $this->line, 1, 'One cent more', StaffRefunds::newToken(), $this->staff))->toThrow(OrderRefused::class);
    });

    it('is refused for an item that has not shipped, so a later cancel can still refund it', function () {
        $unshipped = shipCardLine($this->order, 0);

        expect(fn () => $this->refunds->refund($this->order, $unshipped, 100, 'Not yet', StaffRefunds::newToken(), $this->staff))->toThrow(OrderRefused::class, 'Cancel the order')
            ->and(refundRows($this->order))->toBe([]);
    });

    it('is refused for an employer-paid item, a missing item and an item of another order, and for a bad amount', function () {
        $employer = (int) DB::table('lunar_order_lines')->where('order_id', $this->order)->where('payer', 'employer')->value('id');
        DB::table('lunar_order_lines')->where('id', $employer)->update(['shipped' => 2]);
        $other = (int) DB::table('lunar_order_lines')->where('order_id', $this->w['orderB'])->value('id');
        $calls = [
            'employer item' => [$employer, 100],
            'missing item' => [999_999, 100],
            'item of another order' => [$other, 100],
            'zero' => [$this->line, 0],
            'negative' => [$this->line, -100],
        ];

        foreach ($calls as $name => [$line, $cents]) {
            expect(fn () => $this->refunds->refund($this->order, $line, $cents, 'Because', StaffRefunds::newToken(), $this->staff))->toThrow(OrderRefused::class);
        }

        expect(refundRows($this->order))->toBe([]);
    });

    it('is requested once for one token: a double click or a retry changes nothing', function () {
        $token = StaffRefunds::newToken();
        $this->refunds->refund($this->order, $this->line, 1000, 'Faulty', $token, $this->staff);

        expect(fn () => $this->refunds->refund($this->order, $this->line, 1000, 'Faulty', $token, $this->staff))->toThrow(OrderRefused::class, 'already been requested')
            ->and(refundRows($this->order))->toHaveCount(1)->and(refundAudits())->toBe(1);
    });

    it('never reuses a replayed token for a different item of the order', function () {
        $second = (int) DB::table('lunar_order_lines')->where('order_id', $this->order)->where('payer', 'employer')->value('id');
        DB::table('lunar_order_lines')->where('id', $second)->update([
            'payer' => 'employee', 'allowance_group_id' => null, 'employer_units' => 0, 'quantity' => 3, 'shipped' => 2, 'unit_price' => 1100, 'total' => 3300, 'sub_total' => 3000, 'tax_total' => 300,
        ]);
        $token = StaffRefunds::newToken();
        $this->refunds->refund($this->order, $this->line, 1000, 'Faulty', $token, $this->staff);

        expect(fn () => $this->refunds->refund($this->order, $second, 1000, 'Replayed', $token, $this->staff))->toThrow(OrderRefused::class, 'already been requested')
            ->and(refundRows($this->order))->toBe(["staff:{$token}:{$this->line}" => 1000])->and(refundAudits())->toBe(1);
    });

    it('refuses a token that the server did not make', function (string $token) {
        expect(fn () => $this->refunds->refund($this->order, $this->line, 100, 'Because', $token, $this->staff))->toThrow(OrderRefused::class)
            ->and(refundRows($this->order))->toBe([]);
    })->with(['empty' => [''], 'short' => ['abc'], 'not hex' => [str_repeat('z', 32)]]);

    it('is refused when the order was not paid by card', function () {
        DB::table('order_details')->where('order_id', $this->order)->update(['card_paid_at' => null]);

        expect(fn () => $this->refunds->refund($this->order, $this->line, 100, 'Because', StaffRefunds::newToken(), $this->staff))->toThrow(OrderRefused::class)
            ->and(refundRows($this->order))->toBe([]);
    });
});

describe('who may refund (both directions)', function () {
    it('refuses every other role, a person without an authenticator app, a deactivated person and a signed-out caller', function () {
        $noMfa = staffMember(mfa: false, roles: [roleWith(['Refund:Order'])->name]);
        $noMfa->forceFill(['contracts_limited' => false])->save();
        $deactivated = limitedStaff(['Refund:Order'], [$this->a]);
        $deactivated->forceFill(['deactivated_at' => now()])->save();

        $refused = [
            'no permission' => staffWith(['Approve:Order', 'Cancel:Order', 'Export:OrderDetail', 'ViewAny:OrderDetail', 'Adjust:Allowance']),
            'no authenticator app' => $noMfa,
            'deactivated' => $deactivated,
        ];

        foreach ($refused as $name => $person) {
            signedIn($person);
            expect(fn () => $this->refunds->refund($this->order, $this->line, 100, 'Because', StaffRefunds::newToken(), $person))->toThrow(Exception::class);
        }

        // A staff member who is not the one signed in cannot be passed in their place.
        $this->staff = signedIn(limitedStaff([OrdersDesk::PERMISSION, 'Refund:Order'], [$this->a]));
        $other = staffWith(['Refund:Order']);
        expect(fn () => $this->refunds->refund($this->order, $this->line, 100, 'Because', StaffRefunds::newToken(), $other))->toThrow(ModelNotFoundException::class)
            ->and(refundRows($this->order))->toBe([]);
    });

    it('refuses a staff member limited to contract B for contract A’s order, as if it did not exist', function () {
        $b = signedIn(limitedStaff(['Refund:Order'], [$this->b]));

        expect(fn () => $this->refunds->refund($this->order, $this->line, 100, 'Because', StaffRefunds::newToken(), $b))->toThrow(ModelNotFoundException::class)
            ->and(refundRows($this->order))->toBe([])->and(refundAudits())->toBe(0);
    });

    it('lets a super admin and an all-contracts holder refund in any contract', function () {
        foreach ([superAdmin(), staffWith(['Refund:Order'], ['contracts_limited' => false])] as $person) {
            signedIn($person);
            $this->refunds->refund($this->order, $this->line, 100, 'Goodwill', StaffRefunds::newToken(), $person);
        }

        expect(refundRows($this->order))->toHaveCount(2);
    });

    it('refuses a caller who is not signed in as staff, even with a client person signed in', function () {
        Auth::guard('staff')->forgetUser();
        actAs($this->w['a']['owner']);

        expect(fn () => $this->refunds->refund($this->order, $this->line, 100, 'Because', StaffRefunds::newToken(), $this->staff))->toThrow(ModelNotFoundException::class);
    });
});

describe('a refund that failed', function () {
    beforeEach(function () {
        $this->refund = $this->refunds->refund($this->order, $this->line, 1000, 'Faulty', StaffRefunds::newToken(), $this->staff);
        inContract($this->a, fn () => RefundRequest::query()->findOrFail($this->refund->id)->forceFill(['status' => RefundStatus::Failed, 'failure_reason' => 'card closed'])->save());
    });

    it('is recorded as repaid another way, by a holder, with an audit row, and then counts against the cap', function () {
        $done = $this->refunds->recordAlternative($this->order, $this->refund->id, 'BANK-123', $this->staff);

        expect($done->alternative_refund_reference)->toBe('BANK-123')->and($done->alternative_refund_recorded_at)->not->toBeNull();
        $audit = DB::table('audits')->where('event', 'staff_alternative_refund')->first();
        expect($audit->user_id)->toBe($this->staff->id)->and(json_decode($audit->new_values, true)['reference'])->toBe('BANK-123')
            ->and(fn () => $this->refunds->refund($this->order, $this->line, 1300, 'Over the cap', StaffRefunds::newToken(), $this->staff))->toThrow(OrderRefused::class)
            ->and(fn () => $this->refunds->recordAlternative($this->order, $this->refund->id, 'AGAIN', $this->staff))->toThrow(OrderRefused::class);
    });

    it('does not count against the cap until it is repaid another way', function () {
        $this->refunds->refund($this->order, $this->line, 2200, 'Full shipped value', StaffRefunds::newToken(), $this->staff);

        expect(array_sum(refundRows($this->order)))->toBe(3200);
    });

    it('refuses to record a repayment once the item was refunded again up to its shipped value', function () {
        $this->refunds->refund($this->order, $this->line, 2200, 'Re-issued', StaffRefunds::newToken(), $this->staff);

        expect(fn () => $this->refunds->recordAlternative($this->order, $this->refund->id, 'BANK-9', $this->staff))->toThrow(OrderRefused::class, 'shipped value')
            ->and(array_sum(refundRows($this->order)))->toBe(3200)
            ->and(DB::table('audits')->where('event', 'staff_alternative_refund')->count())->toBe(0);
    });

    it('needs a reference, a failed refund of this order, and the permission', function () {
        expect(fn () => $this->refunds->recordAlternative($this->order, $this->refund->id, '  ', $this->staff))->toThrow(OrderRefused::class)
            ->and(fn () => $this->refunds->recordAlternative($this->order, 999_999, 'X', $this->staff))->toThrow(ModelNotFoundException::class)
            ->and(fn () => $this->refunds->recordAlternative($this->w['orderB'], $this->refund->id, 'X', $this->staff))->toThrow(ModelNotFoundException::class);

        $other = signedIn(staffWith(['Cancel:Order', 'Approve:Order']));
        expect(fn () => $this->refunds->recordAlternative($this->order, $this->refund->id, 'X', $other))->toThrow(AuthorizationException::class);
        $b = signedIn(limitedStaff(['Refund:Order'], [$this->b]));
        expect(fn () => $this->refunds->recordAlternative($this->order, $this->refund->id, 'X', $b))->toThrow(ModelNotFoundException::class)
            ->and(DB::table('refund_requests')->where('id', $this->refund->id)->value('alternative_refund_reference'))->toBeNull();
    });
});

describe('the "Refund an item" button on the order record', function () {
    it('is shown while something is still refundable, and hidden once it is all refunded', function () {
        usePanel('lunar');
        $this->staff = signedIn(limitedStaff([OrdersDesk::PERMISSION, 'Refund:Order'], [$this->a]));
        $page = fn () => Livewire::withQueryParams(['order' => $this->order])->test(OrderDeskRecord::class);

        $page()->assertActionVisible('refund');

        $this->refunds->refund($this->order, $this->line, 1500, 'Part refund', StaffRefunds::newToken(), $this->staff);
        $page()->assertActionVisible('refund');

        $this->refunds->refund($this->order, $this->line, 700, 'Rest of the shipped value', StaffRefunds::newToken(), $this->staff);
        $page()->assertActionHidden('refund');
    });
});
