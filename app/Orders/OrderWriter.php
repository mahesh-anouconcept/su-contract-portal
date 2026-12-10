<?php

namespace App\Orders;

use App\ContractEngine\DeliveryChoice;
use App\Lunar\Models\Order;
use App\Lunar\Models\OrderAddress;
use App\Lunar\Models\OrderLine;
use App\Models\ContractVersion;
use App\Models\Membership;
use Lunar\Models\Channel;
use Lunar\Models\Country;
use Lunar\Models\ProductVariant;

/**
 * Writes the Lunar order, its typed lines and its two address copies from the lines PayerSplit
 * planned. Called only by Checkout, inside its transaction, so nothing here is saved on its own.
 *
 * Lunar's own create-order action is not used: it makes one order line per cart line, but a cart
 * line the allowance only partly covers becomes two lines with two payers. Every number comes
 * from the plan, which comes from the server's price (never from the browser). A unit price is GST
 * included; sub_total is the cents excluding GST and tax_total the GST, and an order's totals are
 * the sums of its lines (also a database CHECK on the order).
 */
final class OrderWriter
{
    /** The line type for a plan line today; decoration, freight and adjustment lines come with task 8's blocks. */
    public const PRODUCT = 'product';

    /**
     * @param  list<PlannedLine>  $plan
     * @param  array<string, string|null>  $billing  an order address (DeliveryChoice::toOrderAddress shape)
     */
    public function write(Membership $wearer, array $plan, ContractVersion $version, DeliveryChoice $delivery, array $billing): Order
    {
        $totals = PayerSplit::totals($plan);
        $gst = $totals['gst_cents'];
        $total = $totals['employer_cents'] + $totals['card_cents'];
        $channel = Channel::getDefault() ?? throw new OrderRefused('Ordering is not set up yet. Contact Southern Uniforms.');

        $order = new Order;
        $order->forceFill([
            'channel_id' => $channel->getKey(),
            'status' => 'placed',
            'sub_total' => $total - $gst,
            'tax_total' => $gst,
            'shipping_total' => 0,
            'discount_total' => 0,
            'total' => $total,
            'tax_breakdown' => $this->breakdown($plan),
            'currency_code' => 'AUD',
            'placed_at' => now(),
        ])->save();

        foreach ($plan as $planned) {
            $this->writeLine($order, $wearer, $planned, $version);
        }

        $this->writeAddress($order, $delivery->toOrderAddress(), 'shipping');
        $this->writeAddress($order, [...$billing, 'type' => 'billing'], 'billing');

        return $order;
    }

    /**
     * GST per rate actually charged, from the lines (the rate comes from the cart's pricing; a line
     * without one falls back to its GST share of the price).
     *
     * @param  list<PlannedLine>  $plan
     * @return list<array{description: string, identifier: string, percentage: float, total: int}>
     */
    private function breakdown(array $plan): array
    {
        $byRate = [];

        foreach ($plan as $planned) {
            $net = $planned->lineTotalCents() - $planned->gstCents();
            $rate = $planned->taxPercent ?? ($net > 0 ? round($planned->gstCents() / $net * 100, 2) : 0.0);
            $byRate[(string) $rate] = ($byRate[(string) $rate] ?? 0) + $planned->gstCents();
        }

        $breakdown = [];

        foreach ($byRate as $rate => $total) {
            $breakdown[] = ['description' => 'GST', 'identifier' => 'gst', 'percentage' => (float) $rate, 'total' => $total];
        }

        return $breakdown;
    }

    private function writeLine(Order $order, Membership $wearer, PlannedLine $planned, ContractVersion $version): void
    {
        $variant = $planned->variantId === null ? null : ProductVariant::query()->find($planned->variantId);
        $total = $planned->lineTotalCents();
        $gst = $planned->gstCents();

        $line = new OrderLine;
        $line->forceFill([
            'order_id' => $order->getKey(),
            'membership_id' => $wearer->getKey(),
            'line_type' => $planned->type,
            'product_id' => $planned->type === self::PRODUCT ? $planned->productId : null,
            'contract_version_id' => $version->getKey(),
            'payer' => $planned->payer->value,
            'allowance_group_id' => $planned->allowanceGroupId,
            'purchasable_type' => $variant?->getMorphClass(),
            'purchasable_id' => $variant?->getKey(),
            'type' => 'physical',
            'description' => $planned->label,
            'option' => $variant?->getOption(),
            'identifier' => $variant === null ? $planned->type : (string) $variant->sku,
            'unit_price' => $planned->unitCents,
            'unit_quantity' => 1,
            'quantity' => $planned->quantity,
            'sub_total' => $total - $gst,
            'discount_total' => 0,
            'tax_breakdown' => $this->breakdown([$planned]),
            'tax_total' => $gst,
            'total' => $total,
        ])->save();
    }

    /** @param  array<string, string|null>  $address */
    private function writeAddress(Order $order, array $address, string $type): void
    {
        $row = new OrderAddress;
        $row->forceFill([
            ...$address,
            'type' => $type,
            'order_id' => $order->getKey(),
            'country_id' => Country::query()->where('iso2', 'AU')->value('id'),
            'shipping_option' => $type === 'shipping' ? 'Contract delivery' : null,
        ])->save();
    }
}
