<?php

namespace App\Filament\Staff\Pages;

use App\Auth\PanelAccess;
use App\Models\Contract;
use App\Support\ContractContext;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Livewire\Attributes\Locked;

/**
 * A staff page that works inside one contract, chosen by `?contract=` (the first contract by
 * name otherwise). The contract id is locked, and the contract context is set on the first
 * request and again on every Livewire request, before any record loads, so every query on the
 * page is limited to that contract.
 */
trait WorksInOneContract
{
    #[Locked]
    public ?int $contractId = null;

    public function mountWorksInOneContract(): void
    {
        $asked = request()->query('contract');
        $contract = is_numeric($asked) ? Contract::query()->find((int) $asked) : Contract::query()->orderBy('name')->first();

        abort_if($contract === null && $asked !== null, 404);

        $this->contractId = $contract?->id;
        $this->enterContract();
    }

    public function hydrateWorksInOneContract(): void
    {
        $this->enterContract();
    }

    public static function permits(string $permission): bool
    {
        $user = Filament::auth()->user();

        return PanelAccess::isActiveStaffWithMfa($user) && $user->can($permission);
    }

    public function contractName(): string
    {
        return (string) Contract::query()->whereKey($this->contractId)->value('name');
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
                    ->options(fn (): array => Contract::query()->orderBy('name')->pluck('name', 'id')->all())
                    ->default($this->contractId)
                    ->searchable()
                    ->required(),
            ])
            ->action(fn (array $data) => $this->redirect(static::getUrl(['contract' => (int) $data['contract']])));
    }

    private function enterContract(): void
    {
        if ($this->contractId !== null) {
            app(ContractContext::class)->set(Contract::query()->findOrFail($this->contractId));
        }
    }
}
