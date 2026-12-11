<?php

use App\Auth\ClientPermissions as P;
use App\Models\Contract;
use App\People\PersonalData;
use App\Returns\ReturnCompletion;
use App\Returns\ReturnRefused;
use App\Returns\ReturnRequests;
use App\Returns\ReturnRules;
use App\Support\ContractContext;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/*
 * Task 16B-1: asking for a return. Who may ask (both directions), the return window across Sydney daylight
 * saving, decorated items, units that can still be returned, repeats, and a request racing a shipment.
 */

beforeEach(function () {
    $this->w = returnWorld();
    $this->order = $this->w['orderId'];
    $this->card = $this->w['card'];
    $this->funded = $this->w['funded'];
});

function returnCount(): int
{
    return DB::table('order_returns')->count();
}

describe('who may ask (client)', function () {
    it('lets the buyer ask for a return of their own order, with an RMA number and an audit row', function () {
        $return = askReturn($this->w['eastUser'], $this->order, [$this->card => 2]);

        expect($return->rma)->toBe("RMA-{$this->order}-1")->and($return->status)->toBe('requested')
            ->and($return->requested_by_type)->toBe('client')->and($return->requested_by_id)->toBe($this->w['eastUser']->id)
            ->and($return->lines->sole()->quantity)->toBe(2)
            ->and(DB::table('audits')->where('event', 'return_requested')->count())->toBe(1);
    });

    it('refuses another person who is not the buyer, with nothing saved', function () {
        expect(fn () => askReturn($this->w['westUser'], $this->order, [$this->card => 1]))->toThrow(AuthorizationException::class)
            ->and(returnCount())->toBe(0);
    });

    it('refuses a client admin who sees the buyer but lacks orders.request-returns, and allows one who holds it', function () {
        expect(fn () => askReturn($this->w['eastAdmin'], $this->order, [$this->card => 1]))->toThrow(AuthorizationException::class)
            ->and(returnCount())->toBe(0);

        grantClientPermissions($this->w['branchAdminRole'], [P::REQUEST_RETURNS]);
        $return = askReturn($this->w['eastAdmin'], $this->order, [$this->card => 1]);

        expect($return->requested_by_id)->toBe($this->w['eastAdmin']->id);
    });

    it('refuses an admin with the permission for an order they cannot see (sideways), and a person with no permission above them', function () {
        grantClientPermissions($this->w['branchAdminRole'], [P::REQUEST_RETURNS]);

        expect(fn () => askReturn($this->w['westAdmin'], $this->order, [$this->card => 1]))->toThrow(AuthorizationException::class);

        expect(returnCount())->toBe(0);
    });

    it('refuses an admin whose contract ceiling no longer holds the permission', function () {
        grantClientPermissions($this->w['branchAdminRole'], [P::REQUEST_RETURNS]);
        setCeiling($this->w['contract'], array_values(array_diff(P::all(), [P::REQUEST_RETURNS])));

        expect(fn () => askReturn($this->w['eastAdmin'], $this->order, [$this->card => 1]))->toThrow(AuthorizationException::class);
    });

    it('refuses a buyer who has been deactivated, so a leaver’s return is staff only', function () {
        DB::table('contract_user')->where('id', $this->w['eastUser']->id)->update(['deactivated_at' => now()]);

        expect(fn () => askReturn($this->w['eastUser']->fresh(), $this->order, [$this->card => 1]))->toThrow(AuthorizationException::class);
    });

    it('refuses a client admin with the permission when the wearer has left, and an active buyer when the wearer has left; staff can still ask', function () {
        grantClientPermissions($this->w['branchAdminRole'], [P::REQUEST_RETURNS]);
        DB::table('order_details')->where('order_id', $this->order)->update(['wearer_membership_id' => $this->w['westUser']->id]);
        DB::table('contract_user')->where('id', $this->w['westUser']->id)->update(['deactivated_at' => now()]);

        expect(fn () => askReturn($this->w['eastAdmin'], $this->order, [$this->card => 1]))->toThrow(AuthorizationException::class)
            ->and(fn () => askReturn($this->w['eastUser']->fresh(), $this->order, [$this->card => 1]))->toThrow(AuthorizationException::class)
            ->and(returnCount())->toBe(0);

        expect(askReturn(returnStaff(), $this->order, [$this->card => 1])->requested_by_type)->toBe('staff');
    });

    it('refuses a client admin with the permission when the buyer has left, and staff can still ask', function () {
        grantClientPermissions($this->w['branchAdminRole'], [P::REQUEST_RETURNS]);
        markAsStaff($this->w['eastUser'], leaverStaff());
        app(ContractContext::class)->set($this->w['contract']);

        expect(fn () => askReturn($this->w['eastAdmin'], $this->order, [$this->card => 1]))->toThrow(AuthorizationException::class)
            ->and(returnCount())->toBe(0);

        expect(askReturn(returnStaff(), $this->order, [$this->card => 1])->requested_by_type)->toBe('staff');
    });

    it('lets the owner staff ask on the person’s behalf', function () {
        $staff = returnStaff();
        $return = askReturn($staff, $this->order, [$this->card => 1]);

        expect($return->requested_by_type)->toBe('staff')->and($return->requested_by_id)->toBe($staff->id);
    });
});

describe('who may ask (staff)', function () {
    it('refuses staff without Create:OrderReturn, and staff who hold only another return permission', function () {
        foreach ([[], ['ViewAny:OrderReturn'], ['Approve:OrderReturn', 'Receive:OrderReturn']] as $permissions) {
            $staff = signedIn(staffWith(['ViewAny:OrderDetail', ...$permissions]));

            expect(fn () => app(ReturnRequests::class)->request($this->order, $staff, 'change_of_mind', 'Wrong size', null, [$this->card => 1], ReturnRequests::newToken()))->toThrow(AuthorizationException::class);
        }

        expect(returnCount())->toBe(0);
    });

    it('gives limited staff a 404 for another contract’s order, and lets them ask in their own contract', function () {
        $other = limitedStaff(['Create:OrderReturn'], [Contract::factory()->create()]);
        signedIn($other);

        expect(fn () => app(ReturnRequests::class)->request($this->order, $other, 'change_of_mind', 'Wrong size', null, [$this->card => 1], ReturnRequests::newToken()))->toThrow(ModelNotFoundException::class);

        $mine = limitedStaff(['Create:OrderReturn'], [$this->w['contract']]);
        expect(askReturn($mine, $this->order, [$this->card => 1])->status)->toBe('requested');
    });

    it('refuses a staff member who is not the one signed in', function () {
        $staff = staffWith(['Create:OrderReturn']);
        signedIn(returnStaff());

        expect(fn () => app(ReturnRequests::class)->request($this->order, $staff, 'change_of_mind', 'Wrong size', null, [$this->card => 1], ReturnRequests::newToken()))->toThrow(ModelNotFoundException::class);
    });
});

describe('what can be returned', function () {
    it('refuses more units than shipped, units already in an open return, and a line of another order or a non-product line', function () {
        askReturn($this->w['eastUser'], $this->order, [$this->card => 2]);

        expect(fn () => askReturn($this->w['eastUser'], $this->order, [$this->card => 2]))->toThrow(ReturnRefused::class, 'Only 1 of')
            ->and(fn () => askReturn($this->w['eastUser'], $this->order, [$this->funded => 3]))->toThrow(ReturnRefused::class)
            ->and(fn () => askReturn($this->w['eastUser'], $this->order, [999_999 => 1]))->toThrow(ReturnRefused::class)
            ->and(fn () => askReturn($this->w['eastUser'], $this->order, []))->toThrow(ReturnRefused::class)
            ->and(returnCount())->toBe(1);

        askReturn($this->w['eastUser'], $this->order, [$this->card => 1]);
        expect(app(ReturnRules::class)->returnable($this->order))->toBe([$this->funded => 2]);
    });

    it('refuses a double click: the same form token requests once', function () {
        $token = ReturnRequests::newToken();
        askReturn($this->w['eastUser'], $this->order, [$this->card => 1], token: $token);

        expect(fn () => askReturn($this->w['eastUser'], $this->order, [$this->card => 1], token: $token))->toThrow(ReturnRefused::class, 'already been requested')
            ->and(returnCount())->toBe(1);
    });

    it('refuses a bad token, a bad kind, and a missing reason', function () {
        expect(fn () => askReturn($this->w['eastUser'], $this->order, [$this->card => 1], token: 'nope'))->toThrow(ReturnRefused::class)
            ->and(fn () => askReturn($this->w['eastUser'], $this->order, [$this->card => 1], kind: 'whim'))->toThrow(ReturnRefused::class)
            ->and(fn () => askReturn($this->w['eastUser'], $this->order, [$this->card => 1], reason: ' '))->toThrow(ReturnRefused::class)
            ->and(returnCount())->toBe(0);
    });

    it('refuses a reason that is not on the contract’s list for a change of mind, and accepts any listed reason in any case', function () {
        expect(fn () => askReturn($this->w['eastUser'], $this->order, [$this->card => 1], reason: 'Boredom'))->toThrow(ReturnRefused::class, 'listed');
        expect(askReturn($this->w['eastUser'], $this->order, [$this->card => 1], reason: 'wrong size')->status)->toBe('requested');
    });

    it('refuses items that have not shipped, then re-reads shipped when a shipment lands (a return racing a shipment)', function () {
        $w = returnWorld(delivered: false);
        forceState($w['orderId'], 'partially_shipped');
        DB::table('lunar_order_lines')->where('id', $w['card'])->update(['shipped' => 1]);

        expect(fn () => askReturn($w['eastUser'], $w['orderId'], [$w['card'] => 2]))->toThrow(ReturnRefused::class, 'Only 1 of');

        // The shipment lands: the very next request reads the new count under the order lock.
        DB::table('lunar_order_lines')->where('id', $w['card'])->update(['shipped' => 3]);
        expect(askReturn($w['eastUser'], $w['orderId'], [$w['card'] => 2])->lines->sole()->quantity)->toBe(2);
    });

    it('refuses an order that has not shipped at all', function () {
        $w = returnWorld(delivered: false);
        forceState($w['orderId'], 'approved');
        DB::table('lunar_order_lines')->where('order_id', $w['orderId'])->update(['shipped' => 0]);

        expect(fn () => askReturn($w['eastUser'], $w['orderId'], [$w['card'] => 1]))->toThrow(ReturnRefused::class, 'shipped');
    });

    it('is open before delivery for units that shipped', function () {
        $w = returnWorld(delivered: false);

        expect(askReturn($w['eastUser'], $w['orderId'], [$w['card'] => 1])->status)->toBe('requested');
    });
});

describe('the return window', function () {
    it('closes at the end of the Sydney day, return_days after delivery', function () {
        // Delivered 1 March 2027, 1pm Sydney; 30 days on is 31 March, end of day (AEDT, UTC+11).
        $this->travelTo(CarbonImmutable::parse('2027-03-31 23:59:00', 'Australia/Sydney'));
        expect(askReturn($this->w['eastUser'], $this->order, [$this->card => 1])->status)->toBe('requested');

        $this->travelTo(CarbonImmutable::parse('2027-04-01 00:00:01', 'Australia/Sydney'));
        expect(fn () => askReturn($this->w['eastUser'], $this->order, [$this->card => 1]))->toThrow(ReturnRefused::class, 'window')
            ->and(returnCount())->toBe(1);
    });

    it('does not move by an hour when daylight saving ends (4 April 2027) inside the window', function () {
        $w = returnWorld(deliveredAt: '2027-04-02 03:00:00', windows: ['return_days' => 3]); // 2 April, 2pm Sydney, still daylight time

        // 3 days on is 5 April, end of day in standard time (UTC+10): 5 April 13:59:59 UTC.
        $this->travelTo(CarbonImmutable::parse('2027-04-05 13:59:00', 'UTC'));
        expect(askReturn($w['eastUser'], $w['orderId'], [$w['card'] => 1])->status)->toBe('requested');

        $this->travelTo(CarbonImmutable::parse('2027-04-05 14:00:01', 'UTC'));
        expect(fn () => askReturn($w['eastUser'], $w['orderId'], [$w['card'] => 1]))->toThrow(ReturnRefused::class, 'window');
    });

    it('does not move by an hour when daylight saving starts (3 October 2027) inside the window', function () {
        $w = returnWorld(deliveredAt: '2027-10-01 03:00:00', windows: ['return_days' => 3]); // 1 October, 2pm Sydney, standard time

        // 4 October, end of day in daylight time (UTC+11): 4 October 12:59:59 UTC.
        $this->travelTo(CarbonImmutable::parse('2027-10-04 12:59:00', 'UTC'));
        expect(askReturn($w['eastUser'], $w['orderId'], [$w['card'] => 1])->status)->toBe('requested');

        $this->travelTo(CarbonImmutable::parse('2027-10-04 13:00:01', 'UTC'));
        expect(fn () => askReturn($w['eastUser'], $w['orderId'], [$w['card'] => 1]))->toThrow(ReturnRefused::class, 'window');
    });

    it('with return_days 0 takes no change of mind at all, and a faulty item from the client only on the delivery day', function () {
        $w = returnWorld(deliveredAt: '2027-03-01 02:00:00', windows: ['return_days' => 0]);
        $this->travelTo(CarbonImmutable::parse('2027-03-01 03:00:00', 'UTC'));

        expect(fn () => askReturn($w['eastUser'], $w['orderId'], [$w['card'] => 1]))->toThrow(ReturnRefused::class, 'does not accept')
            ->and(askReturn($w['eastUser'], $w['orderId'], [$w['card'] => 1], 'faulty', 'Faulty item')->kind)->toBe('faulty');
    });

    it('with return_days 0 refuses a client’s faulty request the next day, and lets staff take it with a note', function () {
        $w = returnWorld(deliveredAt: '2027-03-01 02:00:00', windows: ['return_days' => 0]); // 1 March, 1pm Sydney
        $this->travelTo(CarbonImmutable::parse('2027-03-02 00:00:01', 'Australia/Sydney'));

        expect(fn () => askReturn($w['eastUser'], $w['orderId'], [$w['card'] => 1], 'faulty', 'Faulty item'))->toThrow(ReturnRefused::class, 'Contact Southern Uniforms')
            ->and(fn () => askReturn($w['eastUser'], $w['orderId'], [$w['card'] => 1]))->toThrow(ReturnRefused::class, 'does not accept')
            ->and(returnCount())->toBe(0);

        $return = askReturn(returnStaff(), $w['orderId'], [$w['card'] => 1], 'faulty', 'Faulty item', 'Zip failed; supplier fault');
        expect($return->outside_window)->toBeTrue()->and(returnCount())->toBe(1);
    });

    it('lets only staff take a faulty item after the window, with a note and no cap, and refuses a change of mind', function () {
        $this->travelTo(CarbonImmutable::parse('2027-06-01 00:00:00', 'Australia/Sydney'));

        expect(fn () => askReturn($this->w['eastUser'], $this->order, [$this->card => 1], 'faulty', 'Faulty item'))->toThrow(ReturnRefused::class, 'Contact Southern Uniforms');

        $staff = returnStaff();
        expect(fn () => askReturn($staff, $this->order, [$this->card => 1], 'faulty', 'Faulty item'))->toThrow(ReturnRefused::class, 'needs a note')
            ->and(fn () => askReturn($staff, $this->order, [$this->card => 1], 'change_of_mind', 'Wrong size', 'Late'))->toThrow(ReturnRefused::class, 'window')
            ->and(returnCount())->toBe(0);

        $return = askReturn($staff, $this->order, [$this->card => 1], 'faulty', 'Faulty item', 'Seam failed after four months; supplier fault');
        expect($return->outside_window)->toBeTrue();
    });
});

describe('decorated items', function () {
    function decoratedWorld(bool $noChangeOfMind): array
    {
        $decoration = ['type' => 'decoration', 'data' => ['decorations' => [['name' => 'Logo', 'position' => 'left_chest', 'method' => 'embroidery']], 'applies' => [], 'lead_time_days' => 0, 'no_change_of_mind_returns' => $noChangeOfMind, 'employer_always_pays' => false]];
        $world = returnWorld(extraParts: ['products_prices' => [$decoration]]);
        $card = DB::table('lunar_order_lines')->where('id', $world['card'])->first();
        $world['decoration'] = addChargeLine($world['orderId'], 'decoration', 3, 500, 45);
        DB::table('lunar_order_lines')->where('id', $world['decoration'])->update(['payer' => 'employee', 'product_id' => $card->product_id, 'membership_id' => $card->membership_id]);

        return $world;
    }

    it('refuses a change-of-mind return of a decorated item when the contract says so, and accepts it when faulty', function () {
        $w = decoratedWorld(true);

        expect(fn () => askReturn($w['eastUser'], $w['orderId'], [$w['card'] => 1]))->toThrow(ReturnRefused::class, 'logo or decoration')
            ->and(askReturn($w['eastUser'], $w['orderId'], [$w['card'] => 1], 'faulty', 'Faulty item')->kind)->toBe('faulty');
    });

    it('accepts a change-of-mind return of a decorated item when the contract allows it, and an undecorated item is never affected', function () {
        $w = decoratedWorld(false);
        expect(askReturn($w['eastUser'], $w['orderId'], [$w['card'] => 1])->status)->toBe('requested');

        $w = decoratedWorld(true);
        expect(askReturn($w['eastUser'], $w['orderId'], [$w['funded'] => 1])->status)->toBe('requested');
    });
});

it('writes the order’s approvals, states and lines only through the services (the database refuses more returned than shipped)', function () {
    expect(dbRefuses(fn () => DB::table('lunar_order_lines')->where('id', $this->card)->update(['returned' => 4])))->toBeTrue();
    expect(dbRefuses(fn () => DB::table('lunar_order_lines')->where('id', $this->card)->update(['shipped' => 1, 'returned' => 2])))->toBeTrue();
    expect(dbRefuses(fn () => DB::table('lunar_order_lines')->where('id', $this->card)->update(['returned' => 3])))->toBeFalse();
});

describe('a leaver', function () {
    it('cannot ask for a return, staff can, and an open return keeps the person’s data until it is finished', function () {
        $buyer = $this->w['eastUser'];
        markAsStaff($buyer, leaverStaff());
        app(ContractContext::class)->set($this->w['contract']);

        expect(fn () => askReturn($buyer, $this->order, [$this->funded => 1]))->toThrow(AuthorizationException::class)
            ->and(returnCount())->toBe(0)
            ->and(app(PersonalData::class)->blockers($buyer->fresh()))->toBe([]);

        $staff = returnStaff();
        $return = askReturn($staff, $this->order, [$this->funded => 1]);
        $blocker = ['A return for this person’s orders is not finished.'];

        expect(app(PersonalData::class)->blockers($buyer->fresh()))->toBe($blocker);

        app(ReturnRequests::class)->approve($return->id, $staff);
        expect(app(PersonalData::class)->blockers($buyer->fresh()))->toBe($blocker);

        app(ReturnRequests::class)->receive($return->id, [$this->funded => ['received' => 1, 'condition' => 'as_new']], $staff);
        expect(app(PersonalData::class)->blockers($buyer->fresh()))->toBe($blocker);

        app(ReturnCompletion::class)->complete($return->id, $staff);
        expect(app(PersonalData::class)->blockers($buyer->fresh()))->toBe([]);
    });

    it('stops blocking when the open return is rejected', function () {
        $buyer = $this->w['eastUser'];
        $return = askReturn($buyer, $this->order, [$this->funded => 1]);
        expect(app(PersonalData::class)->blockers($buyer->fresh()))->toBe(['A return for this person’s orders is not finished.']);

        app(ReturnRequests::class)->reject($return->id, returnStaff(), 'Not eligible under the contract');

        expect(app(PersonalData::class)->blockers($buyer->fresh()))->toBe([]);
    });
});
