<?php

namespace App\Filament\Staff\Pages;

use App\Auth\StaffContracts;
use App\Emails\ContractEmails;
use App\Enums\EmailType;
use App\Filament\Outcome;
use App\Filament\Staff\Pages\Concerns\ShowsContractArea;
use App\Models\Contract;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Support\Enums\Width;
use Override;
use UnitEnum;

/** Staff switch optional emails on or off for a contract, and send themselves a test. */
class ContractEmailsPage extends Page
{
    use ShowsContractArea;

    protected static ?string $slug = 'contract-emails';

    protected static ?string $title = 'Contract emails';

    protected static ?string $navigationLabel = 'Contract emails';

    protected static string|UnitEnum|null $navigationGroup = 'Manage';

    /** Reached from the contract hub. */
    protected static bool $shouldRegisterNavigation = false;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-envelope';

    protected static ?int $navigationSort = 14;

    protected string $view = 'filament.pages.staff-contract-emails';

    /** The contract chosen: its slug, shown in the address as `?contract=`. Read through StaffContracts, never trusted. */
    public ?string $contractSlug = null;

    public function mount(): void
    {
        abort_unless(self::canAccess(), 403);
        $asked = request()->route('contract') ?? request()->query('contract');
        $this->contractSlug = is_string($asked) ? $asked : $this->contractSlug;
    }

    public function updatedContractSlug(): void
    {
        abort_unless(self::canAccess(), 403);
        $this->showContractInAddress($this->contract());
    }

    public static function canAccess(): bool
    {
        return app(ContractEmails::class)->staffMayChange(Filament::auth()->user());
    }

    #[Override]
    public function getMaxContentWidth(): Width
    {
        return Width::FiveExtraLarge;
    }

    /** @return array<string, string> */
    public function contractOptions(): array
    {
        abort_unless(self::canAccess(), 403);

        return StaffContracts::query()->orderBy('name')->pluck('name', 'slug')->all();
    }

    /** @return list<array{key: string, label: string, required: bool, enabled: bool}> */
    public function rows(): array
    {
        abort_unless(self::canAccess(), 403);

        $contract = $this->contract();
        $states = $contract === null ? [] : app(ContractEmails::class)->states($contract);

        return array_map(fn (EmailType $type): array => [
            'key' => $type->value,
            'label' => $type->label(),
            'required' => $type->required(),
            'enabled' => $states[$type->value] ?? true,
        ], EmailType::contractTypes());
    }

    public function toggle(string $key): void
    {
        $contract = $this->contract();
        $type = EmailType::tryFrom($key);

        if ($contract === null || $type === null) {
            return;
        }

        $emails = app(ContractEmails::class);
        $on = $emails->isEnabled($contract, $type);
        Outcome::run(fn () => $emails->set($contract, $type, ! $on, Filament::auth()->user()), $on ? 'Email switched off' : 'Email switched on');
    }

    public function sendTest(string $key): void
    {
        $type = EmailType::tryFrom($key);

        if ($type === null) {
            return;
        }

        Outcome::run(fn () => app(ContractEmails::class)->sendTest($type->hasContract() ? $this->contract() : null, $type, Filament::auth()->user()), 'Test email queued to your address');
    }

    public function hasContract(): bool
    {
        return $this->contract() !== null;
    }

    private function contract(): ?Contract
    {
        return StaffContracts::findBySlug($this->contractSlug);
    }

    public static function getRoutePath(Panel $panel): string
    {
        return '/contracts/{contract}/emails';
    }

    protected function areaSection(): string
    {
        return 'emails';
    }

    protected function areaContract(): ?Contract
    {
        return $this->contract();
    }
}
