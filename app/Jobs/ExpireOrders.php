<?php

namespace App\Jobs;

use App\Enums\OrderState;
use App\Jobs\Middleware\WithContractContext;
use App\Models\OrderApproval;
use App\Models\OrderDetail;
use App\Orders\OrderApprovals;
use App\Orders\OrderExits;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;

/**
 * The hourly order expiry for one contract: approval steps past their time move their order to
 * approval_expired (release and refund). Orders waiting for payment are not handled here: task
 * 14's one-minute sweep (App\Payments\StalePaymentSweep) owns them. Each order is handled in its own transaction under its row lock, so an approval racing an
 * expiry is decided by whichever takes the lock first. At most BATCH per run; if
 * there may be more, the job queues itself again.
 */
class ExpireOrders implements ContractScopedJob, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public const BATCH = 100;

    public int $timeout = 45;

    public function __construct(private readonly int $contractId) {}

    public function contractId(): int
    {
        return $this->contractId;
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [app(WithContractContext::class)];
    }

    public function handle(OrderExits $exits): void
    {
        // Client steps waiting on someone who may not decide them (only the main admin does) go to Southern Uniforms; audited, each under its order lock.
        DB::transaction(fn () => app(OrderApprovals::class)->rerouteAllWithoutApprover());

        $changed = 0;

        $overdue = OrderDetail::query()->where('state', OrderState::AwaitingApproval)
            ->whereHas('approvals', fn ($steps) => $steps->where('decision', OrderApproval::PENDING)->where('expires_at', '<=', now()))
            ->orderBy('id')->limit(self::BATCH)->pluck('order_id');

        foreach ($overdue as $orderId) {
            $changed += $exits->expireApproval((int) $orderId) ? 1 : 0;
        }

        // Every order handled leaves its state, so the next run sees new ones; stop if nothing changed.
        if ($changed > 0 && $overdue->count() >= self::BATCH) {
            self::dispatch($this->contractId);
        }
    }
}
