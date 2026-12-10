<?php

namespace App\Payments;

use App\Models\Contract;
use App\Models\StripeEvent;
use App\Settings\Integrations;
use App\Support\ContractContext;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Stripe\Event;
use Stripe\StripeClient;

/**
 * Processes one verified Stripe event, once. One database transaction holds the claim on the
 * event id, the order or refund changes and the outcome, so a failure undoes all of it and Stripe
 * retries. A repeat delivery finds the claimed id and changes nothing. An event the order is not
 * ready for (out of order) changes nothing either: the confirmer and the reconciler only allow
 * the permitted moves.
 */
final class StripeEventProcessor
{
    public function __construct(
        private StripeClient $stripe,
        private PaymentConfirmer $confirmer,
        private RefundReconciler $reconciler,
        private ContractContext $context,
        private Integrations $integrations,
    ) {}

    /** @return bool true when this call processed the event, false when it was already processed */
    public function handle(Event $event): bool
    {
        return DB::transaction(function () use ($event): bool {
            // A second delivery of the same id waits here for the first to commit, then inserts nothing.
            $claimed = StripeEvent::query()->insertOrIgnore([[
                'stripe_event_id' => $event->id,
                'type' => $event->type,
                'outcome' => 'received',
                'created_at' => now(),
                'updated_at' => now(),
            ]]);

            if ($claimed === 0) {
                return false;
            }

            $outcome = $this->outcome($event);

            StripeEvent::query()->where('stripe_event_id', $event->id)->firstOrFail()->update(['outcome' => $outcome]);

            return true;
        });
    }

    private function outcome(Event $event): string
    {
        // A test event never changes a live site's orders, and a live event never changes a test site's.
        if ((bool) ($event->livemode ?? false) !== ($this->integrations->stripeMode() === 'live')) {
            Log::warning('Stripe event ignored: its livemode differs from the configured mode.', ['event' => $event->id, 'type' => $event->type]);

            return 'ignored:livemode_mismatch';
        }

        /** @var array<string, mixed> $object */
        $object = $event->data->object->toArray();

        return match ($event->type) {
            'payment_intent.succeeded' => $this->intentSucceeded($object),
            'payment_intent.payment_failed', 'payment_intent.canceled' => 'noted:order_stays_awaiting_payment',
            'charge.refunded' => $this->chargeRefunded($object),
            'refund.updated', 'refund.failed' => $this->inContract($object['metadata'] ?? [], fn () => $this->reconciler->apply($object)),
            default => 'ignored:type',
        };
    }

    /** @param  array<string, mixed>  $intent */
    private function intentSucceeded(array $intent): string
    {
        $orderId = $intent['metadata']['order_id'] ?? null;

        if (! is_string($orderId) || ! ctype_digit($orderId)) {
            return 'ignored:no_order_reference';
        }

        return $this->inContract($intent['metadata'], fn () => $this->confirmer->confirm(
            (int) $orderId,
            (string) $intent['id'],
            (int) ($intent['amount_received'] ?? 0),
            (string) ($intent['currency'] ?? ''),
        ));
    }

    /**
     * A charge's own refund list is not trusted: the intent is read from Stripe, and each of its
     * refunds is matched by its own metadata.
     *
     * @param  array<string, mixed>  $charge
     */
    private function chargeRefunded(array $charge): string
    {
        $intentId = $charge['payment_intent'] ?? null;

        if (! is_string($intentId)) {
            return 'ignored:no_payment_intent';
        }

        $intent = $this->stripe->paymentIntents->retrieve($intentId)->toArray();

        $outcomes = $this->inContract($intent['metadata'] ?? [], function () use ($intentId): string {
            $outcomes = [];
            foreach ($this->stripe->refunds->all(['payment_intent' => $intentId, 'limit' => 100])->autoPagingIterator() as $refund) {
                $outcomes[] = $this->reconciler->apply($refund->toArray());
            }

            return implode(',', array_unique($outcomes));
        });

        return mb_substr($outcomes === '' ? 'ignored:no_refunds' : $outcomes, 0, 250);
    }

    /**
     * Runs the callback inside the contract named in the object's metadata.
     *
     * @param  array<string, mixed>  $metadata
     * @param  Closure(): string  $callback
     */
    private function inContract(array $metadata, Closure $callback): string
    {
        $contractId = $metadata['contract_id'] ?? null;
        $contract = is_string($contractId) && ctype_digit($contractId) ? Contract::query()->find((int) $contractId) : null;

        if ($contract === null) {
            return 'ignored:unknown_contract';
        }

        return $this->context->run($contract, $callback);
    }
}
