<?php

use App\Allowances\Allowances;
use App\Auth\ClientAccess;
use App\Auth\ClientAccessRefused;
use App\Auth\ClientInvitations;
use App\Auth\ClientPermissions as P;
use App\Auth\Recipients;
use App\Filament\Client\Pages\BulkOrder;
use App\Filament\Client\Pages\TeamOrders;
use App\Lunar\Cart\ContractCart;
use App\Lunar\Models\Cart;
use App\Models\Membership;
use App\Models\OrderDetail;
use App\Orders\BulkOrders;
use App\Orders\OrderApprovals;
use App\Orders\OrderRefused;
use App\Support\ContractContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Str;
use Livewire\Livewire;

beforeEach(function () {
    $this->w = shopWorld(approvals: ['mode' => 'client_admin'], legacy: true);
    giveAddress($this->w['west'], subAgent: true);
    giveAddress($this->w['east'], subAgent: true);
    grantClientPermissions($this->w['branchAdminRole'], [P::ORDER_FOR_OTHERS, P::VIEW_ORDERS]);
    usePanel('portal');
    $this->eastTwo = clientMember($this->w['east'], $this->w['userRole']);
    app(Allowances::class)->start($this->eastTwo);
    $this->rows = fn (array $wearers, int $variant, int $quantity = 1): array => array_map(fn (Membership $wearer): array => [
        'wearer_id' => $wearer->id, 'items' => [['variant_id' => $variant, 'quantity' => $quantity]],
    ], $wearers);
    $this->batch = (string) Str::uuid();
});

describe('placing a bulk order', function () {
    it('places one order per person, each with their own allowance and their own approval', function () {
        actAs($this->w['eastAdmin']);

        $results = app(BulkOrders::class)->place(($this->rows)([$this->w['eastUser'], $this->eastTwo], $this->w['tops']->id, 2), [], $this->batch);

        expect(collect($results)->pluck('ok')->all())->toBe([true, true])
            ->and(OrderDetail::query()->count())->toBe(2)
            ->and(OrderDetail::query()->pluck('wearer_membership_id')->sort()->values()->all())->toBe(collect([$this->w['eastUser']->id, $this->eastTwo->id])->sort()->values()->all())
            ->and(OrderDetail::query()->pluck('buyer_membership_id')->unique()->all())->toBe([$this->w['eastAdmin']->id]);

        foreach ([$this->w['eastUser'], $this->eastTwo] as $wearer) {
            $order = OrderDetail::query()->where('wearer_membership_id', $wearer->id)->sole();
            // each person's own allowance covers their 2 (a shared one would leave the second person paying by card)
            expect([$order->employer_total_cents, $order->card_total_cents])->toBe([2200, 0])
                ->and(balanceOf($wearer, $this->w['group'])->reserved)->toBe(2)
                ->and(DB::table('order_approvals')->where('order_id', $order->order_id)->count())->toBe(1);
        }

        expect(Cart::query()->whereNull('completed_at')->count())->toBe(0);
    });

    it('lets one person fail without stopping the others, and says which', function () {
        actAs($this->w['owner']); // sees every branch; West has no delivery address of its own to send to? it does, so remove it
        DB::table('accounts')->where('id', $this->w['west']->id)->update(['address_line_one' => null, 'address_suburb' => null, 'address_state' => null, 'address_postcode' => null, 'address_recipient' => null]);

        $results = app(BulkOrders::class)->place(($this->rows)([$this->w['westUser'], $this->w['eastUser']], $this->w['tops']->id, 1), [], $this->batch);

        expect($results[0]['ok'])->toBeFalse()->and($results[0]['message'])->toContain('address')
            ->and($results[1]['ok'])->toBeTrue()
            ->and(OrderDetail::query()->count())->toBe(1)
            ->and(Cart::query()->whereNull('completed_at')->get()->sum(fn ($cart) => $cart->lines->count()))->toBe(0)
            ->and(balanceOf($this->w['westUser'], $this->w['group'])->reserved)->toBe(0);
    });

    it('places nothing twice when the same page is submitted again', function () {
        actAs($this->w['eastAdmin']);
        $rows = ($this->rows)([$this->w['eastUser']], $this->w['tops']->id);

        app(BulkOrders::class)->place($rows, [], $this->batch);
        $again = app(BulkOrders::class)->place($rows, [], $this->batch);

        expect($again[0]['message'])->toBe('Already placed')->and(OrderDetail::query()->count())->toBe(1)
            ->and(balanceOf($this->w['eastUser'], $this->w['group'])->reserved)->toBe(1);
    });
});

describe('a shared cart under a bulk order', function () {
    it('refuses a line that lands in the cart between two people, and never puts it on the wrong person', function () {
        actAs($this->w['eastAdmin']);
        $fired = false;
        Event::listen('eloquent.updated: '.Cart::class, function (Cart $cart) use (&$fired): void {
            if (! $fired && $cart->completed_at !== null) {
                $fired = true;
                app(ContractCart::class)->add($this->w['cap']->id, 5); // another tab, after person one
            }
        });

        $results = app(BulkOrders::class)->place(($this->rows)([$this->w['eastUser'], $this->eastTwo], $this->w['tops']->id), [], $this->batch);

        expect($results[0]['ok'])->toBeTrue()->and($results[1]['ok'])->toBeFalse()
            ->and(OrderDetail::query()->count())->toBe(1)
            ->and(OrderDetail::query()->sole()->wearer_membership_id)->toBe($this->w['eastUser']->id)
            ->and(balanceOf($this->eastTwo, $this->w['group'])->reserved)->toBe(0);

        $open = Cart::query()->whereNull('completed_at')->get();
        expect($open)->toHaveCount(1)->and($open->first()->lines->pluck('quantity')->all())->toBe([5]); // the stray line is untouched
    });

    it('reports an unexpected failure for one person and still places the others', function () {
        Exceptions::fake();
        actAs($this->w['eastAdmin']);
        $thrown = false;
        Event::listen('eloquent.created: '.OrderDetail::class, function () use (&$thrown): void {
            if (! $thrown) {
                $thrown = true;

                throw new RuntimeException('boom');
            }
        });

        $results = app(BulkOrders::class)->place(($this->rows)([$this->w['eastUser'], $this->eastTwo], $this->w['tops']->id), [], $this->batch);

        expect($results[0]['ok'])->toBeFalse()->and($results[0]['message'])->not->toContain('boom')
            ->and($results[1]['ok'])->toBeTrue()
            ->and(OrderDetail::query()->count())->toBe(1)
            ->and(OrderDetail::query()->sole()->wearer_membership_id)->toBe($this->eastTwo->id)
            ->and(Cart::query()->whereNull('completed_at')->get()->sum(fn ($cart) => $cart->lines->count()))->toBe(0)
            ->and(balanceOf($this->w['eastUser'], $this->w['group'])->reserved)->toBe(0);
        Exceptions::assertReported(RuntimeException::class);
    });
});

describe('paying for a bulk order', function () {
    it('says a card order is waiting for payment and links to it', function () {
        actAs($this->w['eastAdmin']);

        $rows = [['wearer_id' => $this->w['eastUser']->id, 'items' => [['variant_id' => $this->w['tops']->id, 'quantity' => 5]]]];
        $results = app(BulkOrders::class)->place($rows, [], $this->batch);

        expect($results[0]['needs_payment'])->toBeTrue()->and($results[0]['message'])->toBe('Placed – waiting for your card payment');
        Livewire::test(BulkOrder::class)->fillForm(['rows' => $rows])->call('place')->assertSee('waiting for your card payment')->assertSee('Pay now');
    });
});

describe('payment during a bulk order', function () {
    it('still places every order when Stripe is down, and opens payment after the commit', function () {
        Exceptions::fake();
        $stripe = fakeStripe();
        $stripe->failTimes['POST /v1/payment_intents'] = 10;
        actAs($this->w['eastAdmin']);

        $results = app(BulkOrders::class)->place(($this->rows)([$this->w['eastUser'], $this->eastTwo], $this->w['tops']->id, 5), [], $this->batch);

        expect(collect($results)->pluck('ok')->all())->toBe([true, true])
            ->and(OrderDetail::query()->count())->toBe(2);
        expect($stripe->callsTo('POST', '/v1/payment_intents'))->not->toBeEmpty();
    });

    it('keeps the payment link when the same page is submitted again', function () {
        actAs($this->w['eastAdmin']);
        $rows = ($this->rows)([$this->w['eastUser']], $this->w['tops']->id, 5);

        app(BulkOrders::class)->place($rows, [], $this->batch);
        $again = app(BulkOrders::class)->place($rows, [], $this->batch);

        expect($again[0]['message'])->toBe('Already placed')->and($again[0]['needs_payment'])->toBeTrue()
            ->and(OrderDetail::query()->count())->toBe(1);
    });
});

describe('what a bulk order refuses', function () {
    it('refuses people the buyer may not see: a peer branch, a higher level, themselves’ superior, another contract', function () {
        $theirs = shopWorld();
        app(ContractContext::class)->set($this->w['contract']);
        actAs($this->w['eastAdmin']);
        $before = checkoutData();

        foreach ([$this->w['westUser'], $this->w['westAdmin'], $this->w['owner'], $this->w['eastAdmin']] as $off) {
            expect(fn () => app(BulkOrders::class)->place(($this->rows)([$off], $this->w['tops']->id), [], $this->batch))->toThrow(AuthorizationException::class);
        }

        expect(fn () => app(BulkOrders::class)->place([['wearer_id' => $theirs['eastUser']->id, 'items' => [['variant_id' => $this->w['tops']->id, 'quantity' => 1]]]], [], $this->batch))
            ->toThrow(AuthorizationException::class);
        expect(checkoutData())->toBe($before);
    });

    it('refuses people without “Order for other people”, and refuses a crafted page call', function () {
        actAs($this->w['eastUser']);
        expect(fn () => app(BulkOrders::class)->place(($this->rows)([$this->eastTwo], $this->w['tops']->id), [], $this->batch))->toThrow(AuthorizationException::class);
        Livewire::test(BulkOrder::class)->assertForbidden();
    });

    it('refuses a duplicate person, a bad quantity, an empty list and a cart that already has items', function () {
        actAs($this->w['eastAdmin']);
        $one = ($this->rows)([$this->w['eastUser']], $this->w['tops']->id);

        expect(fn () => app(BulkOrders::class)->place([...$one, ...$one], [], $this->batch))->toThrow(OrderRefused::class)
            ->and(fn () => app(BulkOrders::class)->place(($this->rows)([$this->w['eastUser']], $this->w['tops']->id, 100), [], $this->batch))->toThrow(OrderRefused::class)
            ->and(fn () => app(BulkOrders::class)->place([], [], $this->batch))->toThrow(OrderRefused::class)
            ->and(fn () => app(BulkOrders::class)->place($one, [], 'not-a-key'))->toThrow(OrderRefused::class);

        stockCart($this->w['eastAdmin'], $this->w['cap'], 1);
        expect(fn () => app(BulkOrders::class)->place($one, [], $this->batch))->toThrow(OrderRefused::class)
            ->and(OrderDetail::query()->count())->toBe(0);
    });

    it('never lets the buyer approve what they ordered for someone', function () {
        actAs($this->w['eastAdmin']);
        app(BulkOrders::class)->place(($this->rows)([$this->w['eastUser']], $this->w['tops']->id), [], $this->batch);
        $order = OrderDetail::query()->sole();

        expect(fn () => app(OrderApprovals::class)->approve($order->order_id, $this->w['eastAdmin']))->toThrow(OrderRefused::class);
    });
});

describe('the bulk order page', function () {
    it('places the orders from the form and shows the results', function () {
        actAs($this->w['eastAdmin']);

        Livewire::test(BulkOrder::class)
            ->fillForm(['rows' => [
                ['wearer_id' => $this->w['eastUser']->id, 'items' => [['variant_id' => $this->w['tops']->id, 'quantity' => 1]]],
                ['wearer_id' => $this->eastTwo->id, 'items' => [['variant_id' => $this->w['cap']->id, 'quantity' => 2]]],
            ]])
            ->call('place')->assertHasNoFormErrors()
            ->assertSee('Results')->assertSee('Order placed');

        expect(OrderDetail::query()->count())->toBe(2);
    });

    it('rejects a person or item that is not on offer in the form itself', function () {
        actAs($this->w['eastAdmin']);

        Livewire::test(BulkOrder::class)
            ->fillForm(['rows' => [['wearer_id' => $this->w['westUser']->id, 'items' => [['variant_id' => $this->w['tops']->id, 'quantity' => 1]]]]])
            ->call('place')->assertHasFormErrors();

        expect(OrderDetail::query()->count())->toBe(0);
    });
});

describe('recipients who never sign in', function () {
    it('adds a recipient under a sub-agent, who gets their own allowance and can be ordered for', function () {
        actAs($this->w['eastAdmin']);
        $recipient = app(Recipients::class)->add('  Pat   Customer ', $this->w['east']->id, $this->w['eastAdmin']);

        expect($recipient->is_recipient)->toBeTrue()->and($recipient->user->name)->toBe('Pat Customer')
            ->and($recipient->user->activated_at)->toBeNull()->and($recipient->user->email)->toEndWith('@recipients.invalid')
            ->and($recipient->role->name)->toBe('User')
            ->and(balanceOf($recipient, $this->w['group'])->available)->toBe(2);

        $results = app(BulkOrders::class)->place(($this->rows)([$recipient], $this->w['tops']->id, 2), [], $this->batch);
        expect($results[0]['ok'])->toBeTrue()->and(balanceOf($recipient, $this->w['group'])->reserved)->toBe(2);
    });

    it('is added from the page, and refused to a sub-agent peer or outside any sub-agent', function () {
        actAs($this->w['eastAdmin']);
        Livewire::test(BulkOrder::class)->callAction('addRecipient', ['name' => 'Lee Wearer', 'account_id' => $this->w['east']->id])->assertNotified('Recipient added');
        expect(Membership::query()->where('is_recipient', true)->count())->toBe(1);

        // a peer sub-agent can't add under East, and can't see the recipient
        actAs($this->w['westAdmin']);
        expect(fn () => app(Recipients::class)->add('Sneak', $this->w['east']->id, $this->w['westAdmin']))->toThrow(ClientAccessRefused::class);
        $seen = app(ClientAccess::class)->visibleTo($this->w['westAdmin'])->pluck('id')->all();
        expect($seen)->not->toContain(Membership::query()->where('is_recipient', true)->value('id'));

        // under no sub-agent at all
        DB::table('accounts')->update(['is_sub_agent' => false]);
        actAs($this->w['eastAdmin']);
        expect(fn () => app(Recipients::class)->add('Nobody', $this->w['east']->id, $this->w['eastAdmin']))->toThrow(ClientAccessRefused::class);
        Livewire::test(BulkOrder::class)->assertActionHidden('addRecipient');
    });

    it('is refused to people without “Order for other people”, and for a bad name', function () {
        actAs($this->w['eastUser']);
        expect(fn () => app(Recipients::class)->add('Pat', $this->w['east']->id, $this->w['eastUser']))->toThrow(AuthorizationException::class);
        actAs($this->w['eastAdmin']);
        expect(fn () => app(Recipients::class)->add(' ', $this->w['east']->id, $this->w['eastAdmin']))->toThrow(ClientAccessRefused::class)
            ->and(Membership::query()->where('is_recipient', true)->count())->toBe(0);
    });

    it('never gets an invitation', function () {
        actAs($this->w['eastAdmin']);
        $recipient = app(Recipients::class)->add('Pat', $this->w['east']->id, $this->w['eastAdmin']);

        expect(fn () => app(ClientInvitations::class)->resend($recipient, $this->w['eastAdmin']))->toThrow(ClientAccessRefused::class);
    });

    it('keeps a sub-agent’s recipients and their orders from a peer sub-agent, but not from the main admin', function () {
        grantClientPermissions($this->w['branchAdminRole'], [P::VIEW_ORDERS]);
        actAs($this->w['eastAdmin']);
        $recipient = app(Recipients::class)->add('Pat', $this->w['east']->id, $this->w['eastAdmin']);
        app(BulkOrders::class)->place(($this->rows)([$recipient], $this->w['tops']->id), [], $this->batch);
        $order = OrderDetail::query()->sole();

        actAs($this->w['westAdmin']);
        Livewire::test(TeamOrders::class)->assertCanNotSeeTableRecords([$order]);
        assertTableActionRefused(TeamOrders::class, 'view', $order);

        actAs($this->w['eastAdmin']);
        Livewire::test(TeamOrders::class)->assertCanSeeTableRecords([$order]);
        actAs($this->w['owner']);
        Livewire::test(TeamOrders::class)->assertCanSeeTableRecords([$order]);
    });
});
