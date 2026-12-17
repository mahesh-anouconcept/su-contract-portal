<?php

use App\ContractEngine\ContractParts;
use App\ContractEngine\ContractPublisher;
use App\ContractEngine\ContractRulesRefused;
use App\Enums\AllowanceMode;
use App\Enums\ContractStatus;
use App\Enums\OrderState;
use App\Filament\Client\Pages\OrderApprovalsInbox;
use App\Lunar\Models\Transaction;
use App\Models\Contract;
use App\Models\ContractVersion;
use App\Models\OrderApproval;
use App\Models\OrderDetail;
use App\Models\RefundRequest;
use App\Orders\Checkout;
use App\Orders\OrderApprovals;
use App\Orders\OrderExits;
use App\Orders\OrderRefused;
use App\Orders\OrderRules;
use App\Orders\PayerSplit;
use App\Orders\PricedItem;
use App\Support\ContractContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

/*
 * Task B2: the contract builder and the order engine use the same keys. Every contract in this file
 * is saved through ContractParts and published through ContractPublisher (publishContractVersion), and
 * every order goes through the real cart and Checkout::place. Prices: a Polo is $11.00 and a Cap $5.50
 * (GST included); the first two Polos are covered by the allowance.
 */

/** Polos and caps in the East user's cart, then the real checkout. */
function journeyOrder(array $w, int $tops, int $caps = 0): OrderDetail
{
    foreach ([[$w['tops'], $tops], [$w['cap'], $caps]] as [$variant, $quantity]) {
        if ($quantity > 0) {
            stockCart($w['eastUser'], $variant, $quantity);
        }
    }

    actAs($w['eastUser']);

    return app(Checkout::class)->place($w['eastUser']->id, 'branch:'.$w['east']->id, [], (string) Str::uuid());
}

/** @return list<string> "step:kind:decision" for the order, in order */
function journeySteps(int $orderId): array
{
    return OrderApproval::query()->where('order_id', $orderId)->orderBy('round')->orderBy('step')->get()
        ->map(fn (OrderApproval $step): string => "{$step->step}:{$step->kind}:{$step->decision}")->all();
}

/** The card payment arrives from Stripe, through the signed webhook. */
function journeyCardPaid(OrderDetail $order, string $eventId = 'evt_journey'): void
{
    $amount = $order->card_total_cents;
    [$body, $headers] = signedStripeEvent('payment_intent.succeeded', [
        'id' => $order->payment_intent_id, 'object' => 'payment_intent', 'amount' => $amount, 'amount_received' => $amount, 'currency' => 'aud', 'status' => 'succeeded',
        'metadata' => ['order_id' => (string) $order->order_id, 'contract_id' => (string) $order->contract_id],
    ], $eventId);
    test()->call('POST', '/stripe/webhook', [], [], [], ['HTTP_STRIPE_SIGNATURE' => $headers['Stripe-Signature'], 'CONTENT_TYPE' => 'application/json'], $body)->assertOk();
}

beforeEach(function () {
    Notification::fake();
    $this->stripe = fakeStripe();
    usePanel('portal');
});

describe('who pays', function () {
    it('splits an order to the cent for each payer model, GST included', function (string $model, bool $cardAllowed, int $employer, int $card, string $state, array $lines) {
        $w = shopWorld(whoPays: ['payer_model' => $model, 'card_extras_allowed' => $cardAllowed], approvals: ['mode' => 'none']);
        $order = journeyOrder($w, 3, 1); // 3 Polos ($33.00, GST $3.00) and a Cap ($5.50, GST $0.50)

        expect($order->employer_total_cents)->toBe($employer)->and($order->card_total_cents)->toBe($card)
            ->and($order->employer_total_cents + $order->card_total_cents)->toBe(3850)
            ->and($order->gst_total_cents)->toBe(350)
            ->and($order->state->value)->toBe($state);

        // The money is on the lines too: each line's payer, quantity, total and GST, to the cent.
        $rows = DB::table('lunar_order_lines')->where('order_id', $order->order_id)->where('line_type', 'product')->get();
        $found = $rows->map(fn (object $line): string => "{$line->payer}:{$line->quantity}:{$line->total}:{$line->tax_total}")->sort()->values()->all();
        $expected = $lines;
        sort($expected);

        expect($rows->sum('total'))->toBe(3850)->and($rows->sum('tax_total'))->toBe(350)->and($found)->toBe($expected);
    })->with([
        'allowance, card allowed: two Polos covered, the rest by card' => ['allowance', true, 2200, 1650, 'awaiting_payment', ['employer:2:2200:200', 'employee:1:1100:100', 'employee:1:550:50']],
        'employer: the company pays everything, no card' => ['employer', false, 3850, 0, 'approved', ['employer:2:2200:200', 'employer:1:1100:100', 'employer:1:550:50']],
        'person: the person pays everything by card, the allowance unused' => ['person', false, 0, 3850, 'awaiting_payment', ['employee:3:3300:300', 'employee:1:550:50']],
        'person: the card setting does not stop card payment' => ['person', true, 0, 3850, 'awaiting_payment', ['employee:3:3300:300', 'employee:1:550:50']],
    ]);

    it('refuses what the allowance does not cover when the contract allows no card, and changes nothing', function () {
        $w = shopWorld(whoPays: ['payer_model' => 'allowance', 'card_extras_allowed' => false], approvals: ['mode' => 'none']);
        stockCart($w['eastUser'], $w['tops'], 3);
        actAs($w['eastUser']);
        $before = checkoutData();

        expect(fn () => app(Checkout::class)->place($w['eastUser']->id, 'branch:'.$w['east']->id, [], (string) Str::uuid()))->toThrow(OrderRefused::class, 'Remove 1 Polo shirt');
        expect(checkoutData())->toBe($before);
    });

    it('lets the allowance model pay an order the allowance fully covers without any card', function () {
        $w = shopWorld(whoPays: ['payer_model' => 'allowance', 'card_extras_allowed' => false], approvals: ['mode' => 'none']);
        $order = journeyOrder($w, 2);

        expect([$order->employer_total_cents, $order->card_total_cents, $order->state->value])->toBe([2200, 0, 'approved'])
            ->and($order->payment_intent_id)->toBeNull();
    });

    it('does not spend the allowance when the person pays everything', function () {
        $w = shopWorld(whoPays: ['payer_model' => 'person', 'card_extras_allowed' => true], approvals: ['mode' => 'none']);
        $before = DB::table('allowance_entries')->count();
        journeyOrder($w, 2);

        expect(DB::table('allowance_entries')->count())->toBe($before)
            ->and(DB::table('lunar_order_lines')->sum('employer_units'))->toEqual(0);
    });
});

describe('a person who pays by card', function () {
    it('pays through the Stripe webhook, then a cancel refunds every cent and the allowance is never touched', function () {
        $w = shopWorld(whoPays: ['payer_model' => 'person', 'card_extras_allowed' => false], approvals: ['mode' => 'none']);
        $entries = DB::table('allowance_entries')->count();
        $order = journeyOrder($w, 3, 1);

        expect($order->state)->toBe(OrderState::AwaitingPayment)->and($order->card_total_cents)->toBe(3850)->and($order->employer_total_cents)->toBe(0);

        journeyCardPaid($order);
        expect(stateOf($order->order_id))->toBe('approved')->and(orderOf($order->order_id)->card_paid_at)->not->toBeNull();

        $staff = signedIn(staffWith(['Cancel:Order']));
        expect(app(OrderExits::class)->cancel($order->order_id, $staff, 'Changed their mind'))->toBeTrue();

        $refunds = RefundRequest::query()->withoutGlobalScopes()->where('order_id', $order->order_id)->get();
        expect(stateOf($order->order_id))->toBe('cancelled')
            ->and($refunds->sum('amount_cents'))->toBe(3850)->and($refunds)->toHaveCount(2)
            ->and($refunds->pluck('amount_cents')->sort()->values()->all())->toBe([550, 3300])
            ->and(DB::table('allowance_entries')->count())->toBe($entries);
    });
});

describe('who approves', function () {
    it('routes an order for each approval mode', function (string $mode, ?string $approver, string $coveredState, array $coveredSteps, string $cardState, array $cardSteps) {
        $approval = ['mode' => $mode, ...($approver === null ? [] : ['over_allocation_approver' => $approver])];
        $w = shopWorld(approvals: $approval, legacy: $mode !== 'none');

        expect(OrderRules::approvalMode($w['version'])->value)->toBe($mode);

        // An order the allowance covers in full: no card.
        $covered = journeyOrder($w, 2);
        expect($covered->state->value)->toBe($coveredState)->and(journeySteps($covered->order_id))->toBe($coveredSteps)
            ->and($covered->approval_mode->value)->toBe($mode);

        // An order that goes past the allowance: the card is paid first, then approval starts.
        $past = journeyOrder($w, 0, 1);
        expect($past->state)->toBe(OrderState::AwaitingPayment);
        journeyCardPaid($past);

        expect(stateOf($past->order_id))->toBe($cardState)->and(journeySteps($past->order_id))->toBe($cardSteps);
    })->with([
        'none' => ['none', null, 'approved', [], 'approved', []],
        'su' => ['su', null, 'awaiting_approval', ['1:su:pending'], 'awaiting_approval', ['1:su:pending']],
        'client_admin' => ['client_admin', null, 'awaiting_approval', ['1:client_admin:pending'], 'awaiting_approval', ['1:client_admin:pending']],
        'both' => ['both', null, 'awaiting_approval', ['1:client_admin:pending'], 'awaiting_approval', ['1:client_admin:pending']],
        'over allowance only, Southern Uniforms approves' => ['over_allocation_only', 'su', 'approved', [], 'awaiting_approval', ['1:su:pending']],
        'over allowance only, a client admin approves' => ['over_allocation_only', 'client_admin', 'approved', [], 'awaiting_approval', ['1:client_admin:pending']],
    ]);

    it('keeps the approval window the builder set', function () {
        $w = shopWorld(approvals: ['mode' => 'su', 'expiry_days' => 3], legacy: true);

        expect($w['version']->snapshot['windows']['approval_expiry_days'])->toBe(3);
    });
});

describe('past the allowance', function () {
    it('employer pays: an order inside the allowance needs no approval, one beyond it waits for the configured approver', function (string $approver) {
        $w = shopWorld(whoPays: ['payer_model' => 'employer', 'card_extras_allowed' => false], approvals: ['mode' => 'over_allocation_only', 'over_allocation_approver' => $approver], legacy: true);

        $inside = journeyOrder($w, 2);
        expect($inside->state->value)->toBe('approved')->and(journeySteps($inside->order_id))->toBe([]);

        $beyond = journeyOrder($w, 3);
        expect($beyond->card_total_cents)->toBe(0)->and($beyond->state->value)->toBe('awaiting_approval')
            ->and(journeySteps($beyond->order_id))->toBe(["1:{$approver}:pending"]);

        // A line with no allowance group at all (the Cap) is past the allowance too.
        $cap = journeyOrder($w, 0, 1);
        expect($cap->state->value)->toBe('awaiting_approval');
    })->with(['su', 'client_admin']);

    it('allowance model: unchanged, only a card line needs approval', function () {
        $w = shopWorld(whoPays: ['payer_model' => 'allowance', 'card_extras_allowed' => true], approvals: ['mode' => 'over_allocation_only', 'over_allocation_approver' => 'client_admin'], legacy: true);

        $inside = journeyOrder($w, 2);
        expect($inside->state->value)->toBe('approved')->and(journeySteps($inside->order_id))->toBe([]);

        $beyond = journeyOrder($w, 3);
        journeyCardPaid($beyond);
        expect(stateOf($beyond->order_id))->toBe('awaiting_approval')->and(journeySteps($beyond->order_id))->toBe(['1:client_admin:pending']);
    });

    it('person pays: client_admin approval works', function () {
        $w = shopWorld(whoPays: ['payer_model' => 'person', 'card_extras_allowed' => true], approvals: ['mode' => 'client_admin'], legacy: true);
        $order = journeyOrder($w, 1);
        journeyCardPaid($order);

        expect(stateOf($order->order_id))->toBe('awaiting_approval')->and(journeySteps($order->order_id))->toBe(['1:client_admin:pending']);
    });

    it('engine: a person-pays version stored with over_allocation_only is past the allowance and goes to Southern Uniforms', function () {
        $version = (new ContractVersion)->forceFill(['snapshot' => ['windows' => [], 'parts' => [
            'payments' => [['type' => 'who_pays', 'key' => 'k', 'data' => ['payer_model' => 'person', 'card_extras_allowed' => true]]],
            'ordering' => [['type' => 'approval', 'key' => 'a', 'data' => ['mode' => 'over_allocation_only', 'over_allocation_approver' => 'client_admin', 'expiry_days' => 14]]],
        ]]]);

        expect(OrderRules::pastAllowance($version, [5]))->toBeTrue()
            ->and(OrderRules::overAllocationApprover($version))->toBe('su');
    });

    it('shares one meaning of past the allowance: any product line with no allowance group', function () {
        $version = (new ContractVersion)->forceFill(['snapshot' => ['windows' => [], 'parts' => [
            'payments' => [['type' => 'who_pays', 'key' => 'k', 'data' => ['payer_model' => 'employer', 'card_extras_allowed' => false]]],
        ]]]);

        expect(OrderRules::pastAllowance($version, [3, 3]))->toBeFalse()
            ->and(OrderRules::pastAllowance($version, [3, null]))->toBeTrue()
            ->and(OrderRules::pastAllowance($version, []))->toBeFalse();
    });
});

describe('a card-paid order', function () {
    it('opens a payment intent for the card total, becomes paid on the Stripe webhook and goes on as configured', function (string $mode, string $state) {
        $w = shopWorld(approvals: ['mode' => $mode], legacy: $mode !== 'none');
        $order = journeyOrder($w, 3); // 2 covered, 1 Polo ($11.00) by card

        $calls = $this->stripe->callsTo('POST', '/v1/payment_intents');
        expect($order->state)->toBe(OrderState::AwaitingPayment)->and($order->card_total_cents)->toBe(1100)
            ->and($calls)->toHaveCount(1)->and($calls[0]['params'])->toMatchArray(['amount' => 1100, 'currency' => 'aud'])
            ->and($calls[0]['params']['metadata'])->toBe(['order_id' => (string) $order->order_id, 'contract_id' => (string) $order->contract_id]);

        journeyCardPaid($order);
        journeyCardPaid($order, 'evt_journey_again'); // Stripe sends events more than once

        $payment = Transaction::query()->withoutGlobalScopes()->sole();
        expect(stateOf($order->order_id))->toBe($state)
            ->and(orderOf($order->order_id)->card_paid_at)->not->toBeNull()
            ->and([$payment->type, $payment->amount->value, $payment->reference])->toBe(['capture', 1100, $order->payment_intent_id]);
    })->with([
        'no approval: approved' => ['none', 'approved'],
        'Southern Uniforms approval: waits for it' => ['su', 'awaiting_approval'],
    ]);

    it('does not move an order whose payment is for the wrong amount', function () {
        $w = shopWorld(approvals: ['mode' => 'none']);
        $order = journeyOrder($w, 3);
        [$body, $headers] = signedStripeEvent('payment_intent.succeeded', [
            'id' => $order->payment_intent_id, 'object' => 'payment_intent', 'amount' => 1, 'amount_received' => 1, 'currency' => 'aud', 'status' => 'succeeded',
            'metadata' => ['order_id' => (string) $order->order_id, 'contract_id' => (string) $order->contract_id],
        ]);
        $this->call('POST', '/stripe/webhook', [], [], [], ['HTTP_STRIPE_SIGNATURE' => $headers['Stripe-Signature'], 'CONTENT_TYPE' => 'application/json'], $body)->assertOk();

        expect(stateOf($order->order_id))->toBe('awaiting_payment');
    });
});

describe('a client admin approves', function () {
    it('approves from the approvals page, and the order moves on', function () {
        $w = shopWorld(approvals: ['mode' => 'client_admin'], legacy: true);
        $order = journeyOrder($w, 2);
        $record = orderOf($order->order_id);

        expect(journeySteps($order->order_id))->toBe(['1:client_admin:pending']);

        // The person who ordered cannot approve it, and nor can staff on the client step.
        actAs($w['eastUser']);
        expect(fn () => app(OrderApprovals::class)->approve($order->order_id, $w['eastUser']))->toThrow(OrderRefused::class, 'Nobody approves their own order');
        $staff = signedIn(staffWith(['Approve:Order']));
        expect(fn () => app(OrderApprovals::class)->approve($order->order_id, $staff))->toThrow(AuthorizationException::class)
            ->and(stateOf($order->order_id))->toBe('awaiting_approval');

        actAs($w['owner']);
        Livewire::test(OrderApprovalsInbox::class)->callTableAction('approve', $record, data: ['note' => 'Go ahead'])->assertNotified('Order approved');

        expect(stateOf($order->order_id))->toBe('approved')
            ->and(journeySteps($order->order_id))->toBe(['1:client_admin:approved'])
            ->and(OrderApproval::query()->where('order_id', $order->order_id)->sole()->decided_by_membership_id)->toBe($w['owner']->id);
    });

    it('needs the client admin first and Southern Uniforms second when the mode is both', function () {
        $w = shopWorld(approvals: ['mode' => 'both'], legacy: true);
        $order = journeyOrder($w, 2);

        actAs($w['owner']);
        Livewire::test(OrderApprovalsInbox::class)->callTableAction('approve', orderOf($order->order_id))->assertNotified('Order approved');

        expect(stateOf($order->order_id))->toBe('awaiting_approval')->and(journeySteps($order->order_id))->toBe(['1:client_admin:approved', '2:su:pending']);

        $staff = signedIn(staffWith(['Approve:Order']));
        app(OrderApprovals::class)->approve($order->order_id, $staff);

        expect(stateOf($order->order_id))->toBe('approved')->and(journeySteps($order->order_id))->toBe(['1:client_admin:approved', '2:su:approved']);
    });

    it('lets a client admin approve an order that went past the allowance in an over-allowance contract', function () {
        $w = shopWorld(approvals: ['mode' => 'over_allocation_only', 'over_allocation_approver' => 'client_admin'], legacy: true);
        $order = journeyOrder($w, 3);
        journeyCardPaid($order);

        actAs($w['owner']);
        Livewire::test(OrderApprovalsInbox::class)->callTableAction('approve', orderOf($order->order_id))->assertNotified('Order approved');

        expect(stateOf($order->order_id))->toBe('approved');
    });
});

describe('what the builder and the engine refuse', function () {
    beforeEach(function () {
        $this->contract = Contract::factory()->create(['status' => ContractStatus::Draft]);
        app(ContractContext::class)->set($this->contract);
        $this->by = builderStaff();
        $this->saveAll = fn (array $overrides = []) => completeContract($this->by, $overrides);
        $this->publish = function () {
            ensurePublishable(); // the first publish needs a product and a main admin (G2)

            return asStaff($this->by, fn () => app(ContractPublisher::class)->publish(
                now('Australia/Sydney')->toDateString(), AllowanceMode::NextReset, $this->by, app(ContractParts::class)->stateToken(),
            ));
        };
    });

    it('refuses to publish a contract without an approval block', function () {
        ($this->saveAll)(['ordering' => [['type' => 'who_can_order', 'data' => ['who_orders' => 'both', 'order_edit_hours' => 24]]]]);

        expect(app(ContractPublisher::class)->missing())->toHaveKey('ordering')
            ->and($this->publish)->toThrow(ContractRulesRefused::class)
            ->and(ContractVersion::query()->count())->toBe(0);
    });

    it('refuses the manager approver and every unknown approval or payer value in the builder', function () {
        $ordering = fn (array $approval) => [['type' => 'who_can_order', 'data' => ['who_orders' => 'both', 'order_edit_hours' => 24]], ['type' => 'approval', 'data' => $approval]];

        foreach ([
            ['mode' => 'manager', 'expiry_days' => 14],
            ['mode' => 'over_allocation_only', 'over_allocation_approver' => 'manager', 'expiry_days' => 14],
            ['approver' => 'manager', 'expiry_days' => 14],
            ['mode' => 'whenever', 'expiry_days' => 14],
        ] as $bad) {
            expect(fn () => saveBuilderPart('ordering', $ordering($bad), $this->by))->toThrow(ValidationException::class);
        }

        expect(fn () => saveBuilderPart('payments', [['type' => 'who_pays', 'data' => ['payer_model' => 'everyone', 'card_extras_allowed' => true]]], $this->by))->toThrow(ValidationException::class)
            ->and(fn () => saveBuilderPart('payments', [['type' => 'who_pays', 'data' => ['card_extras' => true, 'employer_pays_all' => true]]], $this->by))->toThrow(ValidationException::class);
    });

    it('refuses to publish when a stored block holds a value the builder would not accept', function (string $part, string $type, array $data) {
        ($this->saveAll)();
        $blocks = DB::table('contract_parts')->where('part', $part)->value('blocks');
        $blocks = array_map(fn (array $block): array => $block['type'] === $type ? [...$block, 'data' => $data] : $block, json_decode($blocks, true));
        DB::table('contract_parts')->where('part', $part)->update(['blocks' => json_encode($blocks)]);

        expect($this->publish)->toThrow(ContractRulesRefused::class)->and(ContractVersion::query()->count())->toBe(0);
    })->with([
        'an unknown payer model' => ['payments', 'who_pays', ['payer_model' => 'everyone', 'card_extras_allowed' => true]],
        'the manager approver' => ['ordering', 'approval', ['mode' => 'manager', 'expiry_days' => 14]],
    ]);

    it('refuses to publish a person-pays contract with the over-allowance approval mode', function () {
        ($this->saveAll)([
            'payments' => [['type' => 'who_pays', 'data' => ['payer_model' => 'person', 'card_extras_allowed' => true]]],
            'ordering' => [['type' => 'who_can_order', 'data' => ['who_orders' => 'both', 'order_edit_hours' => 24]], ['type' => 'approval', 'data' => ['mode' => 'over_allocation_only', 'over_allocation_approver' => 'su', 'expiry_days' => 14]]],
        ]);

        expect($this->publish)->toThrow(ContractRulesRefused::class, 'The main admin approves first, then Southern Uniforms')
            ->and(ContractVersion::query()->count())->toBe(0);
    });

    it('publishes a person-pays contract with no approval, and refuses one where a client admin approves (a person who pays needs none)', function () {
        $ordering = fn (string $mode) => [['type' => 'who_can_order', 'data' => ['who_orders' => 'both', 'order_edit_hours' => 24]], ['type' => 'approval', 'data' => ['mode' => $mode, 'expiry_days' => 14]]];
        $pays = [['type' => 'who_pays', 'data' => ['payer_model' => 'person', 'card_extras_allowed' => true]]];

        ($this->saveAll)(['payments' => $pays, 'ordering' => $ordering('client_admin')]);
        expect($this->publish)->toThrow(ContractRulesRefused::class, 'Approval: choose one of');

        ($this->saveAll)(['payments' => $pays, 'ordering' => $ordering('none')]);
        expect(($this->publish)()->number)->toBe(1);
    });

    it('publishes a complete contract with the builder defaults', function () {
        ($this->saveAll)();

        expect(($this->publish)()->number)->toBe(1);
    });

    it('denies in the engine: an unknown payer model or approval value is refused, and a missing who-pays block pays for nothing', function () {
        $version = fn (array $parts): ContractVersion => (new ContractVersion)->forceFill(['snapshot' => ['parts' => $parts, 'windows' => []]]);
        $payers = fn (array $data): ContractVersion => $version(['payments' => [['type' => 'who_pays', 'key' => 'k', 'data' => $data]]]);

        expect(fn () => OrderRules::whoPays($payers(['payer_model' => 'everyone', 'card_extras_allowed' => true])))->toThrow(ContractRulesRefused::class)
            ->and(fn () => OrderRules::whoPays($payers(['card_extras' => true, 'employer_pays_all' => true])))->toThrow(ContractRulesRefused::class)
            ->and(fn () => OrderRules::whoPays($payers(['payer_model' => 'allowance'])))->toThrow(ContractRulesRefused::class)
            ->and(fn () => OrderRules::whoPays($payers(['payer_model' => 'allowance', 'card_extras_allowed' => 'yes'])))->toThrow(ContractRulesRefused::class)
            ->and(OrderRules::whoPays($version([])))->toBe(['card_extras' => false, 'employer_pays_all' => false, 'person_pays_all' => false])
            ->and(OrderRules::whoPays($payers(['payer_model' => 'allowance', 'card_extras_allowed' => true])))->toBe(['card_extras' => true, 'employer_pays_all' => false, 'person_pays_all' => false])
            ->and(OrderRules::whoPays($payers(['payer_model' => 'employer', 'card_extras_allowed' => true])))->toBe(['card_extras' => false, 'employer_pays_all' => true, 'person_pays_all' => false])
            ->and(OrderRules::whoPays($payers(['payer_model' => 'person', 'card_extras_allowed' => false])))->toBe(['card_extras' => true, 'employer_pays_all' => false, 'person_pays_all' => true]);
    });

    it('does not plan an order under a version with an unknown payer model', function () {
        $w = shopWorld();
        $version = (new ContractVersion)->forceFill(['snapshot' => ['parts' => ['payments' => [['type' => 'who_pays', 'key' => 'k', 'data' => ['payer_model' => 'everyone', 'card_extras_allowed' => true]]]], 'windows' => []]]);

        expect(fn () => app(PayerSplit::class)->plan($w['eastUser'], [new PricedItem($w['topsProduct'], 'Polo shirt', 1, 1100, 100, $w['tops']->id)], $version))->toThrow(ContractRulesRefused::class);
    });
});

it('makes the publishing helper refuse a part that lacks a required block, unless it is told to add defaults', function () {
    shopWorld(publish: false);
    $parts = [...contractParts(), 'ordering' => [['type' => 'approval', 'data' => ['mode' => 'none', 'expiry_days' => 14]]]];

    expect(fn () => publishContractVersion($parts))->toThrow(InvalidArgumentException::class, 'who_can_order')
        ->and(publishContractVersion($parts, withDefaults: true)->number)->toBe(1);
});
