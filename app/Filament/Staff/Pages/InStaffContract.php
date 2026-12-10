<?php

namespace App\Filament\Staff\Pages;

use App\Enums\ContractStatus;
use App\Models\Contract;
use App\Support\ContractContext;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Livewire\Attributes\Locked;

/**
 * For staff pages that work inside one client contract, chosen with `?contract=` (task 8's
 * contract page will link here). The id is read once, when the page opens, and locked, so a
 * crafted Livewire request can't switch contracts mid-page. Every request, Livewire updates
 * included, sets the contract context before any record loads. Archived contracts are refused.
 */
trait InStaffContract
{
    #[Locked]
    public ?int $contractId = null;

    public function mountInStaffContract(): void
    {
        $id = request()->integer('contract');
        $this->contractId = $id > 0 && $this->openContract($id) !== null ? $id : null;
        $this->enterContract();
    }

    public function bootedInStaffContract(): void
    {
        $this->enterContract();
    }

    public function getSubheading(): ?string
    {
        return $this->contractId === null ? 'Choose a contract to start.' : 'Contract: '.app(ContractContext::class)->contract()->name;
    }

    protected function chooseContractAction(): Action
    {
        return Action::make('chooseContract')
            ->label(fn (): string => $this->contractId === null ? 'Choose contract' : 'Change contract')
            ->icon('heroicon-m-building-office')
            ->color('gray')
            ->modalWidth('md')
            ->schema([
                Select::make('contract')->label('Contract')->required()->searchable()
                    ->options(fn (): array => Contract::query()->where('status', '!=', ContractStatus::Archived)->orderBy('name')->pluck('name', 'id')->all()),
            ])
            ->action(fn (array $data) => $this->redirect(static::getUrl(['contract' => (int) $data['contract']])));
    }

    private function enterContract(): void
    {
        $contract = $this->contractId === null ? null : $this->openContract($this->contractId);

        if ($contract !== null) {
            app(ContractContext::class)->set($contract);
        }
    }

    private function openContract(int $id): ?Contract
    {
        return Contract::query()->whereKey($id)->where('status', '!=', ContractStatus::Archived)->first();
    }
}
