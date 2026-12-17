<?php

namespace App\ContractEngine;

use App\ContractEngine\Blocks\InvoiceScheduleBlock;
use App\ContractEngine\Blocks\WhoPaysBlock;
use App\ContractEngine\Guided\SetupChoices;
use App\Enums\DeliveryDestination;

/**
 * The contract's rules in plain English, read from the saved parts only, so the builder's preview
 * and the set-up summary say exactly what the engine will do. Read-only: it never writes.
 *
 * @phpstan-import-type Blocks from ContractSettings
 */
final class ContractFlowSummary
{
    /**
     * @param  array<string, Blocks>  $parts  part name => stored blocks
     * @return list<string>
     */
    public static function lines(array $parts, ?string $clientName = null): array
    {
        $data = [];

        foreach ($parts as $blocks) {
            foreach ($blocks as $block) {
                $data[$block['type']] ??= $block['data'];
            }
        }

        $lines = ['A person orders from '.($clientName !== null && $clientName !== '' ? "{$clientName}’s" : 'the client’s').' catalogue at contract prices.'];

        if (isset($data['who_pays']['payer_model'])) {
            $lines[] = self::payer($data);
        }

        if (isset($data['approval']['mode'])) {
            $lines[] = self::approval($data['approval']);
        }

        if (isset($data['delivery']['destinations'])) {
            $labels = array_map(fn (string $destination): string => mb_strtolower(DeliveryDestination::options()[$destination] ?? $destination), (array) $data['delivery']['destinations']);
            $lines[] = 'Approved orders are delivered to '.implode(', ', $labels).'.';
        }

        if (isset($data['invoice_schedule']['billing_cycle_days'])) {
            $lines[] = ($clientName ?: 'The client').' is invoiced every '.(int) $data['invoice_schedule']['billing_cycle_days'].' days for dispatched orders.';
        }

        return $lines;
    }

    /** @param array<string, array<string, mixed>> $data */
    private static function payer(array $data): string
    {
        $model = (string) $data['who_pays']['payer_model'];
        $card = (bool) ($data['who_pays']['card_extras_allowed'] ?? false);

        return SetupChoices::payerLine($model, $card) ?? 'Who pays isn’t chosen yet.';
    }

    /** @param array<string, mixed> $approval */
    private static function approval(array $approval): string
    {
        return SetupChoices::approvalLine((string) $approval['mode'], is_string($approval['over_allocation_approver'] ?? null) ? $approval['over_allocation_approver'] : null) ?? 'Orders wait for approval.';
    }

    /** What the payer line of the live preview says for the sample order. */
    public static function payerLabel(?string $model): string
    {
        return WhoPaysBlock::MODELS[$model ?? ''] ?? 'Not chosen yet';
    }

    public static function scheduleLabel(?int $days): string
    {
        return InvoiceScheduleBlock::CYCLES[$days ?? 0] ?? 'Not chosen yet';
    }
}
