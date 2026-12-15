<?php

namespace App\Orders;

use App\ContractEngine\ContractDates;
use App\ContractEngine\TimeWindows;
use App\Enums\ContractStatus;
use App\Models\Contract;
use App\Support\ContractContext;
use Carbon\CarbonImmutable;

/**
 * Task G2: may the current contract take new orders today? One rule, read by the ordering gate
 * (WhoMayOrder), the cart and the client banner, so no entry point can skip it.
 *
 * Dates are Australia/Sydney calendar dates. `ends_on` (from the live version, ContractDates) is the last day orders are taken: the
 * contract is closed from the next Sydney day, even before the daily sweep (ContractLifecycle)
 * has moved it to Ended. Signing in is not affected by the start date or by a pause.
 */
final class OrderingWindow
{
    public const PAUSED = 'Ordering is paused for this contract. Contact Southern Uniforms.';

    public const ENDED = 'This contract has ended, so new orders can’t be placed.';

    public function __construct(private readonly ContractContext $context) {}

    /** The plain reason new orders are refused right now, or null when ordering is open. */
    public function closedReason(?CarbonImmutable $now = null): ?string
    {
        return $this->context->has() ? self::reasonFor($this->context->contract(), $now) : null;
    }

    public static function reasonFor(Contract $contract, ?CarbonImmutable $now = null): ?string
    {
        $today = ($now ?? CarbonImmutable::now(TimeWindows::ZONE))->setTimezone(TimeWindows::ZONE)->toDateString();
        ['starts_on' => $starts, 'ends_on' => $ends] = ContractDates::of($contract, $now);

        return match (true) {
            $contract->status === ContractStatus::Suspended => self::PAUSED,
            $contract->status === ContractStatus::Ended, $ends !== null && $today > $ends => self::ENDED,
            $starts !== null && $today < $starts => 'Ordering opens on '.CarbonImmutable::parse($starts)->format('d/m/Y'),
            default => null,
        };
    }

    /** @throws OrderRefused */
    public function assertOpen(): void
    {
        $reason = $this->closedReason();

        if ($reason !== null) {
            throw new OrderRefused($reason);
        }
    }

    /**
     * The notice every client page shows: why ordering is closed, or that the contract is ending.
     *
     * @return array{tone: string, text: string}|null
     */
    public function banner(): ?array
    {
        if (! $this->context->has()) {
            return null;
        }

        $contract = $this->context->contract();
        $closed = self::reasonFor($contract);

        return match (true) {
            $closed !== null => ['tone' => 'warning', 'text' => $closed],
            $contract->status === ContractStatus::Ending && ($ends = ContractDates::of($contract)['ends_on']) !== null => ['tone' => 'info', 'text' => 'This contract ends on '.CarbonImmutable::parse($ends)->format('d/m/Y')],
            default => null,
        };
    }
}
