<?php

namespace App\Filament\Client\Pages;

use App\Filament\Client\Pages\Concerns\ChecksShopAccess;
use App\Filament\Client\Shell\AllowanceMeter;
use App\Filament\Outcome;
use App\Lunar\Cart\ContractCart;
use App\Lunar\Storefront;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Override;

/**
 * One product of the contract: pictures, description, a size and colour choice, the stock, the
 * contract's price with GST, and what the signed-in person's allowance covers (worked out by
 * PayerSplit on the server, before anything goes in the cart). A product that is not in this
 * contract is not found. The variant and quantity come from the browser, but only as a request:
 * ContractCart checks the variant against the contract's catalogue and prices it on the server.
 */
class ProductPage extends Page
{
    use ChecksShopAccess;

    protected static ?string $title = 'Product';

    protected static bool $shouldRegisterNavigation = false;

    /** Any active member can look at a product; adding to the cart needs the order permission (ContractCart). */
    public static function canAccess(): bool
    {
        return self::me()?->isActive() === true;
    }

    #[Locked]
    public int $product = 0;

    public ?int $variantId = null;

    public int $quantity = 1;

    public ?int $imageId = null;

    /** The colour whose sizes are shown (Figma 33:259); null when the product has no colour option. */
    public ?string $colour = null;

    public static function getRoutePath(Panel $panel): string
    {
        return '/shop/products/{productId}';
    }

    public function mount(int $productId): void
    {
        $this->product = $productId;
        try {
            $found = app(Storefront::class)->product($productId);
        } catch (ModelNotFoundException) {
            abort(404);
        }

        $this->variantId = count($found['variants']) === 1 ? $found['variants'][0]['id'] : null;
        $this->colour = $found['variants'][0]['colour'] ?? null;

        // The size this person ordered last time is picked for them, when it can still be ordered.
        $last = app(Storefront::class)->lastOrdered($productId);
        $again = $last === null ? null : collect($found['variants'])->firstWhere('id', $last['variant']);

        if ($again !== null && $again['can_add']) {
            $this->variantId = $again['id'];
            $this->colour = $again['colour'];
        }

        $this->imageId = $found['images'][0] ?? null;
    }

    public function getTitle(): string
    {
        return app(Storefront::class)->product($this->product)['name'];
    }

    /** The page draws its own breadcrumbs and heading (Figma 33:211). */
    #[Override]
    public function getHeading(): string|Htmlable
    {
        return '';
    }

    public function getBreadcrumbs(): array
    {
        return [];
    }

    public function chooseVariant(int $variantId): void
    {
        // Only a size of this product counts; anything else the browser sends is dropped.
        $found = collect(app(Storefront::class)->product($this->product)['variants'])->firstWhere('id', $variantId);
        $this->variantId = $found === null ? null : $variantId;
    }

    public function chooseColour(string $colour): void
    {
        // Only a colour of this product counts; the chosen size is dropped when it is not in that colour.
        $variants = collect(app(Storefront::class)->product($this->product)['variants']);

        if ($variants->contains('colour', $colour)) {
            $this->colour = $colour;

            if (($variants->firstWhere('id', $this->variantId)['colour'] ?? null) !== $colour) {
                $this->variantId = null;
            }
        }
    }

    public function chooseImage(int $mediaId): void
    {
        $this->imageId = in_array($mediaId, app(Storefront::class)->product($this->product)['images'], true) ? $mediaId : $this->imageId;
    }

    public function step(int $by): void
    {
        $this->quantity = max(1, min(99, $this->quantity + $by));
    }

    public function addToCart(): void
    {
        $found = app(Storefront::class)->product($this->product);
        $chosen = collect($found['variants'])->firstWhere('id', $this->variantId);

        if ($chosen === null) {
            Notification::make()->warning()->title('Choose a size first')->send();

            return;
        }

        Outcome::run(
            fn () => app(ContractCart::class)->add((int) $chosen['id'], max(1, min(99, $this->quantity))),
            'Added to your cart',
        );
    }

    #[Override]
    public function content(Schema $schema): Schema
    {
        $shop = app(Storefront::class);
        $product = $shop->product($this->product);
        $chosen = collect($product['variants'])->firstWhere('id', $this->variantId);
        // Before a size is chosen the page shows the lowest price, and who would pay for it.
        $display = $chosen ?? collect($product['variants'])->where('can_add', true)->sortBy('cents')->first() ?? collect($product['variants'])->sortBy('cents')->first();
        $cover = $display === null ? null : $shop->cover((int) $display['id'], $this->quantity);
        $meter = $cover === null ? null : app(AllowanceMeter::class)->for(self::me());

        return $schema->components([View::make('filament.shop.product')->viewData([
            'product' => $product,
            'chosen' => $chosen,
            'display' => $display,
            'prices' => collect($product['variants'])->pluck('cents')->unique()->count(),
            'policy' => $shop->policy($product['id']),
            'last' => $shop->lastOrdered($product['id']),
            'firstName' => Str::before((string) self::me()?->user->name, ' '),
            'branch' => self::me()?->account?->name,
            'cover' => $cover,
            'meter' => $meter,
            'shopUrl' => Shop::getUrl(),
            'cartUrl' => CartPage::getUrl(),
        ])]);
    }
}
