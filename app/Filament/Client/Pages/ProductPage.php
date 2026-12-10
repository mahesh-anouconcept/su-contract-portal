<?php

namespace App\Filament\Client\Pages;

use App\Filament\Client\Pages\Concerns\ChecksShopAccess;
use App\Filament\Outcome;
use App\Lunar\Cart\ContractCart;
use App\Lunar\Storefront;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\ModelNotFoundException;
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
        $this->imageId = $found['images'][0] ?? null;
    }

    public function getTitle(): string
    {
        return app(Storefront::class)->product($this->product)['name'];
    }

    public function getBreadcrumbs(): array
    {
        return [Shop::getUrl() => 'Shop'];
    }

    public function chooseVariant(int $variantId): void
    {
        // Only a size of this product counts; anything else the browser sends is dropped.
        $found = collect(app(Storefront::class)->product($this->product)['variants'])->firstWhere('id', $variantId);
        $this->variantId = $found === null ? null : $variantId;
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

    protected function getHeaderActions(): array
    {
        return [Action::make('cart')->label('View cart')->icon('heroicon-m-shopping-cart')->color('gray')->url(CartPage::getUrl())];
    }

    #[Override]
    public function content(Schema $schema): Schema
    {
        $shop = app(Storefront::class);
        $product = $shop->product($this->product);
        $chosen = collect($product['variants'])->firstWhere('id', $this->variantId);
        $cover = $chosen === null ? null : $shop->cover((int) $chosen['id'], $this->quantity);

        return $schema->components([View::make('filament.shop.product')->viewData([
            'product' => $product,
            'chosen' => $chosen,
            'cover' => $cover,
        ])]);
    }
}
