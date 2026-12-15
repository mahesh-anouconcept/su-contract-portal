<?php

namespace App\Filament\Staff\Pages;

use App\Auth\StaffContracts;
use App\Enums\ContractStatus;
use App\Models\Contract;
use App\Support\ContractContext;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Schemas\Components\View;
use Livewire\Attributes\Locked;

/**
 * For staff pages that work inside one client contract, chosen with `?contract=<slug>` (task 8's
 * contract page will link here). The id is read once, when the page opens, and locked, so a
 * crafted Livewire request can't switch contracts mid-page. Every request, Livewire updates
 * included, sets the contract context before any record loads, and checks again that the signed-in
 * staff member may still see the contract (StaffContracts): access taken away mid-session ends the
 * page with a 404. Archived contracts are refused.
 */
trait InStaffContract
{
    #[Locked]
    public ?int $contractId = null;

    public function mountInStaffContract(): void
    {
        $slug = request()->route('contract') ?? request()->query('contract');
        $found = is_string($slug) && $slug !== '' ? StaffContracts::findBySlug($slug) : null;
        $this->contractId = $found !== null && $this->openContract($found->id) !== null ? $found->id : null;
        $this->enterContract();
    }

    public function bootedInStaffContract(): void
    {
        $this->enterContract();
    }

    /** The readable key of this page's contract, for links to other pages in it. */
    public function contractSlug(): string
    {
        return (string) StaffContracts::query()->whereKey($this->contractId)->value('slug');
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
                    ->options(fn (): array => StaffContracts::query()->where('status', '!=', ContractStatus::Archived)->orderBy('name')->pluck('name', 'slug')->all()),
            ])
            ->action(fn (array $data) => $this->redirect(static::getUrl(['contract' => StaffContracts::query()->where('slug', $data['contract'])->firstOrFail()->slug])));
    }

    /**
     * Page content while no contract is chosen. Table pages get no action modals from Filament unless
     * their table renders, so the "Choose contract" modal is rendered here.
     *
     * @return list<View>
     */
    protected function noContractContent(): array
    {
        return [View::make('filament.staff.choose-contract-modals')];
    }

    private function enterContract(): void
    {
        if ($this->contractId === null) {
            return;
        }

        // Checked on every request: a revoked or archived contract ends the page, it is never read.
        $contract = $this->openContract($this->contractId);
        abort_if($contract === null, 404);

        app(ContractContext::class)->set($contract);
    }

    private function openContract(int $id): ?Contract
    {
        return StaffContracts::query()->whereKey($id)->where('status', '!=', ContractStatus::Archived)->first();
    }
}
