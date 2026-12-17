<?php

namespace App\Filament\Staff;

use App\Filament\Outcome;
use App\Lunar\Models\Product;
use App\Lunar\Staff\ContractPriceGridInput;
use App\Lunar\Staff\QuickProduct;
use Closure;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Lunar\Admin\Models\Staff;

/**
 * The one "Quick add product" action: a name, a SKU and a base price. The Products page and the Products and prices step of a contract
 * both use it. It saves through App\Lunar\Staff\QuickProduct (the audited writers; the product-create permission is checked again there).
 */
final class QuickAddProduct
{
    /** @param  Closure(Product): void|null  $after  runs with the new product once it is saved */
    public static function make(?Closure $after = null): Action
    {
        return Action::make('quickAddProduct')
            ->label('Add a product')->icon('heroicon-m-bolt')->color('gray')
            ->visible(fn (): bool => self::allowed())
            ->modalHeading('Add a product')->modalSubmitActionLabel('Add product')
            ->schema([
                TextInput::make('name')->label('Name')->required()->maxLength(255),
                TextInput::make('sku')->label('SKU (same as ShipStation)')->required()->maxLength(255)->placeholder('e.g. ST-130'),
                TextInput::make('care')->label('Care instructions')->maxLength(5000)->default('Wash at 60°C'),
                TextInput::make('price')->label('Catalogue price (inc GST)')->required()->prefix('$')->inputMode('decimal')->placeholder('0.00')
                    ->hintIcon('heroicon-o-information-circle', tooltip: 'In dollars, up to two decimals. Colour, sizes and images are added on the product afterwards.'),
            ])
            ->action(function (array $data) use ($after): void {
                $product = null;
                $saved = Outcome::run(function () use ($data, &$product): void {
                    $product = app(QuickProduct::class)->create((string) $data['name'], (string) $data['sku'], ContractPriceGridInput::price($data['price']), (string) ($data['care'] ?? ''));
                }, 'Product added');

                $saved && $product instanceof Product && $after !== null && $after($product);
            });
    }

    private static function allowed(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof Staff && $user->can('Create:Product');
    }
}
