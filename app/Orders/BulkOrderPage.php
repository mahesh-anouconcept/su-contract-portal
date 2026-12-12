<?php

namespace App\Orders;

use App\Enums\FieldShowsOn;
use App\Enums\OrderState;
use App\Enums\Payer;
use App\Lunar\Models\OrderAddress;
use App\Lunar\Staff\Cents;
use App\Models\OrderBatch;
use App\Models\OrderDetail;
use Illuminate\Database\Eloquent\Collection;

/**
 * Everything the staff bulk-order page (Figma 29:699) shows, as plain values for escaped output: the
 * people in the batch with their items and who pays, the batch totals, the approval state, delivery
 * and contract. Read inside the batch's own contract (the context is already set by the page).
 * Money is summed from the saved order lines in integer cents; nothing is taken from the browser.
 */
final class BulkOrderPage
{
    public function __construct(private readonly PlacedLines $lines) {}

    /**
     * @return array{title: string, placed: string, count: int, people: list<array{order_id: int, name: string, role: string, items: string, pills: list<array{tone: string, text: string}>, total: string, state: string}>, totals: array<string, string>, waiting: list<int>, state: array{tone: string, text: string}, delivery: string|null, version: int|null, fields: list<array{label: string, value: string}>, placedBy: string, branch: string}
     */
    public function for(OrderBatch $batch): array
    {
        /** @var Collection<int, OrderDetail> $orders */
        $orders = OrderDetail::query()->where('order_batch_id', $batch->getKey())
            ->with(['buyer.user', 'wearer.user', 'wearer.role', 'wearer.account', 'version'])->orderBy('order_id')->get();
        $first = $orders->first() ?? abort(404);

        $sums = ['allowance' => 0, 'company' => 0, 'card' => 0];
        $people = [];
        $waiting = [];

        foreach ($orders as $order) {
            $mine = ['allowance' => 0, 'company' => 0, 'card' => 0];
            $items = [];

            foreach ($this->lines->ofOrder($order->order_id) as $line) {
                $key = $line->payer === Payer::Employee ? 'card' : ($line->allowanceGroupId === null ? 'company' : 'allowance');
                $mine[$key] += $line->lineTotalCents;
                $items[] = $line->label.' ×'.$line->quantity;
            }

            foreach ($mine as $key => $cents) {
                $sums[$key] += $cents;
            }

            if ($order->state === OrderState::AwaitingApproval) {
                $waiting[] = $order->order_id;
            }

            $pills = [];

            foreach (['allowance' => ['success', 'Allowance'], 'company' => ['info', 'Company'], 'card' => ['violet', 'Card']] as $key => [$tone, $label]) {
                if ($mine[$key] > 0) {
                    $pills[] = ['tone' => $tone, 'text' => $label.' '.Cents::format($mine[$key])];
                }
            }

            $people[] = [
                'order_id' => $order->order_id,
                'name' => (string) $order->wearer?->user?->name,
                'role' => trim(($order->wearer?->role->name ?? '').' · '.($order->wearer?->account->name ?? ''), ' ·'),
                'items' => implode(', ', $items),
                'pills' => $pills,
                'total' => Cents::format($order->employer_total_cents + $order->card_total_cents),
                'state' => $order->state->label(),
            ];
        }

        $total = (int) $orders->sum(fn (OrderDetail $order): int => $order->employer_total_cents + $order->card_total_cents);
        $states = $orders->pluck('state')->unique(fn (OrderState $state): string => $state->value);
        $placedAt = $batch->created_at->timezone('Australia/Sydney');

        return [
            'title' => 'Bulk order #'.$batch->getKey(),
            'placed' => $placedAt->format('d/m/Y \a\t g:i a'),
            'count' => $orders->count(),
            'people' => $people,
            'totals' => [
                'Subtotal' => Cents::format($total),
                'Allowances used' => Cents::format($sums['allowance']),
                'Company pays' => Cents::format($sums['company']),
                'People pay by card' => Cents::format($sums['card']),
                'GST included' => Cents::format((int) $orders->sum('gst_total_cents')),
                'Total' => Cents::format($total),
            ],
            'waiting' => $waiting,
            'state' => match (true) {
                $waiting !== [] => ['tone' => 'warning', 'text' => 'Awaiting Southern Uniforms approval'],
                $states->count() === 1 => ['tone' => 'neutral', 'text' => $states->first()->label()],
                default => ['tone' => 'neutral', 'text' => 'Orders at different stages'],
            },
            'delivery' => $this->address($first),
            'version' => $first->version?->number,
            'fields' => $first->fieldsShownOn(FieldShowsOn::OrderForm),
            'placedBy' => (string) $batch->placedBy?->user?->name,
            'branch' => (string) $first->wearer?->account?->name,
        ];
    }

    private function address(OrderDetail $order): ?string
    {
        $address = OrderAddress::query()->where('order_id', $order->order_id)->where('type', 'shipping')->first();

        return $address === null ? null : trim(implode(', ', array_filter([$address->company_name, $address->line_one, $address->line_two, trim("{$address->city} {$address->state} {$address->postcode}")])), ', ');
    }
}
