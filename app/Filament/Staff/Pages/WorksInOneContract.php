<?php

namespace App\Filament\Staff\Pages;

use App\Auth\PanelAccess;
use App\Auth\StaffContracts;
use App\Models\Contract;
use App\Support\ContractContext;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Livewire\Attributes\Locked;

/**
 * A staff page that works inside one contract, chosen by `?contract=<slug>` (the first contract by
 * name otherwise). The contract id is locked, and the contract context is set on the first
 * request and again on every Livewire request, before any record loads, so every query on the
 * page is limited to that contract. Only contracts the signed-in staff member may see are found
 * (StaffContracts), also on every request.
 */
trait WorksInOneContract
{
    #[Locked]
    public ?int $contractId = null;

    public function mountWorksInOneContract(): void
    {
        $asked = request()->route('contract') ?? request()->query('contract');
        $contract = $asked === null ? StaffContracts::query()->orderBy('name')->first() : StaffContracts::findBySlug($asked);

        abort_if($contract === null && $asked !== null, 404);

        $this->contractId = $contract?->id;
        $this->enterContract();
    }

    public function hydrateWorksInOneContract(): void
    {
        $this->enterContract();
    }

    /** The readable key of this page's contract, for links to other pages in it. */
    public function contractSlug(): string
    {
        return (string) StaffContracts::query()->whereKey($this->contractId)->value('slug');
    }

    public static function permits(string $permission): bool
    {
        return PanelAccess::staffCan($permission);
    }

    public function contractName(): string
    {
        return (string) StaffContracts::query()->whereKey($this->contractId)->value('name');
    }

    protected function chooseContractAction(): Action
    {
        return Action::make('chooseContract')
            ->label('Choose contract')
            ->icon('heroicon-m-arrows-right-left')
            ->color('gray')
            ->schema([
                Select::make('contract')
                    ->label('Contract')
                    ->options(fn (): array => StaffContracts::query()->orderBy('name')->pluck('name', 'slug')->all())
                    ->default(fn (): ?string => StaffContracts::query()->whereKey($this->contractId)->value('slug'))
                    ->searchable()
                    ->required(),
            ])
            ->action(fn (array $data) => $this->redirect(static::getUrl(['contract' => StaffContracts::query()->where('slug', $data['contract'])->firstOrFail()->slug])));
    }

    private function enterContract(): void
    {
        if ($this->contractId !== null) {
            // Checked on every request: a contract the person may no longer see is a 404.
            app(ContractContext::class)->set(StaffContracts::query()->findOrFail($this->contractId));
        }
    }
}
