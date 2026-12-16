<?php

namespace App\Filament\Staff\Navigation;

use App\Auth\StaffContracts;
use App\Auth\StaffPins;
use App\Branding\SignInBrand;
use App\Enums\ContractStatus;
use App\Filament\Staff\Pages\ContractEditor;
use App\Filament\Staff\Pages\ContractHub;
use App\Filament\Staff\Pages\ContractList;
use App\Models\Contract;
use App\Support\ContractColour;

/**
 * What the Figma sidebar shows besides the menu: the person's pinned contracts (only ones they may still see)
 * and the "Preview a client portal" picker. The picker lists only contracts the person may see, and each link is
 * the contract's own signed sign-in address, so it never skips a client sign-in or an act-on-behalf step-up.
 */
final class SidebarExtras
{
    /**
     * @return list<array{name: string, url: string, colour: string}>
     */
    public static function pins(): array
    {
        if (! ContractHub::canAccess()) {
            return [];
        }

        return app(StaffPins::class)->contracts()
            ->map(fn ($contract): array => ['name' => $contract->name, 'url' => ContractHub::getUrl(['contract' => $contract->slug]), 'colour' => ContractColour::hex((int) $contract->id)])->all();
    }

    /**
     * @return list<array{name: string, url: string, colour: string}>
     */
    public static function previews(): array
    {
        if (! ContractHub::canAccess()) {
            return [];
        }

        return StaffContracts::query()->where('status', '!=', ContractStatus::Archived)->orderBy('name')->get()
            ->map(fn ($contract): array => ['name' => $contract->name, 'url' => (string) SignInBrand::signInUrl($contract), 'colour' => ContractColour::hex((int) $contract->id)])
            ->filter(fn (array $row): bool => $row['url'] !== '')->values()->all();
    }

    /**
     * Where the sidebar's "Preview a client portal" card goes: the current contract's preview (its sign-in link, or the
     * editor's Branding tab when it has none yet), or the contracts list when no contract is open.
     */
    public static function previewTarget(): string
    {
        $slug = request()->route('contract');
        $contract = is_string($slug) ? StaffContracts::findBySlug($slug) : null;

        return $contract === null ? ContractList::getUrl() : self::previewFor($contract);
    }

    public static function previewFor(Contract $contract): string
    {
        $url = SignInBrand::signInUrl($contract);

        return $url !== null && $url !== '' ? $url : ContractEditor::getUrl(['contract' => $contract->slug, 'group' => 'client', 'tab' => 'branding']);
    }
}
