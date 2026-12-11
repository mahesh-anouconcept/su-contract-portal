<?php

namespace App\Enums;

/**
 * Where an order is in its life, with the only moves it may make (Task 12B, plus the two Task 16
 * adds). The map is the whole rulebook: OrderStates refuses any other move, and a test walks every
 * pair. The spatie/laravel-model-states package the owner chose needs PHP 8.4 (or Laravel 12), so
 * this enum is the plan's fallback transition table.
 */
enum OrderState: string
{
    case Draft = 'draft';
    case AwaitingPayment = 'awaiting_payment';
    case AwaitingApproval = 'awaiting_approval';
    case Approved = 'approved';
    case SentToShipstation = 'sent_to_shipstation';
    case PartiallyShipped = 'partially_shipped';
    case Shipped = 'shipped';
    case Delivered = 'delivered';
    case Rejected = 'rejected';
    case ApprovalExpired = 'approval_expired';
    case PaymentExpired = 'payment_expired';
    case Cancelled = 'cancelled';

    /** @return list<self> every state this one may move to */
    public function allowedNext(): array
    {
        return match ($this) {
            self::Draft => [self::AwaitingPayment, self::AwaitingApproval, self::Approved],
            self::AwaitingPayment => [self::AwaitingApproval, self::Approved, self::PaymentExpired, self::Cancelled],
            self::AwaitingApproval => [self::Approved, self::Rejected, self::ApprovalExpired, self::Cancelled],
            self::Approved => [self::SentToShipstation, self::AwaitingApproval, self::Cancelled],
            self::SentToShipstation => [self::PartiallyShipped, self::Shipped, self::Approved],
            self::PartiallyShipped => [self::Shipped], // the rest is cancelled through OrderExits::cancelRest, which ends in Shipped
            self::Shipped => [self::Delivered],
            self::Delivered, self::Rejected, self::ApprovalExpired, self::PaymentExpired, self::Cancelled => [],
        };
    }

    public function canMoveTo(self $next): bool
    {
        return in_array($next, $this->allowedNext(), true);
    }

    /** The exits that end an order without it shipping in full: they release allowance and refund. */
    public function isSideExit(): bool
    {
        return in_array($this, [self::Rejected, self::ApprovalExpired, self::PaymentExpired, self::Cancelled], true);
    }

    /**
     * The heading the orders desk groups this state under in its status filter. Every case answers,
     * so a state another task adds appears in the filter on its own (a test walks every case).
     */
    public function group(): string
    {
        return match ($this) {
            self::Draft, self::AwaitingPayment, self::AwaitingApproval => 'Waiting',
            self::Approved, self::SentToShipstation => 'Being packed',
            self::PartiallyShipped, self::Shipped => 'In transit',
            self::Delivered => 'Delivered',
            self::Rejected, self::ApprovalExpired, self::PaymentExpired, self::Cancelled => 'Ended',
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Draft',
            self::AwaitingPayment => 'Waiting for payment',
            self::AwaitingApproval => 'Waiting for approval',
            self::Approved => 'Approved',
            self::SentToShipstation => 'Sent to be packed',
            self::PartiallyShipped => 'Partly shipped',
            self::Shipped => 'Shipped',
            self::Delivered => 'Delivered',
            self::Rejected => 'Rejected',
            self::ApprovalExpired => 'Approval expired',
            self::PaymentExpired => 'Payment expired',
            self::Cancelled => 'Cancelled',
        };
    }

    /** The Filament badge colour for this state. The one map every screen uses. */
    public function color(): string
    {
        return match ($this) {
            self::Draft, self::Cancelled => 'gray',
            self::AwaitingPayment, self::AwaitingApproval, self::ApprovalExpired, self::PaymentExpired => 'warning',
            self::Approved, self::SentToShipstation => 'info',
            self::PartiallyShipped, self::Shipped => 'primary',
            self::Delivered => 'success',
            self::Rejected => 'danger',
        };
    }
}
