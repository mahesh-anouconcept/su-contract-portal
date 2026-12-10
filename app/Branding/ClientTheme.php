<?php

namespace App\Branding;

use App\Models\Contract;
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

        FilamentColor::register($colours);

        return $brand;
    }
}
