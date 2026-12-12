<?php

namespace App\Filament\Client\Pages;

use App\Enums\Payer;
use App\Filament\Client\Pages\Concerns\ChecksShopAccess;
use App\Filament\Outcome;
use App\Lunar\Cart\ContractCart;
use App\Lunar\Models\Cart;
use App\Lunar\Models\CartLine;
use App\Orders\Checkout;
use App\Orders\OrderRefused;
use App\Orders\OrderSummary;
use App\Orders\PayerSplit;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Lunar\Models\Product;
use Lunar\Models\ProductVariant;
use Override;

/**
 * "My cart": the lines, each re-priced on the server, with what the allowance covers and what the
 * person pays. Quantity changes and removals go through ContractCart, which checks the line is in
 * this person's own cart; every change re-prices. A line the contract no longer sells or prices
 * is shown with the reason and blocks checkout until it is removed.
 */
class CartPage extends Page
{
    use ChecksShopAccess;

    protected static ?string $slug = 'cart';

    protected static ?string $title = 'My cart';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-shopping-cart';

    protected static ?int $navigationSort = 2;

    public static function getNavigationBadge(): ?string
    {
        if (! self::canAccess()) {
            return null;
        }

        $count = (int) app(ContractCart::class)->view()?->lines->sum('quantity');

        return $count > 0 ? (string) $count : null;
    }

    public function setQuantity(int $lineId, int $quantity): void
    {
        Outcome::run(fn () => app(ContractCart::class)->setQuantity($lineId, max(1, min(PayerSplit::MAX_QUANTITY, $quantity))), 'Cart updated');
    }

    public function remove(int $lineId): void
    {
        try {
            Outcome::run(fn () => app(ContractCart::class)->remove($lineId), 'Removed from your cart');
        } catch (ModelNotFoundException) {
            // Already gone (another tab, or a double click): the page shows the current cart.
        }
    }

    /** The page draws its own heading (the cart card of Figma 33:379). */
    #[Override]
    public function getHeading(): string|Htmlable
    {
        return '';
    }

    #[Override]
    public function content(Schema $schema): Schema
    {
        $cart = app(ContractCart::class)->view();

        return $schema->components([View::make('filament.shop.cart')->viewData($this->viewData($cart))]);
    }

    /**
     * @return array<string, mixed>
     */
    private function viewData(?Cart $cart): array
    {
        $me = self::me();
        $lines = [];
        $problem = null;
        $covered = [];
        $paid = [];
        $totals = null;

        foreach ($cart->lines ?? [] as $line) {
            if (! $line instanceof CartLine) {
                continue;
            }

            $variant = $line->purchasable;
            $lines[] = [
                'id' => $line->id,
                'name' => $variant instanceof ProductVariant ? self::label($variant) : 'Item',
                'quantity' => (int) $line->quantity,
                'unit' => OrderSummary::dollars((int) $line->unitPriceInclTax->value),
                'total' => OrderSummary::dollars((int) $line->unitPriceInclTax->value * (int) $line->quantity),
                'product' => $variant instanceof ProductVariant ? (int) $variant->product_id : null,
            ];
        }

        $stale = array_map(fn (CartLine $line): array => [
            'id' => $line->id,
            'name' => $line->purchasable instanceof ProductVariant ? self::label($line->purchasable) : 'An item',
            'reason' => (string) $line->unavailableReason,
        ], $cart->unavailableLines ?? []);

        if ($cart !== null && $lines !== [] && $stale === [] && $me !== null) {
            try {
                $plan = app(Checkout::class)->planFor($cart, $me);
                $totals = PayerSplit::totals($plan);

                foreach ($plan as $planned) {
                    $row = ['name' => $planned->label, 'quantity' => $planned->quantity, 'total' => OrderSummary::dollars($planned->lineTotalCents())];
                    $planned->payer === Payer::Employer ? $covered[] = $row : $paid[] = $row;
                }
            } catch (OrderRefused $refused) {
                $problem = $refused->getMessage();
            }
        }

        return [
            'lines' => $lines,
            'stale' => $stale,
            'covered' => $covered,
            'paid' => $paid,
            'problem' => $problem,
            'rawTotals' => $totals,
            'totals' => $totals === null ? null : [
                'employer' => OrderSummary::dollars($totals['employer_cents']),
                'card' => OrderSummary::dollars($totals['card_cents']),
                'gst' => OrderSummary::dollars($totals['gst_cents']),
                'all' => OrderSummary::dollars($totals['employer_cents'] + $totals['card_cents']),
            ],
            'canCheckout' => $lines !== [] && $stale === [] && $problem === null,
            'shopUrl' => Shop::getUrl(),
            'checkoutUrl' => CheckoutPage::getUrl(),
        ];
    }

    private static function label(ProductVariant $variant): string
    {
        $product = $variant->product;
        $name = $product instanceof Product ? (string) ($product->translateAttribute('name') ?? 'Item') : 'Item';
        $option = $variant->getOption();

        return $option === '' ? $name : "{$name} ({$option})";
    }
}
