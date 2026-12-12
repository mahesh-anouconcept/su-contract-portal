<?php

namespace App\Orders;

use App\Auth\ActingSessions;
use App\Comments\OrderComments;
use App\Enums\FieldShowsOn;
use App\Enums\Payer;
use App\Enums\RefundStatus;
use App\Lunar\Models\OrderAddress;
use App\Lunar\Staff\Cents;
use App\Models\AllowanceGroup;
use App\Models\OrderComment;
use App\Models\OrderDetail;
use App\Models\RefundRequest;
use App\Models\Shipment;
use App\Shipping\OrderShipping;
use App\Shipping\TrackingLink;
use Illuminate\Support\Carbon;
use Lunar\Admin\Models\Staff;

/**
 * Everything the staff order page (Figma 2:9) shows besides the comments, as plain values for escaped
 * output: item rows with who paid each, the money totals, the people and delivery cards and one
 * merged timeline of state changes, approvals, shipments, refunds and comment notices. Read inside
 * the order's contract. Comment text is never put in the timeline, only who posted and to whom.
 *
 * @phpstan-type Pill array{tone: string, text: string}
 * @phpstan-type Row array{label: string, quantity: int, unit: string, pills: list<Pill>, total: string, note: string|null, struck: bool}
 */
final class StaffOrderPage
{
    public function __construct(
        private readonly PlacedLines $lines,
        private readonly OrderSummary $summary,
        private readonly OrderShipping $shipping,
    ) {}

    /**
     * @return array{items: list<Row>, paid: list<array{key: string, label: string, cents: int, value: string, percent: int}>, totals: array<string, string>, timeline: list<array{when: string, text: string, detail: string|null, kind: string, url: string|null}>, person: array<string, mixed>, contract: array<string, mixed>, delivery: array<string, mixed>, payment: array<string, string>}
     */
    public function for(OrderDetail $order, Staff $staff): array
    {
        $order->loadMissing(['buyer.user', 'wearer.user', 'wearer.role', 'wearer.account', 'version']);
        $placed = $this->lines->ofOrder($order->order_id);
        $groups = AllowanceGroup::query()->pluck('name', 'id');
        $refunds = RefundRequest::query()->where('order_id', $order->order_id)->orderBy('id')->get();
        $refunded = (int) $refunds->filter(fn (RefundRequest $refund): bool => $refund->status === RefundStatus::Done)->sum('amount_cents');

        $items = [];
        $buckets = ['company' => 0, 'allowance' => 0, 'card' => 0];

        foreach ($placed as $line) {
            $key = $line->payer === Payer::Employee ? 'card' : ($line->allowanceGroupId === null ? 'company' : 'allowance');
            $buckets[$key] += $line->lineTotalCents;
            $note = match (true) {
                $line->cancelled > 0 => "{$line->cancelled} cancelled",
                $line->shipped > 0 && $line->shipped < $line->quantity => "{$line->shipped} of {$line->quantity} shipped",
                default => null,
            };
            $items[] = [
                'label' => $line->label,
                'quantity' => $line->quantity,
                'unit' => Cents::format($line->unitCents),
                'pills' => [[
                    'tone' => ['company' => 'info', 'allowance' => 'success', 'card' => 'violet'][$key],
                    'text' => ['company' => 'Company', 'allowance' => 'Allowance', 'card' => 'Card'][$key].' '.Cents::format($line->lineTotalCents),
                ]],
                'total' => Cents::format($line->lineTotalCents),
                'note' => $line->allowanceGroupId !== null ? 'Uses '.$line->quantity.' from the '.($groups[$line->allowanceGroupId] ?? 'allowance').' allowance'.($note === null ? '' : ' · '.$note) : $note,
                'struck' => $line->cancelled >= $line->quantity,
            ];
        }

        $total = $order->employer_total_cents + $order->card_total_cents;
        $sum = max(1, array_sum($buckets));
        $paid = [];

        foreach (['company' => 'Company', 'allowance' => 'Allowance', 'card' => 'Card'] as $key => $label) {
            $paid[] = ['key' => $key, 'label' => $label, 'cents' => $buckets[$key], 'value' => Cents::format($buckets[$key]), 'percent' => (int) round($buckets[$key] * 100 / $sum)];
        }

        $wearer = $order->wearer;
        $placedAt = $order->created_at?->timezone('Australia/Sydney');

        return [
            'items' => $items,
            'paid' => $paid,
            'totals' => [
                'Subtotal' => Cents::format($total),
                'GST included' => Cents::format($order->gst_total_cents),
                'Total' => Cents::format($total),
                'Refunded' => $refunded > 0 ? '-'.Cents::format($refunded) : '',
                'Net' => $refunded > 0 ? Cents::format($total - $refunded) : '',
            ],
            'timeline' => $this->timeline($order, $refunds, $staff),
            'person' => [
                'name' => (string) $wearer?->user?->name,
                'role' => trim(($wearer?->role->name ?? '').' · '.($wearer?->account->name ?? ''), ' ·'),
                'email' => $wearer === null || $wearer->is_recipient ? null : (string) $wearer->user?->email,
                'placed_by' => (string) $order->buyer?->user?->name,
                'placed_at' => $placedAt?->format('j M Y \a\t g:ia'),
                'branch' => (string) $wearer?->account?->name,
            ],
            'contract' => [
                'version' => $order->version?->number,
                'fields' => $order->fieldsShownOn(FieldShowsOn::OrderForm),
            ],
            'delivery' => [
                'address' => $this->address($order),
                'shipments' => $this->shipping->for($order->order_id)['shipments'],
            ],
            'payment' => [
                'Employer pays' => Cents::format($order->employer_total_cents),
                'Paid by card' => Cents::format($order->card_total_cents),
                'Refunded' => Cents::format($refunded),
            ],
        ];
    }

    private function address(OrderDetail $order): ?string
    {
        $address = OrderAddress::query()->where('order_id', $order->order_id)->where('type', 'shipping')->first();

        return $address === null ? null : trim(implode(', ', array_filter([$address->company_name, $address->line_one, $address->line_two, trim("{$address->city} {$address->state} {$address->postcode}")])), ', ');
    }

    /**
     * Newest first.
     *
     * @param  iterable<RefundRequest>  $refunds
     * @return list<array{when: string, text: string, detail: string|null, kind: string, url: string|null}>
     */
    private function timeline(OrderDetail $order, iterable $refunds, Staff $staff): array
    {
        $events = [];

        foreach ($this->summary->for($order->order_id)['trail'] as $event) {
            // "Draft to Approved: Submitted" reads as "Moved to Approved", with the reason underneath.
            $moved = preg_match('/^.+? to (.+?)(?:: (.*))?$/', $event['text'], $parts) === 1;
            $events[] = ['at' => $event['at'], 'text' => $moved ? 'Moved to '.$parts[1] : $event['text'], 'detail' => $moved ? ($parts[2] ?? null) : null, 'kind' => 'state'];
        }

        $actingStaff = app(ActingSessions::class)->placedByStaff($order);

        if ($actingStaff !== null) {
            $events[] = ['at' => $order->created_at->getTimestamp(), 'text' => "Placed by Southern Uniforms staff ({$actingStaff}) on behalf of the person", 'detail' => null, 'kind' => 'state'];
        }

        foreach (Shipment::query()->where('order_id', $order->order_id)->where('status', Shipment::APPLIED)->orderBy('id')->get() as $shipment) {
            $carrier = $shipment->carrier_code === null ? 'carrier' : ucwords(str_replace('_', ' ', $shipment->carrier_code));
            $events[] = [
                'at' => ($shipment->ship_date ?? $shipment->created_at)?->getTimestamp() ?? 0,
                'text' => 'Shipped',
                'detail' => trim($carrier.' '.$shipment->tracking_number),
                'kind' => 'shipment',
                'url' => TrackingLink::for($shipment->carrier_code, $shipment->tracking_number),
            ];
        }

        foreach ($refunds as $refund) {
            $events[] = ['at' => $refund->created_at->getTimestamp(), 'text' => 'Refund of '.Cents::format($refund->amount_cents).': '.strtolower($refund->status->label()), 'detail' => null, 'kind' => 'refund'];
        }

        foreach (app(OrderComments::class)->forStaff($order, $staff) as $comment) {
            /** @var OrderComment $comment */
            $events[] = ['at' => $comment->created_at->getTimestamp(), 'text' => 'Comment posted ('.$comment->visibility->shortLabel().')', 'detail' => null, 'kind' => 'comment'];
        }

        usort($events, fn (array $a, array $b): int => $b['at'] <=> $a['at']);

        return array_map(fn (array $event): array => [
            'when' => Carbon::createFromTimestamp($event['at'], 'Australia/Sydney')->format('j M Y g:ia'),
            'text' => $event['text'],
            'detail' => $event['detail'],
            'kind' => $event['kind'],
            'url' => $event['url'] ?? null,
        ], $events);
    }
}
