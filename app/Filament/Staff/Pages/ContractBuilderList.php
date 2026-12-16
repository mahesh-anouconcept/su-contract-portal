<?php

namespace App\Filament\Staff\Pages;

use App\Auth\PanelAccess;
use App\Auth\StaffContracts;
use App\Filament\Staff\Support\HasBuilderShell;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Illuminate\Contracts\View\View as ViewContract;

/**
 * The Contract builder area (`/admin/contract-builder`): the secondary panel (contracts and the component library) and, beside it, the contracts the
 * person may build, each linking to its page. It is separate from Contracts, which is for running a contract. The list is limited to the
 * contracts the person may see (StaffContracts::query()), and the contract page checks again.
 */
class ContractBuilderList extends Page
{
    use HasBuilderShell;

    protected static ?string $slug = 'contract-builder';

    protected static ?string $title = 'Contract builder';

    protected static bool $shouldRegisterNavigation = false;

    public static function getRelativeRouteName(Panel $panel): string
    {
        return 'contract-builder-list';
    }

    public static function canAccess(): bool
    {
        return PanelAccess::staffCan(ContractList::VIEW_PERMISSION);
    }

    public function getMaxContentWidth(): Width
    {
        return Width::Full;
    }

    public function getBreadcrumbs(): array
    {
        return [];
    }

    public function getHeading(): string
    {
        return '';
    }

    public function getHeader(): ?ViewContract
    {
        return null;
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            View::make('filament.staff.contract-builder.list')->viewData(fn (): array => [
                'shell' => $this->shell(),
                'contracts' => StaffContracts::query()->orderBy('name')->get()->map(fn ($contract): array => [
                    'name' => (string) $contract->name, 'client' => $contract->client_name, 'status' => $contract->status->label(), 'url' => ContractBlueprint::urlFor((string) $contract->slug),
                ])->all(),
            ]),
        ]);
    }
}
