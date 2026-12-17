<?php

namespace App\Orders;

use App\Allowances\AllowanceRules;
use App\Allowances\Allowances;
use App\Auth\ClientAccess;
use App\Emails\OrderEmails;
use App\Enums\OrderState;
use App\Enums\Payer;
use App\Lunar\Models\ContractProduct;
use App\Models\ContractVersion;
use App\Models\Membership;
use App\Models\OrderDetail;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * Submits a placed order (13A calls it inside its checkout transaction, after saving the lines
 * PayerSplit planned). It does not trust the lines: it re-reads them, checks each is priced and
 * paid for as the rules say, computes the totals in cents, reserves the allowance for the funded
 * lines, resolves the approval mode from the order's pinned version, and moves the order on:
 * to awaiting payment if there are card lines, otherwise into approval (or straight to approved).
 * If anything is refused, the transaction rolls back and nothing changes. The order confirmation
 * email is queued here, after the commit.
 */
final class OrderSubmission
{
    public function __construct(
        private readonly ClientAccess $access,
        private readonly AllowanceRules $rules,
        private readonly OrderStates $states,
        private readonly PlacedLines $lines,
        private readonly Allowances $allowances,
        private readonly OrderApprovals $approvals,
        private readonly OrderEmails $emails,
        private readonly WhoMayOrder $whoMayOrder,
    ) {}

    public function submit(int $orderId, Membership $wearer): OrderDetail
    {
        return DB::transaction(function () use ($orderId, $wearer): OrderDetail {
            app(OrderingWindow::class)->lockAndAssertOpen(); // the contract row comes first (G2)
            $locked = $this->states->lock($orderId);
            $buyer = $this->signedInBuyer($wearer, $locked->version);

            if ($locked->state !== OrderState::Draft) {
                throw new OrderRefused('This order has already been submitted.');
            }

            $placed = $this->lines->ofOrder($orderId);
            $pays = OrderRules::whoPays($locked->version);
            $overLimitApprover = OrderRules::overLimitApprover($locked->version);
            $this->assertLines($placed, $wearer, $pays['employer_pays_all'], $pays['person_pays_all'], $overLimitApprover !== null);
            $totals = PayerSplit::totals($placed);

            if ($totals['card_cents'] > 0 && ! $pays['card_extras']) {
                throw new OrderRefused('This contract doesn’t allow paying by card.');
            }

            $funded = array_values(array_filter($placed, fn (PlacedLine $line): bool => $line->allowanceGroupId !== null));

            if ($funded !== []) {
                // Where the company pays up to a limit, a funded line also spends the contract's money limit (when it has one).
                $money = ! $pays['employer_pays_all'] && ! $pays['person_pays_all'] && $this->rules->moneyGroup() !== null;
                $this->allowances->reserveLines(array_map(fn (PlacedLine $line): array => [
                    'line' => $line->id, 'group' => (int) $line->allowanceGroupId, 'quantity' => $line->quantity, 'membership' => $wearer->getKey(), 'money' => $money,
                ], $funded));
            }

            $locked->forceFill([
                'buyer_membership_id' => $buyer->getKey(),
                'wearer_membership_id' => $wearer->getKey(),
                'employer_total_cents' => $totals['employer_cents'],
                'card_total_cents' => $totals['card_cents'],
                'gst_total_cents' => $totals['gst_cents'],
                'approval_mode' => OrderRules::approvalMode($locked->version),
                'submitted_at' => now(),
            ])->save();

            $actor = OrderActor::client($buyer);

            if ($totals['card_cents'] > 0) {
                $this->states->apply($locked, OrderState::AwaitingPayment, $actor, 'Submitted');
            } else {
                $this->approvals->start($locked, $actor, 'Submitted');
            }

            // Queued after the commit, so a refused or rolled-back order sends nothing.
            $this->emails->confirmation($locked);

            return $locked;
        });
    }

    /** The signed-in person is the buyer, and the order's pinned contract version lets them order for themselves or for the wearer. */
    private function signedInBuyer(Membership $wearer, ContractVersion $version): Membership
    {
        $buyer = $this->access->current();

        if ($buyer === null || ! $buyer->isActive()) {
            throw new AuthorizationException('You don’t have permission to do that.');
        }

        $this->whoMayOrder->assertMayOrder($buyer, $wearer, $version);

        return $buyer;
    }

    /** @param  list<PlacedLine>  $placed */
    private function assertLines(array $placed, Membership $wearer, bool $employerPaysAll, bool $personPaysAll, bool $overLimitAllowed): void
    {
        if ($placed === []) {
            throw new OrderRefused('There is nothing in this order.');
        }

        $products = array_values(array_unique(array_map(fn (PlacedLine $line): int => $line->productId, $placed)));

        if (ContractProduct::query()->whereIn('product_id', $products)->count() !== count($products)) {
            throw new OrderRefused('An item in this order isn’t part of your contract.');
        }

        foreach ($placed as $line) {
            // A line paid by the employer must come out of the allowance, unless the contract says the employer pays everything.
            // An over-the-limit line is the company's, with no allowance, and only where the contract names an approver for it.
            $employerOk = $line->payer !== Payer::Employer || (! $personPaysAll && ($line->allowanceGroupId !== null || $employerPaysAll || ($line->overLimit && $overLimitAllowed)));
            $groupOk = $line->allowanceGroupId === null || $line->allowanceGroupId === ($this->rules->groupOfProduct($line->productId) ?? $this->rules->moneyGroup());
            $overLimitOk = ! $line->overLimit || ($line->payer === Payer::Employer && $line->allowanceGroupId === null && $overLimitAllowed);
            $consistent = $line->membershipId === $wearer->getKey()
                && $line->quantity >= 1 && $line->unitCents >= 0
                && $line->lineTotalCents === $line->unitCents * $line->quantity
                && $line->gstCents >= 0 && $line->gstCents <= $line->lineTotalCents
                && ($line->allowanceGroupId === null || $line->payer === Payer::Employer)
                && $employerOk && $groupOk && $overLimitOk;

            if (! $consistent) {
                throw new OrderRefused('An order line doesn’t add up, so the order can’t be submitted.');
            }
        }
    }
}
