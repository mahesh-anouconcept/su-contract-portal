<?php

namespace App\Emails;

use App\Lunar\Models\OrderAddress;
use App\Models\Membership;
use App\Models\OrderDetail;
use App\Models\RefundRequest;
use App\Models\User;
use App\Notifications\ApprovalRequest;
use App\Notifications\ApprovalResult;
use App\Notifications\CardReceipt;
use App\Notifications\OrderConfirmation;
use App\Notifications\OrderShipped;
use App\Notifications\Refund;
use App\Orders\PlacedLine;
use App\Orders\PlacedLines;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Notification;

/**
 * Sends the order emails (Task F1). Every trigger calls this inside its own transaction, with the
 * order locked. All the data is read here, in the current contract, and passed on as plain values;
 * the queued email runs later with no contract scope. QueuedPortalNotification is queued after the
 * commit, so a rolled-back order sends nothing, and PortalNotification refuses a person who is not
 * an active member of the contract and respects the contract's on/off switch.
 */
final class OrderEmails
{
    /** How long the "view your order" links in these emails keep working. */
    private const LINK_DAYS = 30;

    public function __construct(private readonly PlacedLines $lines) {}

    /** To the buyer, when the order is placed. */
    public function confirmation(OrderDetail $order): void
    {
        $buyer = $this->userOf($order->buyer_membership_id);

        if ($buyer === null) {
            return;
        }

        Notification::send($buyer, new OrderConfirmation(
            $order->contract_id,
            self::reference($order),
            $this->lineRows($order),
            $order->employer_total_cents + $order->card_total_cents,
            $this->deliveryAddress($order),
            self::link('orders'),
        ));
    }

    /**
     * To the client-admin approvers of a step that has just opened. Southern Uniforms steps send nothing.
     *
     * @param  Collection<int, Membership>  $approvers  active people who may decide this step
     */
    public function approvalRequest(OrderDetail $order, Collection $approvers): void
    {
        $buyer = $this->userOf($order->buyer_membership_id);
        $people = User::query()->whereKey($approvers->pluck('user_id'))->get();

        if ($buyer === null || $people->isEmpty()) {
            return;
        }

        Notification::send($people, new ApprovalRequest(
            $order->contract_id,
            (string) $buyer->name,
            self::reference($order),
            $this->lineRows($order),
            $order->employer_total_cents + $order->card_total_cents,
            self::link('approvals'),
        ));
    }

    /** To the buyer, once the approval is finished: approved on the last step, or rejected. */
    public function approvalResult(OrderDetail $order, bool $approved): void
    {
        $buyer = $this->userOf($order->buyer_membership_id);

        if ($buyer !== null) {
            Notification::send($buyer, new ApprovalResult($order->contract_id, self::reference($order), $approved, self::link('orders')));
        }
    }

    /** To the card payer (the buyer), when Stripe confirms the card payment. */
    public function cardReceipt(OrderDetail $order): void
    {
        $buyer = $this->userOf($order->buyer_membership_id);

        if ($buyer !== null && $order->card_paid_at !== null) {
            Notification::send($buyer, new CardReceipt(
                $order->contract_id,
                self::reference($order),
                $order->card_total_cents,
                $order->card_paid_at,
                self::link('orders'),
            ));
        }
    }

    /** To the buyer, when every unit of the order has shipped (or been cancelled): the carrier and tracking number of the last shipment. */
    public function shipped(OrderDetail $order, string $carrier, string $trackingNumber): void
    {
        $buyer = $this->userOf($order->buyer_membership_id);

        if ($buyer !== null) {
            $carrierName = $carrier === '' ? 'the carrier' : ucwords(str_replace('_', ' ', $carrier));
            Notification::send($buyer, new OrderShipped($order->contract_id, self::reference($order), $carrierName, $trackingNumber === '' ? 'not given' : $trackingNumber, self::link('orders')));
        }
    }

    /** To the card payer (the buyer), when Stripe says the refund succeeded. */
    public function refund(RefundRequest $request): void
    {
        $order = OrderDetail::query()->where('order_id', $request->order_id)->first();
        $buyer = $order === null ? null : $this->userOf($order->buyer_membership_id);

        if ($order !== null && $buyer !== null) {
            Notification::send($buyer, new Refund($order->contract_id, self::reference($order), $request->amount_cents, self::link('orders')));
        }
    }

    private static function reference(OrderDetail $order): string
    {
        return '#'.$order->order_id;
    }

    private static function link(string $page): string
    {
        return EmailLink::to($page, self::LINK_DAYS);
    }

    private function userOf(?int $membershipId): ?User
    {
        $userId = $membershipId === null ? null : Membership::query()->whereKey($membershipId)->value('user_id');

        return $userId === null ? null : User::query()->find($userId);
    }

    /** @return list<array{name: string, quantity: int, total_cents: int}> */
    private function lineRows(OrderDetail $order): array
    {
        return array_map(fn (PlacedLine $line): array => [
            'name' => $line->label,
            'quantity' => $line->quantity,
            'total_cents' => $line->lineTotalCents,
        ], $this->lines->ofOrder($order->order_id));
    }

    private function deliveryAddress(OrderDetail $order): string
    {
        $address = OrderAddress::query()->where('order_id', $order->order_id)->where('type', 'shipping')->first();

        if ($address === null) {
            return 'the address on your order';
        }

        $street = collect([$address->line_one, $address->line_two])->filter()->implode(', ');

        return collect([$street, $address->city, $address->state, $address->postcode])->filter()->implode(' ');
    }
}
