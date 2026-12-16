<?php

namespace App\Filament\Staff\Pages;

use App\Auth\ClientInvitations;
use App\Auth\StaffContracts;
use App\ContractEngine\AccountTree;
use App\Filament\Outcome;
use App\Filament\Staff\Pages\Concerns\ManagesContractAccounts;
use App\Filament\Staff\Pages\Concerns\ShowsContractArea;
use App\Models\Account;
use App\Models\Contract;
use App\Models\Membership;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Lunar\Admin\Models\Staff;
use UnitEnum;

/**
 * A contract's accounts as a tree: the head office and its branches. It shows the same tree component as the editor's
 * Accounts group (resources/views/filament/staff/accounts-tree.blade.php). Staff add, rename, move and
 * deactivate branches in the tree, and invite the contract's first (main) client admin. App\ContractEngine\AccountTree
 * and App\Auth\ClientInvitations check the permission and the contract again on every call.
 */
class AccountsPage extends Page
{
    use ManagesContractAccounts, WorksInOneContract {
        WorksInOneContract::enterContract insteadof ManagesContractAccounts;
    }
    use ShowsContractArea;

    /** The account chosen in the tree. */
    public ?int $selected = null;

    public const VIEW_PERMISSION = 'ViewAny:Account';

    protected static ?string $slug = 'accounts';

    protected static ?string $title = 'Accounts';

    protected static string|UnitEnum|null $navigationGroup = 'Manage';

    /** Reached from the contract hub. */
    protected static bool $shouldRegisterNavigation = false;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-building-office-2';

    protected static ?int $navigationSort = 11;

    public static function canAccess(): bool
    {
        return self::permits(self::VIEW_PERMISSION);
    }

    public function getSubheading(): ?string
    {
        return $this->contractId === null ? null : $this->contractName().': the head office and the branches under it.';
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            $this->contractId === null ? Text::make('No contracts yet. Create a contract first.') : View::make('filament.staff.accounts-tree')->viewData(fn (): array => $this->accountsView()),
        ]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('inviteMainAdmin')
                ->label('Invite main admin')
                ->icon('heroicon-m-user-plus')
                ->visible(fn (): bool => $this->contractId !== null && self::permits(ClientInvitations::STAFF_PERMISSION) && ! $this->hasMainAdmin())
                ->modalHeading('Invite the contract’s main admin')
                ->modalDescription('They get an email to set a password. They then invite their own people. A contract has one main admin.')
                ->schema([
                    TextInput::make('name')->label('Their name')->required()->maxLength(255),
                    TextInput::make('email')->label('Their email')->email()->required()->maxLength(255),
                    Select::make('account_id')->label('Their account')->options(fn (): array => app(AccountTree::class)->paths())
                        ->default(fn (): ?int => app(AccountTree::class)->headOffice()?->getKey())->required()->searchable(),
                ])
                ->action(function (array $data): void {
                    $contract = StaffContracts::find((int) $this->contractId);
                    abort_if($contract === null, 404);

                    Outcome::run(fn () => app(ClientInvitations::class)->inviteMainAdmin(
                        $contract, (string) $data['name'], mb_strtolower(trim((string) $data['email'])), (int) $data['account_id'], $this->staff(),
                    ), app(ClientInvitations::class)->holdsInvitations() ? 'Invitation saved. It is held until you publish.' : 'Invitation sent');
                }),
            $this->chooseContractAction(),
        ];
    }

    public static function canSeePeople(): bool
    {
        return PeopleDirectory::canAccess();
    }

    public function importPeopleAction(): Action
    {
        return $this->importAction();
    }

    private function hasMainAdmin(): bool
    {
        return Membership::query()->where('is_main_admin', true)->whereNull('deactivated_at')->exists();
    }

    public static function getRoutePath(Panel $panel): string
    {
        return '/contracts/{contract}/people';
    }

    protected function areaSection(): string
    {
        return 'people';
    }

    protected function areaContract(): ?Contract
    {
        return $this->contractId === null ? null : StaffContracts::query()->find($this->contractId);
    }
}
