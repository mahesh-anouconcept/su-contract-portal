<?php

use App\Audit\ActivityLog;
use App\Auth\ActingOnBehalf;
use App\Exceptions\ActingRefused;
use App\Lunar\Cart\ContractCart;
use App\Models\Audit;
use App\Models\OrderDetail;
use App\Models\Scopes\ContractScope;
use App\Orders\Checkout;
use App\Orders\OrderRefused;
use App\Orders\StaffOrderPage;
use App\Support\ContractContext;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

/*
 * Redesign R7, the real path: staff act for a person and place an order through the real cart and
 * checkout. The order is the person's, the audit names the staff member, card payment is refused.
 */

beforeEach(function () {
    Notification::fake();
    $this->w = shopWorld(approvals: ['mode' => 'none']);
    $this->staff = superAdmin(['first_name' => 'Priya', 'last_name' => 'Nair']);
    test()->withSession([]);
    signedIn($this->staff);
    app(ContractContext::class)->set($this->w['contract']);
});

it('places an allowance-covered order for the person through the real checkout, with the staff member on the audit and the timeline', function () {
    $w = $this->w;
    $session = startActing($this->staff, $w['eastUser']);
    Auth::shouldUse('web');
    app(ContractCart::class)->add($w['tops']->id, 1);

    $order = app(Checkout::class)->place($w['eastUser']->id, 'branch:'.$w['eastUser']->account_id, [], (string) Str::uuid());

    $created = Audit::withoutGlobalScope(ContractScope::class)->where('auditable_type', (new OrderDetail)->getMorphClass())->where('auditable_id', $order->getKey())->where('event', 'created')->firstOrFail();
    expect($order->buyer_membership_id)->toBe($w['eastUser']->id)
        ->and($created->acting_staff_id)->toBe($this->staff->id)
        ->and($created->user_id)->toBe($w['eastUser']->user_id);

    app(ActingOnBehalf::class)->end($session, 'staff_ended');
    Auth::shouldUse('staff');
    app(ContractContext::class)->clear();
    $page = inContract($w['contract'], fn () => app(StaffOrderPage::class)->for(OrderDetail::query()->where('order_id', $order->order_id)->firstOrFail(), $this->staff));

    expect(collect($page['timeline'])->pluck('text')->implode(' | '))->toContain('Placed by Southern Uniforms staff (Priya Nair) on behalf of the person');
});

it('refuses a card payment while acting: nothing is ordered, and the same order is fine when the person acts for themselves', function () {
    $w = $this->w;
    startActing($this->staff, $w['eastUser']);
    Auth::shouldUse('web');
    app(ContractCart::class)->add($w['tops']->id, 5); // over the allowance of 2: the rest would be paid by card
    $before = checkoutData();

    expect(fn () => app(Checkout::class)->place($w['eastUser']->id, 'branch:'.$w['eastUser']->account_id, [], (string) Str::uuid()))
        ->toThrow(OrderRefused::class, 'Card payments are turned off');
    expect(checkoutData())->toBe($before);
});

it('allows the card order when the person signs in on their own', function () {
    $w = $this->w;
    stockCart($w['eastUser'], $w['tops'], 5);

    $order = app(Checkout::class)->place($w['eastUser']->id, 'branch:'.$w['eastUser']->account_id, [], (string) Str::uuid());

    expect($order->card_total_cents)->toBeGreaterThan(0);
});

it('shows the acting rows in the contract admin’s own activity, marked as staff acting for the person', function () {
    $w = $this->w;
    $session = startActing($this->staff, $w['eastUser']);
    Auth::shouldUse('web');
    app(ContractCart::class)->add($w['tops']->id, 1);
    app(Checkout::class)->place($w['eastUser']->id, 'branch:'.$w['eastUser']->account_id, [], (string) Str::uuid());
    app(ActingOnBehalf::class)->end($session, 'staff_ended');

    actAs($w['owner']);
    $rows = app(ActivityLog::class)->forClient($w['owner'])->get();
    $names = $rows->filter(fn (Audit $row) => $row->acting_staff_id !== null)->map(fn (Audit $row) => ActivityLog::actorName($row))->unique()->values()->all();

    expect($rows->pluck('event')->all())->toContain('acting_started')->toContain('acting_ended')
        ->and($names)->toContain($w['eastUser']->user->name.' (with Southern Uniforms staff acting for them)');
});

it('never leaks another contract’s person into a session: the membership id and the user id both refuse', function () {
    $w = $this->w;
    $other = shopWorld(approvals: ['mode' => 'none']);
    app(ContractContext::class)->set($w['contract']);
    $limited = limitedStaff([ActingOnBehalf::PERMISSION, 'ViewAny:Membership'], [$w['contract']]);
    test()->withSession([]);

    expect(fn () => startActing($limited, $other['eastUser']))->toThrow(ActingRefused::class)
        ->and(ActingOnBehalf::refusalFor($limited, $other['westUser']))->not->toBeNull();
});
