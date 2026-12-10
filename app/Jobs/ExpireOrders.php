<?php

namespace App\Jobs;

use App\Enums\OrderState;
use App\Jobs\Middleware\WithContractContext;
use App\Models\OrderApproval;
use App\Models\OrderDetail;
use App\Orders\CheckoutSessions;
use App\Orders\OrderExits;
use App\Orders\OrderPayments;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * The hourly order expiry for one contract (plan, "Approvals" and revision 1, point 7):
 * 1. approval steps past their time move their order to approval_expired (release and refund);
 * 2. orders still waiting for payment after 70 minutes are checked with Stripe: paid ones are
 *    recorded as paid, the rest expire (in case the expiry webhook was missed).
 * Each order is handled in its own transaction under its row lock, so an approval racing an
 * expiry is decided by whichever takes the lock first. At most BATCH of each kind per run; if
 * there may be more, the job queues itself again.
 */
class ExpireOrders implements ContractScopedJob, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public const BATCH = 100;

    public const STALE_PAYMENT_MINUTES = 70;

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

    public function handle(OrderExits $exits, OrderPayments $payments, CheckoutSessions $sessions): void
    {
        $changed = 0;

        $overdue = OrderDetail::query()->where('state', OrderState::AwaitingApproval)
            ->whereHas('approvals', fn ($steps) => $steps->where('decision', OrderApproval::PENDING)->where('expires_at', '<=', now()))
            ->orderBy('id')->limit(self::BATCH)->pluck('order_id');

        foreach ($overdue as $orderId) {
            $changed += $exits->expireApproval((int) $orderId) ? 1 : 0;
        }

        $stale = OrderDetail::query()->where('state', OrderState::AwaitingPayment)
            ->where('submitted_at', '<=', now()->subMinutes(self::STALE_PAYMENT_MINUTES))
            ->orderBy('id')->limit(self::BATCH)->pluck('order_id');

        foreach ($stale as $orderId) {
            $paid = $sessions->statusOf((int) $orderId) === 'paid';
            $changed += ($paid ? $payments->received((int) $orderId) : $exits->expirePayment((int) $orderId)) ? 1 : 0;
        }

        // Every order handled leaves its state, so the next run sees new ones; stop if nothing changed.
        if ($changed > 0 && ($overdue->count() >= self::BATCH || $stale->count() >= self::BATCH)) {
            self::dispatch($this->contractId);
        }
    }
}
