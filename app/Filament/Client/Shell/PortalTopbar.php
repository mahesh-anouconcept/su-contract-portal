<?php

namespace App\Filament\Client\Shell;

use App\Auth\ClientAccess;
use App\Branding\ContractBrand;
use App\Filament\Client\Pages\CartPage;
use App\Filament\Client\Pages\Shop;
use App\Lunar\Cart\ContractCart;
use App\Support\ContractContext;
use Filament\Livewire\Topbar;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Str;
use Override;

/**
 * The portal's top bar (Figma 33:3): the contract's brand slot, the menu the person may use, search,
 * the cart and the signed-in person. The menu is Filament's own navigation, so every item is
 * already filtered by the page's canAccess(); nothing is listed that the person cannot open.
 */
class PortalTopbar extends Topbar
{
    #[Override]
    public function render(): View
    {
        $me = app(ClientAccess::class)->current();
        $name = (string) ($me?->user->name ?? filament()->getUserName(filament()->auth()->user()));
        $initials = Str::of($name)->explode(' ')->filter()->map(fn (string $part): string => Str::upper(Str::substr($part, 0, 1)))->take(2)->implode('');

        $items = collect(filament()->getNavigation())->flatMap(fn ($group) => $group->getItems())->reject(fn ($item): bool => $item->getLabel() === 'My cart');
        $inline = ['Shop', 'My orders', 'Returns'];
        $brand = ContractBrand::for(app(ContractContext::class)->contract());

        return view('filament.client.topbar', [
            'brand' => $brand,
            'logoUrl' => $brand->logoPath === null ? null : route('brand.logo', ['v' => substr(sha1($brand->logoPath), 0, 10)]),
            'navigation' => $items->filter(fn ($item): bool => in_array($item->getLabel(), $inline, true))->values()->all(),
            'more' => $items->reject(fn ($item): bool => in_array($item->getLabel(), $inline, true))->values()->all(),
            'initials' => $initials,
            'name' => $name,
            'role' => trim(($me?->role->name ?? '').(($me?->account->name ?? '') === '' ? '' : ' · '.$me->account->name), ' ·'),
            'shopFlow' => request()->routeIs('filament.portal.pages.cart', 'filament.portal.pages.checkout', 'filament.portal.pages.product-page'),
            'cartCount' => $this->cartCount(),
            'cartUrl' => CartPage::getUrl(),
            'shopUrl' => Shop::getUrl(),
        ]);
    }

    /** Items in this person's cart; 0 when they may not shop or the cart refuses them. */
    private function cartCount(): int
    {
        if (! Shop::canAccess()) {
            return 0;
        }

        try {
            return (int) app(ContractCart::class)->view()?->lines->sum('quantity');
        } catch (AuthorizationException) {
            return 0;
        }
    }
}
