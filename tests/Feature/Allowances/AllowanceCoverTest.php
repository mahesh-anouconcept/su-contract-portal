<?php

use App\Allowances\AllowanceRefused;
use App\Allowances\AllowanceRequests;
use App\Allowances\AllowanceRules;
use App\Allowances\Allowances;
use App\Models\AllowanceEntry;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Tests\Support\StubOrderLines;

/*
 * "I paid, then got more allowance" (owner decisions, 10 December 2026): scenarios 1 to 9.
 * Refunding the card (14) and the invoice adjustment line (15) are later tasks: here the cover
 * writes its entries and hands the refund request to OrderLines::coverUnits() in one transaction.
 */

beforeEach(function () {
    useStubOrderLines();
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00', 'Australia/Sydney'));
    $this->w = clientWorld();
    $this->product = contractProduct();
    $this->tops = allowanceGroup('Tops', [$this->product], [['kind' => 'replacement', 'quantity' => 1]]);
    $this->person = $this->w['eastUser'];
    $this->allowances = app(Allowances::class);
    $this->allowances->start($this->person);
    // They used their one funded top, then paid by card for three more.
    $this->allowances->reserve($this->person, $this->tops->id, 1, StubOrderLines::line($this->w['contract']->id, $this->person->id, $this->product, 1, ['shipped' => 1]));
    $this->paid = fn (array $attributes = []) => StubOrderLines::line($this->w['contract']->id, $this->person->id, $this->product, 3,
        ['employer_funded' => false, 'paid_by_card' => true, ...$attributes]);
    $this->staff = signedIn(staffWith(['Adjust:Allowance']));
    $this->give = fn (int $quantity) => $this->allowances->adjust($this->person, $this->tops->id, $quantity, 'Extra top approved', 'Client HR', null, $this->staff);
});

it('1: covers a paid line before it ships, on request', function () {
    $line = ($this->paid)();
    ($this->give)(1);
    $covered = $this->allowances->cover($line, 1, 'Approved by Jo Bloggs (client HR) by phone', $this->staff);

    expect($covered)->toHaveCount(1)
        ->and($covered[0]->only(['type', 'quantity', 'unit_no', 'order_line_id', 'actor_staff_id']))->toBe(['type' => 'cover', 'quantity' => -1, 'unit_no' => 1, 'order_line_id' => $line, 'actor_staff_id' => $this->staff->id])
        ->and(figures($this->person, $this->tops))->toBe([0, 0, 2]);
});

it('2: covers a delivered line inside the window, with the client’s approved request, and writes one refund request', function () {
    $line = ($this->paid)(['shipped' => 3, 'delivered_on' => '2026-11-30']);
    $admin = allowanceAdmin($this->w);
    actAs($admin);
    $request = app(AllowanceRequests::class)->request($this->person, $this->tops->id, 1, 'Should have been funded', $line, $admin);
    signedIn($this->staff);
    app(AllowanceRequests::class)->approve($request, $this->staff);

    $this->allowances->cover($line, 1, '', $this->staff, $request->fresh());

    expect(StubOrderLines::$covered)->toHaveCount(1)
        ->and(StubOrderLines::$covered[0]['line'])->toBe($line)
        ->and(DB::table('lunar_order_lines')->where('id', $line)->value('employer_units'))->toBe(1) // 9: the employer pays for it
        ->and(AllowanceEntry::query()->where('type', 'cover')->sole()->adjustment_request_id)->toBe($request->id)
        ->and(figures($this->person, $this->tops))->toBe([0, 0, 2]);
});

it('covers no more units under one approved request than it granted; another call needs another approval', function () {
    $line = ($this->paid)(['shipped' => 3, 'delivered_on' => '2026-12-01']);
    ($this->give)(2);
    $admin = allowanceAdmin($this->w);
    actAs($admin);
    $request = app(AllowanceRequests::class)->request($this->person, $this->tops->id, 1, 'Should have been funded', $line, $admin);
    signedIn($this->staff);
    app(AllowanceRequests::class)->approve($request, $this->staff);

    expect(fn () => $this->allowances->cover($line, 2, '', $this->staff, $request))->toThrow(AllowanceRefused::class, 'approved 1 unit')
        ->and($this->allowances->cover($line, 1, '', $this->staff, $request))->toHaveCount(1);
    $before = allowanceData();

    expect(fn () => $this->allowances->cover($line, 1, '', $this->staff, $request))->toThrow(AllowanceRefused::class, 'approved 1 unit')
        ->and(allowanceData())->toBe($before)
        ->and($this->allowances->cover($line, 1, 'Second call: approved by Jo Bloggs', $this->staff))->toHaveCount(1);
});

it('3: refuses outside the cover window, and the extra allowance still counts for future orders', function () {
    $line = ($this->paid)(['shipped' => 3, 'delivered_on' => '2026-10-10']); // 61 days ago
    ($this->give)(1);
    $before = allowanceData();

    expect(fn () => $this->allowances->cover($line, 1, 'Approved by Jo Bloggs', $this->staff))->toThrow(AllowanceRefused::class, 'more than 60 days ago')
        ->and(allowanceData())->toBe($before)
        ->and(StubOrderLines::$covered)->toBe([])
        ->and(figures($this->person, $this->tops))->toBe([1, 0, 1]);
});

it('3: allows the last day of the window, in Sydney', function () {
    $line = ($this->paid)(['shipped' => 3, 'delivered_on' => '2026-10-11']); // exactly 60 days ago
    ($this->give)(1);

    expect($this->allowances->cover($line, 1, 'Approved by Jo Bloggs', $this->staff))->toHaveCount(1);
});

it('4: paid for 3 and given 1 more covers only 1', function () {
    $line = ($this->paid)(['shipped' => 3, 'delivered_on' => '2026-12-01']);
    ($this->give)(1);

    expect(fn () => $this->allowances->cover($line, 2, 'Approved by Jo Bloggs', $this->staff))->toThrow(AllowanceRefused::class, 'They have 1 available now')
        ->and($this->allowances->cover($line, 1, 'Approved by Jo Bloggs', $this->staff))->toHaveCount(1)
        ->and(DB::table('lunar_order_lines')->where('id', $line)->value('employer_units'))->toBe(1);
});

it('5: a second request for the same unit does nothing and says so', function () {
    $line = StubOrderLines::line($this->w['contract']->id, $this->person->id, $this->product, 1, ['employer_funded' => false, 'paid_by_card' => true]);
    ($this->give)(2);
    $this->allowances->cover($line, 1, 'Approved by Jo Bloggs', $this->staff);
    $before = allowanceData();

    expect(fn () => $this->allowances->cover($line, 1, 'Second phone call', $this->staff))->toThrow(AllowanceRefused::class, 'already covered or returned. Nothing was changed.')
        ->and(allowanceData())->toBe($before)
        ->and(StubOrderLines::$covered)->toHaveCount(1);
});

it('5: the database allows one cover per unit', function () {
    $line = ($this->paid)();
    ($this->give)(1);
    $cover = $this->allowances->cover($line, 1, 'Approved by Jo Bloggs', $this->staff)[0];
    $row = collect($cover->getAttributes())->except(['id'])->all();

    expect(fn () => DB::transaction(fn () => DB::table('allowance_entries')->insert($row)))->toThrow(UniqueConstraintViolationException::class);
});

it('6: refuses while the extra allowance is only for a future period', function () {
    $line = ($this->paid)(['shipped' => 3, 'delivered_on' => '2026-12-01']);

    expect(fn () => $this->allowances->cover($line, 1, 'Approved by Jo Bloggs', $this->staff))->toThrow(AllowanceRefused::class, 'They have 0 available now');
});

it('7: a returned paid item can’t be covered; a covered item that comes back gives the unit back, not money', function () {
    $returned = StubOrderLines::line($this->w['contract']->id, $this->person->id, $this->product, 1, ['employer_funded' => false, 'paid_by_card' => true, 'shipped' => 1, 'returned' => 1]);
    ($this->give)(1);

    expect(fn () => $this->allowances->cover($returned, 1, 'Approved by Jo Bloggs', $this->staff))->toThrow(AllowanceRefused::class, 'already covered or returned');

    $line = ($this->paid)(['shipped' => 3, 'delivered_on' => '2026-12-01']);
    $this->allowances->cover($line, 1, 'Approved by Jo Bloggs', $this->staff);
    $this->allowances->returnUnit($line);

    expect(figures($this->person, $this->tops))->toBe([1, 0, 1])
        ->and(StubOrderLines::$covered)->toHaveCount(1);
});

it('8: if the refund request can’t be written, nothing is covered', function () {
    $line = ($this->paid)();
    ($this->give)(1);
    StubOrderLines::$failCover = true;
    $before = allowanceData();

    expect(fn () => $this->allowances->cover($line, 1, 'Approved by Jo Bloggs', $this->staff))->toThrow(RuntimeException::class)
        ->and(allowanceData())->toBe($before);
});

it('refuses without the client’s approval, with someone else’s request, or for an employer-funded line', function () {
    $line = ($this->paid)();
    $other = ($this->paid)();
    ($this->give)(2);
    $admin = allowanceAdmin($this->w);
    actAs($admin);
    $requestForOther = app(AllowanceRequests::class)->request($this->person, $this->tops->id, 1, 'For the other order', $other, $admin);
    $pending = app(AllowanceRequests::class)->request($this->person, $this->tops->id, 1, 'Not decided yet', $line, $admin);
    signedIn($this->staff);
    app(AllowanceRequests::class)->approve($requestForOther, $this->staff);
    $funded = StubOrderLines::line($this->w['contract']->id, $this->person->id, $this->product, 1);
    $before = allowanceData();

    expect(fn () => $this->allowances->cover($line, 1, ' ', $this->staff))->toThrow(AllowanceRefused::class, 'Record who at the client approved')
        ->and(fn () => $this->allowances->cover($line, 1, '', $this->staff, $requestForOther))->toThrow(AllowanceRefused::class, 'isn’t an approved request to cover this item')
        ->and(fn () => $this->allowances->cover($line, 1, '', $this->staff, $pending))->toThrow(AllowanceRefused::class, 'isn’t an approved request')
        ->and(fn () => $this->allowances->cover($funded, 1, 'Approved by Jo Bloggs', $this->staff))->toThrow(AllowanceRefused::class, 'paid for by card')
        ->and(fn () => $this->allowances->cover($line, 0, 'Approved by Jo Bloggs', $this->staff))->toThrow(AllowanceRefused::class, 'between 1 and 3')
        ->and(allowanceData())->toBe($before);
});

it('is for Southern Uniforms staff with Adjust:Allowance only', function () {
    $line = ($this->paid)();
    ($this->give)(1);
    $refused = [staffWith(['Update:Contract']), staffMember(mfa: false, roles: [roleWith(['Adjust:Allowance'])->name])];
    $before = allowanceData();

    foreach ($refused as $who) {
        signedIn($who);
        expect(fn () => $this->allowances->cover($line, 1, 'Approved by Jo Bloggs', $who))->toThrow(AuthorizationException::class);
    }

    expect(allowanceData())->toBe($before);
});

it('cannot cover another contract’s line', function () {
    $other = clientWorld();
    $theirProduct = inContract($other['contract'], fn () => contractProduct());
    $theirLine = StubOrderLines::line($other['contract']->id, $other['eastUser']->id, $theirProduct, 1, ['employer_funded' => false, 'paid_by_card' => true]);

    inContract($this->w['contract'], fn () => expect(fn () => $this->allowances->cover($theirLine, 1, 'Approved by Jo Bloggs', $this->staff))
        ->toThrow(ModelNotFoundException::class));
});

it('covers against the money limit too, one entry per unit at the unit price, and refuses when the money is short', function () {
    $money = moneyLimit(1500);
    $this->allowances->start($this->person); // opens the money account, which the first start came before
    ($this->give)(2);
    $line = ($this->paid)(['unit_cents' => 1100, 'gst_cents' => 100]);

    // $15.00 does not cover two units at $11.00: refused, and nothing changes (the items allowance is not spent either).
    $before = allowanceData();
    expect(fn () => $this->allowances->cover($line, 2, 'Approved by Jo Bloggs', $this->staff))->toThrow(AllowanceRefused::class, 'spending limit')
        ->and(allowanceData())->toBe($before)
        ->and(StubOrderLines::$covered)->toBe([]);

    $covered = $this->allowances->cover($line, 1, 'Approved by Jo Bloggs', $this->staff);

    expect($covered)->toHaveCount(2)
        ->and($covered->pluck('quantity')->sort()->values()->all())->toBe([-1100, -1])
        ->and(figures($this->person, $money)[0])->toBe(400)
        ->and(StubOrderLines::$covered)->toHaveCount(1)
        ->and(StubOrderLines::$covered[0]['entries'])->toHaveCount(1);
});

it('never covers more units than the line holds, even when the rules change so the first leg is another account', function () {
    $line = ($this->paid)(['unit_cents' => 1000]);
    ($this->give)(3);
    $this->allowances->cover($line, 1, 'Approved by Jo Bloggs (client HR) by phone', $this->staff);

    // The product leaves the items group and a money limit takes over: the first leg is now the money account.
    app(AllowanceRules::class)->saveGroup($this->tops, 'Tops', [], signedIn(staffWith(['Update:Contract'])));
    $money = moneyLimit(10000);
    $this->allowances->start($this->person);
    signedIn($this->staff);

    expect(fn () => $this->allowances->cover($line, 3, 'Approved by Jo Bloggs (client HR) by phone', $this->staff))->toThrow(AllowanceRefused::class, 'between 1 and 2')
        ->and($this->allowances->cover($line, 2, 'Approved by Jo Bloggs (client HR) by phone', $this->staff))->not->toBeEmpty()
        ->and(fn () => $this->allowances->cover($line, 1, 'Approved by Jo Bloggs (client HR) by phone', $this->staff))->toThrow(AllowanceRefused::class, 'already covered')
        ->and(AllowanceEntry::query()->where('order_line_id', $line)->where('type', 'cover')->distinct()->count('unit_no'))->toBe(3);
});
