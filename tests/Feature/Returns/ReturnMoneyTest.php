<?php

use App\Allowances\Allowances;
use App\Models\Contract;
use App\Models\Invoice;
use App\Models\OrderDetail;
use App\Models\OrderReturn;
use App\Models\RefundRequest;
use App\Notifications\SystemAlert;
use App\Orders\BillableFrom;
use App\Orders\OrderExits;
use App\Orders\OrderRefused;
use App\Orders\RefundCap;
use App\Orders\SpendReport;
use App\Orders\StaffOrderReader;
use App\Orders\StaffRefunds;
use App\Returns\ReturnCompletion;
use App\Returns\ReturnRefused;
use App\Returns\ReturnRequests;
use App\Support\ContractContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Lunar\Admin\Models\Staff;

/*
 * Task 16B-1: the money of a return. It moves only at completion, only through RefundRequests and
 * Allowances, in integer cents, and a mixed order nets to zero: card refunds, allowance units and billing.
 * The order: 2 funded units and 3 card units at $11.00 each ($1.00 GST inside).
 */

beforeEach(function () {
    Notification::fake();
    config(['emails.alert_to' => 'ops@example.test']);
    $this->w = returnWorld();
    $this->order = $this->w['orderId'];
    $this->card = $this->w['card'];
    $this->funded = $this->w['funded'];
    $this->buyer = $this->w['eastUser'];
});

describe('completing a return', function () {
    it('refunds returned card units at the unit price, keyed to the return, and counts them as returned', function () {
        $return = finishReturn($this->buyer, $this->order, [$this->card => 2]);

        expect($return->status)->toBe('completed')
            ->and(refundCauses($this->order))->toBe(["return:{$return->rma}:{$this->card}" => 2200])
            ->and(lineCounts($this->card)['returned'])->toBe(2)
            ->and($return->lines->sole()->fresh()->refunded_cents)->toBe(2200)
            ->and(RefundRequest::query()->sole()->status->value)->toBe('pending')
            ->and(DB::table('audits')->where('event', 'return_completed')->count())->toBe(1);
    });

    it('gives funded units back to the allowance and refunds nothing', function () {
        expect(figures($this->buyer, $this->w['tops']))->toBe([2, 0, 2]);

        finishReturn($this->buyer, $this->order, [$this->funded => 2]);

        expect(figures($this->buyer, $this->w['tops']))->toBe([4, 0, 0])
            ->and(lineCounts($this->funded)['returned'])->toBe(2)
            ->and(refundCauses($this->order))->toBe([]);
    });

    it('gives no money for units that did not arrive or were damaged by the wearer', function () {
        $return = finishReturn($this->buyer, $this->order, [$this->card => 3], [$this->card => ['received' => 2, 'condition' => 'wearer_damaged']]);

        expect($return->status)->toBe('completed')->and(refundCauses($this->order))->toBe([])->and(lineCounts($this->card)['returned'])->toBe(0);

        $second = finishReturn($this->buyer, $this->order, [$this->card => 3], [$this->card => ['received' => 1, 'condition' => 'as_new']]);
        expect(refundCauses($this->order))->toBe(["return:{$second->rma}:{$this->card}" => 1100])->and(lineCounts($this->card)['returned'])->toBe(1);

        $none = finishReturn($this->buyer, $this->order, [$this->card => 2], [$this->card => ['received' => 0, 'condition' => null]]);
        expect($none->lines->sole()->fresh()->accepted_quantity)->toBe(0)->and(count(refundCauses($this->order)))->toBe(1);
    });

    it('refuses a second completion, a completion from the wrong status, and a repeat changes nothing', function () {
        $return = askReturn($this->buyer, $this->order, [$this->card => 1]);
        $staff = returnStaff();

        expect(fn () => app(ReturnCompletion::class)->complete($return->id, $staff))->toThrow(ReturnRefused::class, 'received');
        receiveReturn($return->fresh('lines'), $staff);
        expect(fn () => app(ReturnCompletion::class)->complete($return->id, $staff))->not->toThrow(Throwable::class);

        $before = [orderData(), lineCounts($this->card)];
        expect(fn () => app(ReturnCompletion::class)->complete($return->id, $staff))->toThrow(ReturnRefused::class)
            ->and([orderData(), lineCounts($this->card)])->toBe($before)
            ->and(RefundRequest::query()->count())->toBe(1);
    });

    it('never calls the card for an employer line, and never refunds freight', function () {
        $freight = addChargeLine($this->order, 'freight', 1, 800, 73);
        DB::table('lunar_order_lines')->where('id', $freight)->update(['payer' => 'employee']);
        finishReturn($this->buyer, $this->order, [$this->funded => 2, $this->card => 3]);

        expect(array_sum(refundCauses($this->order)))->toBe(3300)->and(DB::table('refund_requests')->where('order_line_id', $freight)->count())->toBe(0);
    });
});

describe('a mixed order nets to zero', function () {
    it('returns everything: card refunds equal the card paid, the allowance is whole again, and nothing is left to bill', function () {
        // One card unit was covered from the allowance (staff cover), so the card was refunded for it already.
        $staff = signedIn(staffWith(['Adjust:Allowance']));
        app(Allowances::class)->cover($this->card, 1, 'Approved by the client by phone', $staff);
        expect(refundCauses($this->order))->toHaveCount(1)->and(array_sum(refundCauses($this->order)))->toBe(1100);

        // Bill what shipped: 2 funded units and the 1 covered unit.
        runBilling();
        $draft = Invoice::query()->where('status', 'draft')->sole();
        expect($draft->total_cents)->toBe(3300);

        finishReturn($this->buyer, $this->order, [$this->funded => 2, $this->card => 3]);

        // Card: $33.00 paid, $11.00 refunded for the covered unit, $22.00 for the two card-paid units.
        expect(array_sum(refundCauses($this->order)))->toBe(3300)
            // Allowance: the 2 funded units and the covered unit are back (4 granted, 1 spent on the cover then returned).
            ->and(figures($this->buyer, $this->w['tops']))->toBe([4, 0, 0])
            ->and(lineCounts($this->funded)['returned'])->toBe(2)->and(lineCounts($this->card)['returned'])->toBe(3);

        // Billing: the draft shrinks to nothing.
        runBilling();
        expect(Invoice::query()->where('kind', 'invoice')->sole()->status)->toBe('discarded');
    });
});

describe('a cover before shipping', function () {
    /**
     * A card line of 2 units at $11.00. One unit is covered from the allowance before anything ships
     * (the card was refunded for it then), and the units ship and come back one at a time.
     */
    function coveredBeforeShipping(array $w): void
    {
        DB::table('lunar_order_lines')->where('id', $w['card'])->update(['quantity' => 2, 'shipped' => 0, 'total' => 2200, 'sub_total' => 2000, 'tax_total' => 200]);
        app(Allowances::class)->cover($w['card'], 1, 'Approved by the client by phone', signedIn(staffWith(['Adjust:Allowance'])));
    }

    function shipTo(int $lineId, int $shipped): void
    {
        DB::table('lunar_order_lines')->where('id', $lineId)->update(['shipped' => $shipped]);
    }

    function coverReversals(int $lineId): int
    {
        return DB::table('allowance_entries')->where('order_line_id', $lineId)->where('type', 'return')->count();
    }

    it('completes both returns when the covered unit ships and comes back first, with one card refund and one cover reversal', function () {
        coveredBeforeShipping($this->w);
        expect(array_sum(refundCauses($this->order)))->toBe(1100);

        shipTo($this->card, 1);
        $first = finishReturn($this->buyer, $this->order, [$this->card => 1]);
        expect($first->status)->toBe('completed')->and(coverReversals($this->card))->toBe(1)
            ->and(DB::table('refund_requests')->where('cause', 'like', 'return:%')->count())->toBe(0);

        shipTo($this->card, 2);
        $second = finishReturn($this->buyer, $this->order, [$this->card => 1]);

        expect($second->status)->toBe('completed')
            ->and(DB::table('refund_requests')->where('cause', 'like', 'return:%')->pluck('amount_cents', 'cause')->all())->toBe(["return:{$second->rma}:{$this->card}" => 1100])
            ->and(coverReversals($this->card))->toBe(1)
            ->and(lineCounts($this->card)['returned'])->toBe(2);

        runBilling();
        expect((int) DB::table('invoice_lines')->where('order_line_id', $this->card)->sum('units'))->toBe(0)
            ->and(Invoice::query()->sole()->total_cents)->toBe(2200); // the funded line only
    });

    it('never bills a covered unit that came back, while the other unit is still held', function () {
        coveredBeforeShipping($this->w);
        shipTo($this->card, 1);
        finishReturn($this->buyer, $this->order, [$this->card => 1]);
        shipTo($this->card, 2);

        runBilling();

        // The funded line (2 units) only: the covered card unit went back, so it is not billed.
        expect((int) DB::table('invoice_lines')->where('order_line_id', $this->card)->sum('units'))->toBe(0)
            ->and(Invoice::query()->sole()->total_cents)->toBe(2200);
    });

    it('completes both returns in the other order: both units shipped, the card unit returned first', function () {
        coveredBeforeShipping($this->w);
        shipTo($this->card, 2);

        $first = finishReturn($this->buyer, $this->order, [$this->card => 1]);
        $second = finishReturn($this->buyer, $this->order, [$this->card => 1]);

        expect([$first->status, $second->status])->toBe(['completed', 'completed'])
            ->and(DB::table('refund_requests')->where('cause', 'like', 'return:%')->count())->toBe(1)
            ->and(coverReversals($this->card))->toBe(1)
            ->and(lineCounts($this->card)['returned'])->toBe(2);

        runBilling();
        expect((int) DB::table('invoice_lines')->where('order_line_id', $this->card)->sum('units'))->toBe(0);
    });
});

describe('the lock order', function () {
    it('takes the order, then the audit chain head, then the allowance accounts', function () {
        $return = askReturn($this->buyer, $this->order, [$this->funded => 1]);
        $staff = returnStaff();
        receiveReturn($return->fresh('lines'), $staff);
        signedIn($staff);
        $locks = [];
        DB::listen(function ($query) use (&$locks): void {
            if (preg_match('/for (no key )?update/', $query->sql) === 1) {
                preg_match('/from "(\w+)"/', $query->sql, $table);
                $locks[] = $table[1] ?? '?';
            }
        });

        app(ReturnCompletion::class)->complete($return->id, $staff);

        $head = array_search('audit_chain_head', $locks, true);
        $account = array_search('allowance_accounts', $locks, true);

        expect($head)->not->toBeFalse()->and($account)->not->toBeFalse()
            ->and(array_search('order_details', $locks, true))->toBeLessThan($head)
            ->and($head)->toBeLessThan($account);
    });
});

describe('billing', function () {
    it('lowers the bill when units are returned before billing', function () {
        finishReturn($this->buyer, $this->order, [$this->funded => 1]);

        runBilling();

        expect(Invoice::query()->sole()->total_cents)->toBe(1100);
    });

    it('shrinks a draft when units on it are returned', function () {
        runBilling();
        expect(Invoice::query()->sole()->total_cents)->toBe(2200);

        finishReturn($this->buyer, $this->order, [$this->funded => 1]);
        runBilling();

        expect(Invoice::query()->sole()->total_cents)->toBe(1100)->and(Invoice::query()->sole()->lines->sole()->units)->toBe(1);
    });

    it('issues an adjustment note when units on a sent invoice are returned', function () {
        runBilling();
        $invoice = asStaffSend(Invoice::query()->sole());

        finishReturn($this->buyer, $this->order, [$this->funded => 1]);
        $result = runBilling();
        $note = Invoice::query()->findOrFail($result['credit_note_ids'][0]);

        expect($note->kind)->toBe('credit_note')->and($note->credits_invoice_id)->toBe($invoice->id)->and($note->credit_reason)->toBe('return')
            ->and($note->total_cents)->toBe(1100)
            ->and(runBilling()['credit_note_ids'])->toBe([]);
    });

    it('never runs billing or touches an invoice itself', function () {
        runBilling();
        $before = DB::table('invoices')->get()->toJson().DB::table('invoice_lines')->get()->toJson();

        finishReturn($this->buyer, $this->order, [$this->funded => 1]);

        expect(DB::table('invoices')->get()->toJson().DB::table('invoice_lines')->get()->toJson())->toBe($before);
    });
});

describe('the shared refund cap', function () {
    it('counts staff, return and cover refunds, and ignores cancel_rest, exit and edit refunds', function () {
        $causes = ['cancel_rest' => 100, 'exit:cancelled' => 100, 'edit:1:2' => 100, 'staff:abc:1' => 100, 'return:RMA-1-1:1' => 100, 'cover:5' => 100];

        foreach ($causes as $cause => $cents) {
            RefundRequest::factory()->create(['order_id' => $this->order, 'order_line_id' => $this->card, 'amount_cents' => $cents, 'cause' => $cause]);
        }

        expect(RefundCap::counted($this->card))->toBe(300);
        expect(RefundCap::counts('cancel_rest'))->toBeFalse()->and(RefundCap::counts('return:RMA-1-1:1'))->toBeTrue();
    });

    it('cuts a return refund to what staff refunds left, and tells staff', function () {
        $staff = returnStaff(['Refund:Order']);
        app(StaffRefunds::class)->refund($this->order, $this->card, 2000, 'Goodwill for the delay', StaffRefunds::newToken(), $staff);

        $return = finishReturn($this->buyer, $this->order, [$this->card => 3]);

        expect(refundCauses($this->order)["return:{$return->rma}:{$this->card}"])->toBe(1300)
            ->and(array_sum(refundCauses($this->order)))->toBe(3300);
        Notification::assertSentOnDemandTimes(SystemAlert::class, 1);
    });

    it('stops a staff refund once return refunds used the cap', function () {
        finishReturn($this->buyer, $this->order, [$this->card => 2]);
        $staff = returnStaff(['Refund:Order']);

        expect(fn () => app(StaffRefunds::class)->refund($this->order, $this->card, 1200, 'Too much', StaffRefunds::newToken(), $staff))->toThrow(OrderRefused::class, '$11.00')
            ->and(app(StaffRefunds::class)->refund($this->order, $this->card, 1100, 'The rest', StaffRefunds::newToken(), $staff)->amount_cents)->toBe(1100);
    });

    it('does not let cancel-rest refunds reduce what a return can refund', function () {
        fakeShipStation();
        configureShipStation();
        $w = returnWorld(delivered: false);
        shipCardLine($w['orderId'], 2); // 3 ordered, 2 shipped
        $staff = signedIn(staffWith(['Cancel:Order']));
        app(OrderExits::class)->cancelRest($w['orderId'], $staff, 'The rest is not needed');
        expect(refundCauses($w['orderId']))->toBe(['cancel_rest' => 1100]);

        $return = finishReturn($w['eastUser'], $w['orderId'], [$w['card'] => 2]);

        expect(refundCauses($w['orderId']))->toBe(['cancel_rest' => 1100, "return:{$return->rma}:{$w['card']}" => 2200]);
    });

    it('keeps a failed return refund that staff repaid another way inside the cap', function () {
        $return = finishReturn($this->buyer, $this->order, [$this->card => 2]);
        $refund = RefundRequest::query()->sole();
        DB::table('refund_requests')->where('id', $refund->id)->update(['status' => 'failed']);

        expect(RefundCap::counted($this->card))->toBe(0);
        $staff = returnStaff(['Refund:Order']);
        app(StaffRefunds::class)->refund($this->order, $this->card, 3300, 'Pay again by hand', StaffRefunds::newToken(), $staff);

        expect(fn () => app(StaffRefunds::class)->recordAlternative($this->order, $refund->id, 'EFT 123', $staff))->toThrow(OrderRefused::class, 'already been refunded');
    });
});

describe('decoration', function () {
    function decoratedReturnWorld(string $payer): array
    {
        $decoration = ['type' => 'decoration', 'data' => ['decorations' => [['name' => 'Logo', 'position' => 'left_chest', 'method' => 'embroidery']], 'applies' => [], 'lead_time_days' => 0, 'no_change_of_mind_returns' => false, 'employer_always_pays' => false]];
        $world = returnWorld(extraParts: ['products_prices' => [$decoration]]);
        $line = $payer === 'employee' ? $world['card'] : $world['funded'];
        $row = DB::table('lunar_order_lines')->where('id', $line)->first();
        $world['decoration'] = addChargeLine($world['orderId'], 'decoration', $row->quantity, 500, 45);
        DB::table('lunar_order_lines')->where('id', $world['decoration'])->update(['payer' => $payer, 'product_id' => $row->product_id, 'membership_id' => $row->membership_id]);
        $world['line'] = $line;

        return $world;
    }

    it('refunds the card-paid decoration share only for faulty units', function () {
        $w = decoratedReturnWorld('employee');

        $asNew = finishReturn($w['eastUser'], $w['orderId'], [$w['card'] => 1]);
        expect(refundCauses($w['orderId']))->toBe(["return:{$asNew->rma}:{$w['card']}" => 1100]);

        $faulty = finishReturn($w['eastUser'], $w['orderId'], [$w['card'] => 2], [$w['card'] => ['received' => 2, 'condition' => 'faulty']], 'faulty');
        expect(refundCauses($w['orderId']))->toBe([
            "return:{$asNew->rma}:{$w['card']}" => 1100,
            "return:{$faulty->rma}:{$w['card']}" => 2200,
            "return:{$faulty->rma}:{$w['decoration']}" => 1000,
        ])->and($faulty->lines->sole()->fresh()->refunded_cents)->toBe(3200);
    });

    it('credits employer-paid decoration through billing only for faulty units, and never refunds freight', function () {
        $w = decoratedReturnWorld('employer');
        runBilling();
        expect(Invoice::query()->sole()->total_cents)->toBe(2200 + 1000);

        finishReturn($w['eastUser'], $w['orderId'], [$w['funded'] => 1]);
        expect(lineCounts($w['decoration'])['returned'])->toBe(0);

        finishReturn($w['eastUser'], $w['orderId'], [$w['funded'] => 1], [$w['funded'] => ['received' => 1, 'condition' => 'faulty']], 'faulty');
        expect(DB::table('lunar_order_lines')->where('id', $w['decoration'])->value('returned'))->toBe(1); // one decoration unit for the one faulty unit
    });
});

describe('spend reports', function () {
    it('subtracts returned employer units, so the report matches the invoices', function () {
        $before = collect(app(SpendReport::class)->rows($this->w['owner']))->sum('employer_cents');
        expect($before)->toBe(2200);

        finishReturn($this->buyer, $this->order, [$this->funded => 1]);
        $after = collect(app(SpendReport::class)->rows($this->w['owner']))->sum('employer_cents');

        expect($after)->toBe(1100);
        runBilling();
        expect(Invoice::query()->sole()->total_cents)->toBe(1100);
    });

    it('leaves card spend to refunds, not to the employer figure', function () {
        finishReturn($this->buyer, $this->order, [$this->card => 3]);
        $rows = collect(app(SpendReport::class)->rows($this->w['owner']));

        expect($rows->sum('employer_cents'))->toBe(2200);
    });
});

describe('what the desk shows', function () {
    it('takes returned employer units off the employer-pays figure, on the desk reader and on a plain read', function () {
        $staff = returnStaff();
        expect(BillableFrom::of(app(StaffOrderReader::class)->order($this->order, $staff))->employerCents)->toBe(2200);

        finishReturn($this->buyer, $this->order, [$this->funded => 1]);

        expect(BillableFrom::of(app(StaffOrderReader::class)->order($this->order, $staff))->employerCents)->toBe(1100)
            ->and(BillableFrom::of(OrderDetail::query()->where('order_id', $this->order)->with('version')->firstOrFail())->employerCents)->toBe(1100);

        finishReturn($this->buyer, $this->order, [$this->funded => 1]);

        expect(BillableFrom::of(app(StaffOrderReader::class)->order($this->order, $staff))->employerCents)->toBe(0)
            ->and(BillableFrom::of(app(StaffOrderReader::class)->order($this->order, $staff))->label())->toBe('Nothing to bill');
    });
});

describe('who may finish a return', function () {
    it('lets each step be done only by the permission that owns it', function () {
        $return = askReturn($this->buyer, $this->order, [$this->card => 1]);
        $service = app(ReturnRequests::class);
        $onlyReceive = staffWith(['Receive:OrderReturn', 'ViewAny:OrderReturn']);
        $onlyApprove = staffWith(['Approve:OrderReturn', 'ViewAny:OrderReturn']);
        $nothing = staffWith(['ViewAny:OrderReturn']);
        $items = [$this->card => ['received' => 1, 'condition' => 'as_new']];
        $as = fn (Staff $staff, Closure $call): mixed => $call(signedIn($staff));

        foreach ([$onlyReceive, $nothing] as $staff) {
            expect(fn () => $as($staff, fn ($by) => $service->approve($return->id, $by)))->toThrow(AuthorizationException::class)
                ->and(fn () => $as($staff, fn ($by) => $service->reject($return->id, $by, 'Not eligible')))->toThrow(AuthorizationException::class);
        }

        $as($onlyApprove, fn ($by) => $service->approve($return->id, $by));

        foreach ([$onlyApprove, $nothing] as $staff) {
            expect(fn () => $as($staff, fn ($by) => $service->receive($return->id, $items, $by)))->toThrow(AuthorizationException::class);
        }

        $as($onlyReceive, fn ($by) => $service->receive($return->id, $items, $by));

        foreach ([$onlyReceive, $nothing] as $staff) {
            expect(fn () => $as($staff, fn ($by) => app(ReturnCompletion::class)->complete($return->id, $by)))->toThrow(AuthorizationException::class);
        }

        expect($as($onlyApprove, fn ($by) => app(ReturnCompletion::class)->complete($return->id, $by))->status)->toBe('completed');
    });

    it('moves a return only forward: no skipping, no second decision, and a rejected return can never be received', function () {
        $return = askReturn($this->buyer, $this->order, [$this->card => 1]);
        $staff = returnStaff();
        $service = app(ReturnRequests::class);
        $items = [$this->card => ['received' => 1, 'condition' => 'as_new']];

        expect(fn () => $service->receive($return->id, $items, $staff))->toThrow(ReturnRefused::class);
        $service->reject($return->id, $staff, 'Not eligible under the contract');

        expect(fn () => $service->approve($return->id, $staff))->toThrow(ReturnRefused::class)
            ->and(fn () => $service->receive($return->id, $items, $staff))->toThrow(ReturnRefused::class)
            ->and(fn () => app(ReturnCompletion::class)->complete($return->id, $staff))->toThrow(ReturnRefused::class)
            ->and(fn () => $service->reject(askReturn($this->buyer, $this->order, [$this->card => 1])->id, $staff, ''))->toThrow(ReturnRefused::class)
            ->and(dbRefuses(fn () => DB::table('order_returns')->where('id', $return->id)->update(['status' => 'completed'])))->toBeTrue();
    });

    it('frees the units of a rejected return, so they can be returned again', function () {
        $return = askReturn($this->buyer, $this->order, [$this->card => 3]);
        expect(fn () => askReturn($this->buyer, $this->order, [$this->card => 1]))->toThrow(ReturnRefused::class);

        app(ReturnRequests::class)->reject($return->id, returnStaff(), 'Not eligible under the contract');

        expect(askReturn($this->buyer, $this->order, [$this->card => 3])->status)->toBe('requested');
    });

    it('refuses a receipt that miscounts, forgets a line, or names an unknown condition', function () {
        $return = askReturn($this->buyer, $this->order, [$this->card => 2]);
        $staff = returnStaff();
        $service = app(ReturnRequests::class);
        $service->approve($return->id, $staff);

        foreach ([
            [$this->card => ['received' => 3, 'condition' => 'as_new']],
            [$this->card => ['received' => 1, 'condition' => 'lovely']],
            [$this->card => ['received' => 1, 'condition' => null]],
            [$this->card => ['received' => -1, 'condition' => 'as_new']],
            [],
            [$this->card => ['received' => 1, 'condition' => 'as_new'], $this->funded => ['received' => 1, 'condition' => 'as_new']],
        ] as $items) {
            expect(fn () => $service->receive($return->id, $items, $staff))->toThrow(ReturnRefused::class);
        }

        expect($return->fresh()->status)->toBe('approved');
    });
});

describe('two clients', function () {
    beforeEach(function () {
        $this->other = returnWorld();
        $this->otherContract = $this->other['contract'];
        $this->otherReturn = inContract($this->otherContract, fn (): OrderReturn => askReturn($this->other['eastUser'], $this->other['orderId'], [$this->other['card'] => 1]));
        $this->limited = limitedStaff(['ViewAny:OrderReturn', 'Create:OrderReturn', 'Approve:OrderReturn', 'Receive:OrderReturn'], [$this->w['contract']]);
        app(ContractContext::class)->set($this->w['contract']); // a client request runs inside the signed-in person's own contract
    });

    it('gives staff limited to contract A a 404 on every action for a contract B return, by id', function () {
        signedIn($this->limited);
        $service = app(ReturnRequests::class);
        $id = $this->otherReturn->id;
        $before = orderData();

        expect(fn () => $service->approve($id, $this->limited))->toThrow(ModelNotFoundException::class)
            ->and(fn () => $service->reject($id, $this->limited, 'No thanks'))->toThrow(ModelNotFoundException::class)
            ->and(fn () => $service->receive($id, [], $this->limited))->toThrow(ModelNotFoundException::class)
            ->and(fn () => app(ReturnCompletion::class)->complete($id, $this->limited))->toThrow(ModelNotFoundException::class)
            ->and(fn () => $service->request($this->other['orderId'], $this->limited, 'change_of_mind', 'Wrong size', null, [$this->other['card'] => 1], ReturnRequests::newToken()))->toThrow(ModelNotFoundException::class)
            ->and(orderData())->toBe($before)->and(DB::table('order_returns')->where('id', $id)->value('status'))->toBe('requested');
    });

    it('refuses a client of contract A who asks for a return of contract B’s order or line', function () {
        // The other contract's order is not found from this contract: by order id, and by line id inside this contract's order.
        actAs($this->w['eastUser']);

        expect(fn () => app(ReturnRequests::class)->request($this->other['orderId'], $this->w['eastUser'], 'change_of_mind', 'Wrong size', null, [$this->other['card'] => 1], ReturnRequests::newToken()))->toThrow(ModelNotFoundException::class)
            ->and(fn () => askReturn($this->w['eastUser'], $this->order, [$this->other['card'] => 1]))->toThrow(ReturnRefused::class);
    });

    it('never mixes contracts when a completed return in A is checked against B’s refunds and lines', function () {
        finishReturn($this->buyer, $this->order, [$this->card => 1]);

        expect(DB::table('refund_requests')->where('order_id', $this->other['orderId'])->count())->toBe(0)
            ->and(lineCounts($this->other['card'])['returned'])->toBe(0);
    });
});
