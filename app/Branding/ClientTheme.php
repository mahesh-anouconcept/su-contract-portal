<?php

namespace App\Branding;

use App\Models\Contract;
use Filament\Support\Colors\ColorManager;
use Filament\Support\Facades\FilamentColor;

/**
 * Applies a contract's brand colours to the client panel for the current request. Only colours
 * that pass the strict #RRGGBB check in ContractBrand are ever registered.
 */
final class ClientTheme
{
    public function apply(Contract $contract): ContractBrand
    {
        $brand = ContractBrand::for($contract);

        $colours = ['primary' => $brand->primary];

        if ($brand->accent !== null) {
            $colours['info'] = $brand->accent;
        }

        // Filament caches its palette on first use and ignores later registrations, and keeps
        // every FilamentColor::register() for later requests. A fresh manager (it re-runs the
        // panel's own registrations) with this contract's colours added directly makes the
        // colours exactly this contract's, whatever was rendered before.
        app()->forgetInstance(ColorManager::class);
        FilamentColor::clearResolvedInstance(ColorManager::class);
        app(ColorManager::class)->register($colours);

        return $brand;
    }
}
