<?php

namespace App\Filament\Staff\Pages;

use App\Auth\ClientInvitations;
use App\Auth\StaffContracts;
use App\ContractEngine\AccountTree;
use App\Enums\ContractGroup;
use App\Filament\Outcome;
use App\Filament\Staff\Pages\Concerns\ShowsContractArea;
use App\Filament\Staff\Support\BackToEditor;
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
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Lunar\Admin\Models\Staff;
use UnitEnum;

/**
 * A contract's accounts as a tree: the head office and its branches. Staff add, rename, move and
 * deactivate branches, and invite the contract's first (main) client admin. App\ContractEngine\AccountTree
 * and App\Auth\ClientInvitations check the permission and the contract again on every call.
 */
class AccountsPage extends Page implements HasTable
{
    use InteractsWithTable;
    use ShowsContractArea;
    use WorksInOneContract;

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

    public function getSubheading(): string|Htmlable|null
    {
        return BackToEditor::subheading($this->contractId === null ? null : $this->contractSlug(), ContractGroup::Accounts, $this->contractId === null ? null : $this->contractName().': the head office and the branches under it.');
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            $this->contractId === null ? Text::make('No contracts yet. Create a contract first.') : EmbeddedTable::make(),
        ]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('addBranch')
                ->label('Add a branch')
                ->icon('heroicon-m-plus')
                ->visible(fn (): bool => $this->contractId !== null && self::permits(AccountTree::CREATE_PERMISSION))
                ->modalHeading('Add a branch')
                ->schema([
                    TextInput::make('name')->label('Branch name')->required()->maxLength(100),
                    Select::make('parent_id')->label('Under')->options(fn (): array => app(AccountTree::class)->paths())
                        ->default(fn (): ?int => app(AccountTree::class)->headOffice()?->getKey())->required()->searchable(),
                ])
                ->action(fn (array $data) => Outcome::run(fn () => app(AccountTree::class)->addBranch((int) $data['parent_id'], (string) $data['name'], $this->staff()), 'Branch added')),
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

    public function table(Table $table): Table
    {
        return $table
            ->query(fn () => Account::query()->withCount(['children' => fn ($query) => $query->whereNull('deleted_at')]))
            ->defaultSort('name')
            ->paginated(false)
            ->columns([
                TextColumn::make('path')->label('Account')->state(fn (Account $record): string => ($this->paths()[$record->id] ?? $record->name))->weight('medium')->searchable(query: fn ($query, string $search) => $query->where('name', 'ilike', '%'.addcslashes($search, '%_\\').'%')),
                TextColumn::make('children_count')->label('Branches under it'),
                TextColumn::make('people')->label('People')->state(fn (Account $record): int => Membership::query()->where('account_id', $record->id)->whereNull('left_on')->whereNull('deactivated_at')->count()),
            ])
            ->emptyStateHeading('No accounts yet')
            ->emptyStateDescription('A head office is made with every new contract.')
            ->recordActions([
                Action::make('rename')
                    ->label('Rename')->icon('heroicon-m-pencil-square')
                    ->authorize(fn (): bool => self::permits(AccountTree::UPDATE_PERMISSION))
                    ->fillForm(fn (Account $record): array => ['name' => $record->name])
                    ->schema([TextInput::make('name')->label('Name')->required()->maxLength(100)])
                    ->action(fn (Account $record, array $data) => Outcome::run(fn () => app(AccountTree::class)->rename($record->id, (string) $data['name'], $this->staff()), 'Account renamed')),
                Action::make('move')
                    ->label('Move')->icon('heroicon-m-arrows-pointing-out')
                    ->authorize(fn (): bool => self::permits(AccountTree::UPDATE_PERMISSION))
                    ->visible(fn (Account $record): bool => $record->parent_id !== null)
                    ->fillForm(fn (Account $record): array => ['parent_id' => $record->parent_id])
                    ->schema(fn (Account $record): array => [
                        Select::make('parent_id')->label('Move under')->options(fn (): array => app(AccountTree::class)->moveTargets($record->id))->required()->searchable(),
                    ])
                    ->action(fn (Account $record, array $data) => Outcome::run(fn () => app(AccountTree::class)->move($record->id, (int) $data['parent_id'], $this->staff()), 'Account moved')),
                Action::make('deactivate')
                    ->label('Deactivate')->icon('heroicon-m-archive-box')->color('danger')
                    ->authorize(fn (): bool => self::permits(AccountTree::UPDATE_PERMISSION))
                    ->visible(fn (Account $record): bool => $record->parent_id !== null)
                    ->requiresConfirmation()
                    ->modalDescription('The branch stops appearing for ordering. It must have no branches or people under it. It can be restored from the recycle bin.')
                    ->action(fn (Account $record) => Outcome::run(fn () => app(AccountTree::class)->deactivate($record->id, $this->staff()), 'Account deactivated')),
            ]);
    }

    /** @var array<int, string>|null */
    private ?array $paths = null;

    /** @return array<int, string> */
    private function paths(): array
    {
        return $this->paths ??= app(AccountTree::class)->paths();
    }

    private function hasMainAdmin(): bool
    {
        return Membership::query()->where('is_main_admin', true)->whereNull('deactivated_at')->exists();
    }

    private function staff(): Staff
    {
        $by = Filament::auth()->user();
        abort_unless($by instanceof Staff, 403);

        return $by;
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
