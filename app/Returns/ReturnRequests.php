<?php

namespace App\Returns;

use App\Allowances\StaffActor;
use App\Audit\AuditRow;
use App\Auth\ClientAccess;
use App\Auth\ClientPermissions;
use App\Auth\StaffRoles;
use App\Emails\OrderEmails;
use App\Enums\OrderState;
use App\Models\Membership;
use App\Models\OrderDetail;
use App\Models\OrderReturn;
use App\Models\OrderReturnLine;
use App\Orders\OrderActor;
use App\Orders\OrderStates;
use App\Orders\PlacedLine;
use App\Orders\PlacedLines;
use App\Orders\StaffOrderReader;
use App\Support\ContractContext;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Lunar\Admin\Models\Staff;

/**
 * Asking for a return, and the staff steps before money moves: approve or reject, then receive
 * (Task 16B-1). ReturnCompletion moves the money.
 *
 * Who may ask:
 * - the buyer of the order (active, re-read under a row lock);
 * - a client person holding `orders.request-returns` for an order whose buyer or wearer they may see
 *   (ClientAccess::canSee: see down, never sideways);
 * - staff holding `Create:OrderReturn` who may see the order's contract (another contract's order is "not found").
 *
 * Lock order: the actor (a client person's membership row, or the staff member, re-read), the order
 * row, the return row. The units on offer are read again under the order lock, so a request racing a
 * shipment sees the new `shipped` count, and a double click or a second request for the same units is
 * refused: the form token is unique, and units in open returns are taken off what can be returned.
 *
 * Window: see ReturnRules. A faulty item outside the window can be requested only by staff, with a reason.
 */
final class ReturnRequests
{
    public const CREATE_PERMISSION = 'Create:OrderReturn';

    public const APPROVE_PERMISSION = 'Approve:OrderReturn';

    public const RECEIVE_PERMISSION = 'Receive:OrderReturn';

    public function __construct(
        private readonly ClientAccess $access,
        private readonly OrderStates $states,
        private readonly PlacedLines $lines,
        private readonly ReturnRules $rules,
        private readonly StaffOrderReader $orders,
        private readonly StaffReturnReader $returns,
        private readonly ContractContext $context,
        private readonly OrderEmails $emails,
    ) {}

    /** A new token for one return form. The page keeps it in a locked property. */
    public static function newToken(): string
    {
        return bin2hex(random_bytes(16));
    }

    /**
     * Asks for a return. `$units` is order line id => units.
     *
     * @param  Staff|Membership  $by  the signed-in person; re-read here (a client person is in the current contract)
     * @param  array<int, int>  $units
     */
    public function request(int $orderId, Staff|Membership $by, string $kind, string $reason, ?string $note, array $units, string $token): OrderReturn
    {
        if (preg_match('/^[a-f0-9]{32}$/', $token) !== 1) {
            throw new ReturnRefused('Open the return form again and retry.');
        }

        if (! in_array($kind, [OrderReturn::CHANGE_OF_MIND, OrderReturn::FAULTY], true)) {
            throw new ReturnRefused('Choose whether the item is faulty or a change of mind.');
        }

        $reason = self::text($reason, 3, 200, 'Say why the item is returned.');
        $note = $note === null || trim($note) === '' ? null : self::text($note, 3, 500, 'The note can be up to 500 characters.');
        $units = array_filter($units, fn (int $count): bool => $count > 0);

        if ($units === []) {
            throw new ReturnRefused('Choose at least one item to return.');
        }

        $work = function (OrderDetail $locked, OrderActor $actor, bool $isStaff) use ($by, $kind, $reason, $note, $units, $token): OrderReturn {
            if (OrderReturn::query()->where('form_token', $token)->exists()) {
                throw new ReturnRefused('This return has already been requested.');
            }

            if (! in_array($locked->state, [OrderState::PartiallyShipped, OrderState::Shipped, OrderState::Delivered], true)) {
                throw new ReturnRefused('Only items that have shipped can be returned.');
            }

            $all = $this->lines->ofOrder($locked->order_id);
            $outside = $this->checkTerms($locked, $kind, $reason, $note, $isStaff, $units, $all);
            $free = $this->rules->returnable($locked->order_id);

            foreach ($units as $lineId => $count) {
                $line = collect($all)->first(fn (PlacedLine $saved): bool => $saved->id === $lineId && $saved->type === 'product')
                    ?? throw new ReturnRefused('That item isn’t part of this order.');

                if ($count > ($free[$lineId] ?? 0)) {
                    $left = $free[$lineId] ?? 0;

                    throw new ReturnRefused("Only {$left} of “{$line->label}” can still be returned (shipped items that are not already returned or in another return).");
                }
            }

            $number = (int) OrderReturn::query()->where('order_id', $locked->order_id)->max('number') + 1;
            $return = new OrderReturn;
            $return->forceFill([
                'order_id' => $locked->order_id,
                'number' => $number,
                'rma' => "RMA-{$locked->order_id}-{$number}",
                'kind' => $kind,
                'reason' => $reason,
                'note' => $note,
                'form_token' => $token,
                'requested_by_type' => $actor->type,
                'requested_by_id' => (int) $actor->id,
                'outside_window' => $outside,
            ])->save();

            foreach ($units as $lineId => $count) {
                $part = new OrderReturnLine;
                $part->forceFill(['order_id' => $locked->order_id, 'order_return_id' => $return->id, 'order_line_id' => $lineId, 'quantity' => $count])->save();
            }

            AuditRow::write($return, 'return_requested', $isStaff ? Staff::query()->find($actor->id) : $by->user, [], [
                'actor_type' => $actor->type, 'actor_id' => $actor->id, 'order_id' => $locked->order_id, 'rma' => $return->rma,
                'kind' => $kind, 'reason' => $reason, 'outside_window' => $outside, 'units' => $units,
            ], $locked->contract_id);
            $this->emails->returnRequested($locked, $return);

            return $return;
        };

        if ($by instanceof Staff) {
            return $this->asStaff($orderId, $by, self::CREATE_PERMISSION, fn (OrderDetail $locked, Staff $staff): OrderReturn => $work($locked, OrderActor::staff($staff), true));
        }

        return DB::transaction(function () use ($orderId, $by, $work): OrderReturn {
            $me = $this->lockClient($by);
            $locked = $this->states->lock($orderId);
            $this->assertClientMayRequest($me, $locked);

            return $work($locked, OrderActor::client($me), false);
        });
    }

    /** Approves a requested return: staff with `Approve:OrderReturn`. */
    public function approve(int $returnId, Staff $by, ?string $note = null): OrderReturn
    {
        return $this->decide($returnId, $by, true, $note);
    }

    /** Rejects a requested return: staff with `Approve:OrderReturn`, with a reason. */
    public function reject(int $returnId, Staff $by, string $reason): OrderReturn
    {
        return $this->decide($returnId, $by, false, self::text($reason, 3, 500, 'Say why the return is rejected (3 to 500 characters).'));
    }

    /**
     * Records what arrived: for each line of the return, how many units and in what condition. The
     * accepted units (not wearer-damaged) are the ones that earn money when the return is completed.
     *
     * @param  array<int, array{received: int, condition: string|null}>  $items  keyed by order line id; every line of the return, once
     */
    public function receive(int $returnId, array $items, Staff $by): OrderReturn
    {
        return $this->inReturn($returnId, $by, self::RECEIVE_PERMISSION, function (OrderDetail $locked, OrderReturn $return, Staff $staff) use ($items): OrderReturn {
            if ($return->status !== OrderReturn::APPROVED) {
                throw new ReturnRefused('Only an approved return can be received.');
            }

            $lines = $return->lines()->get();

            if (array_diff(array_map('intval', array_keys($items)), $lines->pluck('order_line_id')->all()) !== []) {
                throw new ReturnRefused('Record only the items of this return.');
            }

            $accepted = [];

            foreach ($lines as $line) {
                $item = $items[$line->order_line_id] ?? throw new ReturnRefused('Record every item of the return.');
                $received = $item['received'];
                $condition = $item['condition'];

                if ($received < 0 || $received > $line->quantity) {
                    throw new ReturnRefused("Units received must be between 0 and {$line->quantity}.");
                }

                if ($received > 0 && ! array_key_exists((string) $condition, OrderReturnLine::CONDITIONS)) {
                    throw new ReturnRefused('Say what condition the items arrived in.');
                }

                $accepted[$line->id] = $condition === OrderReturnLine::WEARER_DAMAGED ? 0 : $received;
                $line->forceFill([
                    'received_quantity' => $received,
                    'condition' => $received > 0 ? $condition : null,
                    'accepted_quantity' => $accepted[$line->id],
                ])->save();
            }

            $return->forceFill(['status' => OrderReturn::RECEIVED, 'received_by_staff_id' => $staff->getKey(), 'received_at' => now()])->save();
            AuditRow::write($return, 'return_received', $staff, [], [
                'staff_id' => $staff->getKey(), 'order_id' => $locked->order_id, 'rma' => $return->rma,
                'lines' => $lines->map(fn (OrderReturnLine $line): array => ['order_line_id' => $line->order_line_id, 'received' => $line->received_quantity, 'condition' => $line->condition, 'accepted' => $line->accepted_quantity])->all(),
            ], $locked->contract_id);
            $this->emails->returnReceived($locked, $return);

            return $return;
        });
    }

    private function decide(int $returnId, Staff $by, bool $approve, ?string $note): OrderReturn
    {
        return $this->inReturn($returnId, $by, self::APPROVE_PERMISSION, function (OrderDetail $locked, OrderReturn $return, Staff $staff) use ($approve, $note): OrderReturn {
            if ($return->status !== OrderReturn::REQUESTED) {
                throw new ReturnRefused('Only a requested return can be approved or rejected.');
            }

            $return->forceFill([
                'status' => $approve ? OrderReturn::APPROVED : OrderReturn::REJECTED,
                'decided_by_staff_id' => $staff->getKey(),
                'decided_at' => now(),
                'decision_note' => $note === null || trim($note) === '' ? null : mb_substr(trim($note), 0, 500),
            ])->save();
            AuditRow::write($return, $approve ? 'return_approved' : 'return_rejected', $staff, [], [
                'staff_id' => $staff->getKey(), 'order_id' => $locked->order_id, 'rma' => $return->rma, 'note' => $return->decision_note,
            ], $locked->contract_id);
            $this->emails->returnDecided($locked, $return, $approve);

            return $return;
        });
    }

    /**
     * Runs $work for a return of a contract the staff member may see: the order's contract is entered, the
     * actor is re-read and checked, then the order row and the return row are locked, in that order.
     *
     * @template T
     *
     * @param  Closure(OrderDetail, OrderReturn, Staff): T  $work
     * @return T
     */
    public function inReturn(int $returnId, Staff $by, string $permission, Closure $work): mixed
    {
        $fresh = $this->freshStaff($by);
        $found = $fresh === null ? null : $this->returns->find($returnId, $fresh);

        if ($found === null) {
            throw (new ModelNotFoundException)->setModel(OrderReturn::class, [$returnId]);
        }

        return $this->asStaff($found->order_id, $by, $permission, function (OrderDetail $locked, Staff $staff) use ($returnId, $work): mixed {
            $return = OrderReturn::query()->whereKey($returnId)->where('order_id', $locked->order_id)->lockForUpdate()->firstOrFail();

            return $work($locked, $return, $staff);
        });
    }

    /**
     * Reads the order through the staff reader (a hidden or missing order is "not found"), then runs $work in
     * one transaction inside the order's contract, after the actor is re-read there and the order row is locked.
     *
     * @template T
     *
     * @param  Closure(OrderDetail, Staff): T  $work
     * @return T
     */
    public function asStaff(int $orderId, Staff $by, string $permission, Closure $work): mixed
    {
        $fresh = $this->freshStaff($by);
        $order = $fresh === null ? null : $this->orders->order($orderId, $fresh);

        if ($order === null) {
            throw (new ModelNotFoundException)->setModel(OrderDetail::class, [$orderId]);
        }

        return DB::transaction(fn () => $this->context->run($order->contract, function () use ($by, $permission, $orderId, $work): mixed {
            $staff = StaffActor::assert($by, $permission);
            $locked = $this->states->lock($orderId);

            return $work($locked, $staff);
        }));
    }

    private function freshStaff(Staff $by): ?Staff
    {
        $signedIn = Auth::guard(StaffRoles::GUARD)->user();

        return $signedIn instanceof Staff && $by->is($signedIn) ? Staff::query()->find($by->getKey()) : null;
    }

    /** The signed-in client person, locked and still active in the current contract. */
    private function lockClient(Membership $by): Membership
    {
        $current = $this->access->current();
        $fresh = $current !== null && $current->is($by) ? Membership::query()->whereKey($by->getKey())->lockForUpdate()->first() : null;

        if ($fresh === null || ! $fresh->isActive()) {
            throw new AuthorizationException('You don’t have permission to do that.');
        }

        return $fresh;
    }

    /** May this client person ask for a return on this order? (No locks: for screens. The request checks again under the locks.) */
    public function mayRequest(Membership $me, OrderDetail $order): bool
    {
        if (! $me->isActive()) {
            return false;
        }

        // A leaver or deactivated buyer or wearer makes the return staff only.
        $people = array_filter([$order->buyer_membership_id, $order->wearer_membership_id]);

        if (Membership::query()->whereIn('id', $people)->whereNotNull('deactivated_at')->exists()) {
            return false;
        }

        if ($order->buyer_membership_id === $me->getKey()) {
            return true;
        }

        if ($this->access->can($me, ClientPermissions::REQUEST_RETURNS)) {
            foreach (array_filter([$order->buyer_membership_id, $order->wearer_membership_id]) as $personId) {
                $person = Membership::query()->find($personId);

                if ($person !== null && $this->access->canSee($me, $person)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** The buyer, or a person with `orders.request-returns` who may see the buyer or the wearer. Checked under the locks. */
    private function assertClientMayRequest(Membership $me, OrderDetail $order): void
    {
        if (! $this->mayRequest($me, $order)) {
            throw new AuthorizationException('You don’t have permission to do that.');
        }
    }

    /**
     * Checks the contract's return terms for this request. Returns true if staff took a faulty return after the window closed.
     *
     * @param  array<int, int>  $units
     * @param  list<PlacedLine>  $all
     */
    private function checkTerms(OrderDetail $order, string $kind, string $reason, ?string $note, bool $isStaff, array $units, array $all): bool
    {
        $window = $this->rules->window($order, CarbonImmutable::now());

        if ($kind === OrderReturn::CHANGE_OF_MIND) {
            if ($window['days'] < 1) {
                throw new ReturnRefused('This contract does not accept returns for a change of mind.');
            }

            if ($window['closed']) {
                throw new ReturnRefused('The return window for this order has closed. A faulty item can still be returned: contact Southern Uniforms.');
            }

            $allowed = array_map(fn (string $text): string => mb_strtolower($text), $this->rules->reasons($order));

            if (! in_array(mb_strtolower($reason), $allowed, true)) {
                throw new ReturnRefused('Choose one of the reasons listed for this contract.');
            }

            if ($this->rules->refusesDecoratedChangeOfMind($order)) {
                foreach ($all as $line) {
                    if ($line->type === 'product' && isset($units[$line->id]) && $this->rules->isDecorated($line, $order->order_id)) {
                        throw new ReturnRefused("“{$line->label}” has your logo or decoration on it, so it can only be returned if it is faulty.");
                    }
                }
            }

            return false;
        }

        if ($window['closed']) {
            if (! $isStaff) {
                throw new ReturnRefused('The return window for this order has closed. Contact Southern Uniforms.');
            }

            if ($note === null) {
                throw new ReturnRefused('A faulty return after the window needs a note saying why it is accepted.');
            }

            return true;
        }

        return false;
    }

    private static function text(string $text, int $min, int $max, string $refusal): string
    {
        $text = trim(preg_replace('/\p{Cc}/u', ' ', $text) ?? '');

        if (mb_strlen($text) < $min || mb_strlen($text) > $max) {
            throw new ReturnRefused($refusal);
        }

        return $text;
    }
}
