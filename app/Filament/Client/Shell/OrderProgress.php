<?php

namespace App\Filament\Client\Shell;

use App\Enums\OrderState;
use App\Models\OrderApproval;
use App\Models\OrderDetail;
use App\Models\OrderReturn;
use App\Models\OrderReturnLine;
use App\Models\OrderStateChange;
use App\Models\Shipment;
use App\Orders\OrderSummary;
use Carbon\CarbonInterface;
use Lunar\Admin\Models\Staff;

/**
 * What the client's order page says about an order's journey (Figma 30:588): the steps that really
 * happened (ordered, approved, shipped with tracking, delivered, returned and refunded), the
 * returns and what went back to the card. Every value is read from records inside the current
 * contract and shown as plain text.
 *
 * @phpstan-type Step array{title: string, when: string, detail: string|null}
 */
final class OrderProgress
{
    private const FORMAT = 'd/m/Y g:i a';

    private const ZONE = 'Australia/Sydney';

    /**
     * @return array{steps: list<Step>, delivered_on: string|null, returned_units: int, refunded_cents: int, line_notes: array<int, array{units: int, cents: int, on: string}>}
     */
    public function for(OrderDetail $order, ?string $place): array
    {
        $events = [];
        $at = fn (CarbonInterface $time): string => $time->copy()->timezone(self::ZONE)->format(self::FORMAT);
        $events[] = [$order->submitted_at ?? $order->created_at, 'Ordered', null];

        foreach (OrderApproval::query()->with('decidedByMember.user')->where('order_id', $order->order_id)->orderBy('round')->orderBy('step')->get() as $step) {
            $by = $step->decided_by_staff_id !== null
                ? Staff::query()->find($step->decided_by_staff_id)?->full_name
                : $step->decidedByMember?->user->name;
            $who = $by ?? ($step->kind === OrderApproval::SU ? 'Southern Uniforms' : 'your admin');

            if ($step->decided_at !== null && $step->decision === OrderApproval::APPROVED) {
                $events[] = [$step->decided_at, 'Approved by '.$who, null];
            } elseif ($step->decided_at !== null && $step->decision === OrderApproval::REJECTED) {
                $events[] = [$step->decided_at, 'Not approved by '.$who, $step->reason];
            }
        }

        foreach (Shipment::query()->where('order_id', $order->order_id)->where('status', 'applied')->whereNull('voided_at')->orderBy('id')->get() as $shipment) {
            $detail = collect([$shipment->ship_date?->format('d/m/Y'), trim((string) $shipment->carrier_code.' '.(string) $shipment->tracking_number)])->filter()->implode(' · ');
            $events[] = [$shipment->ship_date ?? $shipment->created_at, 'Shipped', $detail === '' ? null : $detail];
        }

        $deliveredAt = null;

        foreach (OrderStateChange::query()->where('order_id', $order->order_id)->orderBy('id')->get() as $change) {
            if ($change->to_state === OrderState::Delivered) {
                $deliveredAt = $change->created_at;
                $events[] = [$change->created_at, $place === null ? 'Delivered' : 'Delivered to '.$place, null];
            } elseif (in_array($change->to_state, [OrderState::Cancelled, OrderState::Rejected, OrderState::ApprovalExpired, OrderState::PaymentExpired], true)) {
                $events[] = [$change->created_at, $change->to_state->label(), $change->reason];
            } elseif ($change->to_state === OrderState::AwaitingPayment) {
                $events[] = [$change->created_at, 'Waiting for payment', null];
            }
        }

        $returns = OrderReturn::query()->where('order_id', $order->order_id)->whereNotNull('completed_at')->orderBy('id')->get();
        $lines = OrderReturnLine::query()->where('order_id', $order->order_id)->whereIn('order_return_id', $returns->modelKeys())->get();
        $refunded = (int) $lines->sum('refunded_cents');

        foreach ($returns as $return) {
            $cents = (int) $lines->where('order_return_id', $return->getKey())->sum('refunded_cents');
            $events[] = [$return->completed_at, $cents > 0 ? 'Return refunded' : 'Return completed', collect([$return->completed_at?->timezone(self::ZONE)->format('d/m/Y'), $cents > 0 ? OrderSummary::dollars($cents) : null])->filter()->implode(' · ')];
        }

        usort($events, fn (array $a, array $b): int => $a[0]->getTimestamp() <=> $b[0]->getTimestamp());
        $notes = [];

        foreach ($lines->groupBy('order_line_id') as $lineId => $group) {
            $notes[(int) $lineId] = [
                'units' => (int) $group->sum(fn (OrderReturnLine $line): int => (int) ($line->accepted_quantity ?? $line->quantity)),
                'cents' => (int) $group->sum('refunded_cents'),
                'on' => (string) $returns->firstWhere('id', $group->last()->order_return_id)?->completed_at?->timezone(self::ZONE)->format('d/m/Y'),
            ];
        }

        return [
            'steps' => array_map(fn (array $event): array => ['title' => $event[1], 'when' => $at($event[0]), 'detail' => $event[2]], $events),
            'delivered_on' => $deliveredAt?->copy()->timezone(self::ZONE)->format('d/m/Y'),
            'returned_units' => (int) collect($notes)->sum('units'),
            'refunded_cents' => $refunded,
            'line_notes' => $notes,
        ];
    }
}
