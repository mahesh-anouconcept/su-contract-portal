<?php

namespace App\Orders;

use App\ContractEngine\ContractDates;
use App\ContractEngine\ContractVersions;
use App\ContractEngine\TimeWindows;
use App\Enums\ContractStatus;
use App\Models\Contract;
use App\Models\ContractVersion;
use App\Support\ContractContext;
use Carbon\CarbonImmutable;

/**
 * Task G2: may the current contract take new orders today? One rule, read by the ordering gate
 * (WhoMayOrder), the cart and the client banner, so no entry point can skip it.
 *
 * Dates are Australia/Sydney calendar dates, read from the LIVE version (ContractDates). The contract opens on the
 * first version's effective date. `ends_on` (the Contract dates block's `ends_on` in the live version) is the last day orders are taken: the contract is closed from the next
 * Sydney day, even before the daily sweep (ContractLifecycle) has moved it to Ended. Signing in is not affected by
 * a start date or a pause.
 *
 * The live version is looked up once per contract and Sydney day for as long as the container keeps this object (it scopes
 * this class); publishing a version clears it.
 */
final class OrderingWindow
{
    public const PAUSED = 'Ordering is paused for this contract. Contact Southern Uniforms.';

    public const ENDED = 'This contract has ended, so new orders can’t be placed.';

    /** @var array<string, array{live: ContractVersion|null, opens: CarbonImmutable|null}> What was looked up; kept while the container keeps this scoped object */
    private array $memo = [];

    public function __construct(private readonly ContractContext $context) {}

    /** Forget what was looked up (a new version was published). */
    public function forget(): void
    {
        $this->memo = [];
    }

    /** The plain reason new orders are refused right now, or null when ordering is open. */
    public function closedReason(?CarbonImmutable $now = null): ?string
    {
        return $this->context->has() ? $this->reasonFor($this->context->contract(), $now) : null;
    }

    public function reasonFor(Contract $contract, ?CarbonImmutable $now = null): ?string
    {
        $today = self::today($now);
        ['live' => $live, 'opens' => $opens] = $this->lookup($contract, $now, $today);
        $ends = ContractDates::endsOn($live);

        return match (true) {
            $contract->status === ContractStatus::Suspended => self::PAUSED,
            $contract->status === ContractStatus::Ended, $ends !== null && $today > $ends => self::ENDED,
            $live === null && $opens !== null => 'Ordering opens on '.$opens->format('d/m/Y'),
            default => null,
        };
    }

    /**
     * First statement of an order's transaction: locks the current contract's row (shared, so orders run side by side
     * but never alongside "End now", which takes the same row for write) and checks the window against that fresh row,
     * not the copy loaded earlier in the call. An order that began before the contract ended is refused here, or it is committed
     * first and cancelled by the sweep that follows "End now".
     *
     * @throws OrderRefused
     */
    public function lockAndAssertOpen(): Contract
    {
        $contract = Contract::query()->whereKey($this->context->id())->sharedLock()->firstOrFail();
        $reason = $this->reasonFor($contract);

        if ($reason !== null) {
            throw new OrderRefused($reason);
        }

        return $contract;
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
        $closed = $this->reasonFor($contract);
        $ends = ContractDates::endsOn($this->lookup($contract, null, self::today(null))['live']);

        return match (true) {
            $closed !== null => ['tone' => 'warning', 'text' => $closed],
            $contract->status === ContractStatus::Ending && $ends !== null => ['tone' => 'info', 'text' => 'This contract ends on '.CarbonImmutable::parse($ends)->format('d/m/Y')],
            default => null,
        };
    }

    private static function today(?CarbonImmutable $now): string
    {
        return ($now ?? CarbonImmutable::now(TimeWindows::ZONE))->setTimezone(TimeWindows::ZONE)->toDateString();
    }

    /**
     * The live version, and (while none is live yet) the day the first version starts. Remembered when `$now` is the real time.
     *
     * @return array{live: ContractVersion|null, opens: CarbonImmutable|null}
     */
    private function lookup(Contract $contract, ?CarbonImmutable $now, string $today): array
    {
        $key = $contract->getKey().'|'.$today;

        if ($now === null && isset($this->memo[$key])) {
            return $this->memo[$key];
        }

        $found = $this->context->run($contract, function () use ($now): array {
            $live = app(ContractVersions::class)->live($now);

            return ['live' => $live, 'opens' => $live === null ? ContractVersion::query()->orderBy('number')->first()?->effective_from->toImmutable()->setTimezone(TimeWindows::ZONE) : null];
        });

        return $now === null ? $this->memo[$key] = $found : $found;
    }
}
