<?php

namespace App\Orders;

use App\ContractEngine\Guided\SetupChoices;
use App\Enums\Payer;
use App\Models\AllowanceGroup;
use App\Models\OrderApproval;
use App\Models\OrderDetail;
use App\Models\OrderStateChange;
use Lunar\Admin\Models\Staff;

/**
 * What an order screen shows about an order's money, people and history, read inside the current
 * contract (another contract's order is not found). The order page of 11A and 13B reuses it.
 * Every value is plain text for escaped output.
 *
 * @phpstan-type Line array{id: int, label: string, quantity: int, payer: string, cents: int, total: string, allowance: string|null}
 * @phpstan-type Event array{when: string, text: string, at: int}
 */
final class OrderSummary
{
    public function __construct(private readonly PlacedLines $lines) {}

    /**
     * @return array{order_id: int, state: string, buyer: string, wearer: string, lines: list<Line>, employer_total: string, card_total: string, card_cents: int, gst_total: string, trail: list<Event>}
     */
    public function for(int $orderId): array
    {
        $order = OrderDetail::query()->with(['buyer.user', 'wearer.user'])->where('order_id', $orderId)->firstOrFail();
        $groups = AllowanceGroup::query()->pluck('name', 'id');

        return [
            'order_id' => $orderId,
            'state' => $order->state->label(),
            'buyer' => (string) $order->buyer?->user->name,
            'wearer' => (string) $order->wearer?->user->name,
            'lines' => array_map(fn (PlacedLine $line): array => [
                'id' => $line->id,
                'label' => $line->label,
                'quantity' => $line->quantity,
                'payer' => $line->payer === Payer::Employer ? 'Employer' : 'Paid by card',
                'cents' => $line->lineTotalCents,
                'total' => self::dollars($line->lineTotalCents),
                'allowance' => $line->allowanceGroupId === null ? null : "Uses {$line->quantity} from the {$groups[$line->allowanceGroupId]} allowance",
            ], $this->lines->ofOrder($orderId)),
            'employer_total' => self::dollars($order->employer_total_cents),
            'card_total' => self::dollars($order->card_total_cents),
            'card_cents' => $order->card_total_cents,
            'gst_total' => self::dollars($order->gst_total_cents),
            'trail' => $this->trail($orderId),
        ];
    }

    /** Whole cents as dollars, for display only. */
    public static function dollars(int $cents): string
    {
        return '$'.number_format(intdiv($cents, 100)).'.'.str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }

    /** @return list<Event> */
    private function trail(int $orderId): array
    {
        $events = [];

        foreach (OrderStateChange::query()->where('order_id', $orderId)->orderBy('id')->get() as $change) {
            $events[] = [
                'at' => $change->created_at,
                'text' => "{$change->from_state->label()} to {$change->to_state->label()}".($change->reason === null ? '' : ': '.$change->reason),
            ];
        }

        foreach (OrderApproval::query()->with('decidedByMember.user')->where('order_id', $orderId)->orderBy('round')->orderBy('step')->get() as $step) {
            $who = SetupChoices::approverIn($step->kind === OrderApproval::SU ? 'su' : 'client_admin');
            $by = $step->decided_by_staff_id !== null
                ? Staff::query()->find($step->decided_by_staff_id)?->full_name
                : $step->decidedByMember?->user->name;
            $text = match ($step->decision) {
                OrderApproval::PENDING => "Step {$step->step}: waiting for {$who} until ".$step->expires_at->timezone('Australia/Sydney')->format('j M Y g:ia'),
                default => "Step {$step->step}: {$who} {$step->decision}".($by === null ? '' : " ({$by})").($step->reason === null ? '' : ': '.$step->reason),
            };
            $events[] = ['at' => $step->decided_at ?? $step->created_at, 'text' => $text];
        }

        usort($events, fn (array $a, array $b): int => $a['at']->getTimestamp() <=> $b['at']->getTimestamp());

        return array_map(fn (array $event): array => [
            'when' => $event['at']->timezone('Australia/Sydney')->format('j M Y g:ia'),
            'at' => $event['at']->getTimestamp(),
            'text' => $event['text'],
        ], $events);
    }
}
