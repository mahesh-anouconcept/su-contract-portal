<?php

namespace App\Orders;

use App\Allowances\AllowanceRules;
use App\Allowances\Allowances;
use App\Enums\Payer;
use App\Lunar\Models\ContractProduct;
use App\Models\AllowanceAccount;
use App\Models\AllowanceGroup;
use App\Models\ContractVersion;
use App\Models\Membership;

/**
 * Decides who pays each line of an order (plan, "Who pays each line"). The server decides: the
 * caller passes the items with server prices and the wearer, and anything the browser said about
 * a payer is never an input here.
 *
 * - An item that counts against an allowance group is employer-funded while the wearer's
 *   allowance lasts (never when the contract says the person pays everything). A quantity over what is left splits into a funded line and a rest line.
 * - A money limit (one group a contract, counted in cents, GST included) covers every product. Where an item also has an items group,
 *   both must have enough: whole units are funded while each unit fits in what is left of both.
 * - Past the limit, a contract that names an approver for it plans the rest as an over-the-limit line the company pays after approval.
 * - The rest is paid by the person's card if the contract allows card extras, by the employer if
 *   the contract says the employer pays everything, and otherwise the order is refused.
 * - An item with no allowance group is the person's, or the employer's under the same two rules.
 *
 * The plan is read without locks. OrderSubmission reserves the funded lines under the account
 * locks and refuses the order if someone else used the allowance in between.
 */
final class PayerSplit
{
    public const MAX_QUANTITY = 999;

    public function __construct(private readonly AllowanceRules $rules, private readonly Allowances $allowances) {}

    /**
     * @param  list<PricedItem>  $items
     * @return list<PlannedLine>
     */
    public function plan(Membership $wearer, array $items, ContractVersion $version): array
    {
        if ($items === []) {
            throw new OrderRefused('There is nothing in this order.');
        }

        $this->assertSoldByContract($items);
        $pays = OrderRules::whoPays($version);
        $overLimit = OrderRules::overLimitApprover($version) !== null;
        // The money limit applies only where the company pays up to a limit; it never limits "the company pays everything" or "each person pays".
        $moneyGroup = $pays['employer_pays_all'] || $pays['person_pays_all'] ? null : $this->rules->moneyGroup();
        $left = $this->allowanceLeft($wearer);
        $plan = [];

        foreach ($items as $item) {
            $this->assertItem($item);
            $itemsGroup = $this->rules->groupOfProduct($item->productId);
            $group = $itemsGroup ?? $moneyGroup;
            $funded = 0;
            $moneyBound = false;

            if ($group !== null && ! $pays['person_pays_all']) {
                $funded = $itemsGroup === null ? $item->quantity : min($item->quantity, $left[$itemsGroup] ?? 0);

                // Both limits apply together: whole units only, as many as the money left pays for.
                if ($moneyGroup !== null && $item->unitCents > 0) {
                    $byMoney = intdiv($left[$moneyGroup] ?? 0, $item->unitCents);
                    $moneyBound = $byMoney < $funded;
                    $funded = min($funded, $byMoney);
                }
            }

            $rest = $item->quantity - $funded;

            if ($funded > 0) {
                $itemsGroup === null || $left[$itemsGroup] -= $funded;
                $moneyGroup === null || $left[$moneyGroup] -= $funded * $item->unitCents;
                $plan[] = new PlannedLine($item->productId, $item->label, $funded, Payer::Employer, $group, $item->unitCents, $item->unitGstCents, $item->variantId, 'product', $item->taxPercent);
            }

            if ($rest > 0) {
                $plan[] = $this->restLine($item, $rest, $group, $funded, $pays, $overLimit, $moneyBound);
            }
        }

        return $plan;
    }

    /**
     * The totals of a plan or of saved lines, in cents, GST included.
     *
     * @param  list<PlannedLine>|list<PlacedLine>  $lines
     * @return array{employer_cents: int, card_cents: int, gst_cents: int}
     */
    public static function totals(array $lines): array
    {
        $totals = ['employer_cents' => 0, 'card_cents' => 0, 'gst_cents' => 0];

        foreach ($lines as $line) {
            $total = $line instanceof PlannedLine ? $line->lineTotalCents() : $line->lineTotalCents;
            $totals[$line->payer === Payer::Employer ? 'employer_cents' : 'card_cents'] += $total;
            $totals['gst_cents'] += $line instanceof PlannedLine ? $line->gstCents() : $line->gstCents;
        }

        return $totals;
    }

    /** @param  array{card_extras: bool, employer_pays_all: bool, person_pays_all: bool}  $pays */
    private function restLine(PricedItem $item, int $rest, ?int $group, int $funded, array $pays, bool $overLimit, bool $moneyBound): PlannedLine
    {
        if ($pays['employer_pays_all']) {
            return new PlannedLine($item->productId, $item->label, $rest, Payer::Employer, null, $item->unitCents, $item->unitGstCents, $item->variantId, 'product', $item->taxPercent);
        }

        // Over the limit, and the contract names who may approve that: the company pays it once the approver says yes (never the card).
        if ($overLimit && ! $pays['card_extras']) {
            return new PlannedLine($item->productId, $item->label, $rest, Payer::Employer, null, $item->unitCents, $item->unitGstCents, $item->variantId, 'product', $item->taxPercent, overLimit: true);
        }

        if (! $pays['card_extras']) {
            throw new OrderRefused($group === null
                ? "{$item->label} isn’t covered by an allowance, and this contract doesn’t allow paying by card. Remove it to continue."
                : ($moneyBound
                    ? "This is over your spending limit. Remove {$rest} {$item->label} to continue."
                    : "You have {$funded} left in your ".AllowanceGroup::query()->whereKey($group)->value('name')." allowance. Remove {$rest} {$item->label} to continue."));
        }

        return new PlannedLine($item->productId, $item->label, $rest, Payer::Employee, null, $item->unitCents, $item->unitGstCents, $item->variantId, 'product', $item->taxPercent);
    }

    /** @return array<int, int> group id => what is available now: units in an items group, cents in the money group */
    private function allowanceLeft(Membership $wearer): array
    {
        $left = [];

        foreach (AllowanceAccount::query()->where('membership_id', $wearer->getKey())->orderBy('id')->get() as $account) {
            $left[$account->allowance_group_id] = max(0, $this->allowances->available($account->getKey()));
        }

        return $left;
    }

    /** @param  list<PricedItem>  $items */
    private function assertSoldByContract(array $items): void
    {
        $ids = array_values(array_unique(array_map(fn (PricedItem $item): int => $item->productId, $items)));

        if (ContractProduct::query()->whereIn('product_id', $ids)->count() !== count($ids)) {
            throw new OrderRefused('An item in this order isn’t part of your contract.');
        }
    }

    private function assertItem(PricedItem $item): void
    {
        if ($item->quantity < 1 || $item->quantity > self::MAX_QUANTITY || $item->unitCents < 0 || $item->unitGstCents < 0 || $item->unitGstCents > $item->unitCents) {
            throw new OrderRefused('An item in this order has a quantity or price that isn’t allowed.');
        }
    }
}
