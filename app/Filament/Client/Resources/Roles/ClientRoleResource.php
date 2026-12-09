<?php

namespace App\Filament\Client\Resources\Roles;

use App\Auth\ClientAccess;
use App\Auth\ClientPermissions;
use App\Filament\Client\Resources\Roles\Pages\ManageClientRoles;
use App\Filament\Outcome;
use App\Models\ClientRole;
use App\Models\Membership;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Override;

/**
 * The contract's client roles, built by the main admin only, within what Southern Uniforms
 * allows for this contract. Saves and deletes go through ClientAccess.
 */
class ClientRoleResource extends Resource
{
    protected static ?string $model = ClientRole::class;

    protected static ?string $slug = 'roles';

    protected static ?string $modelLabel = 'role';

    protected static ?string $navigationLabel = 'Roles';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-shield-check';

    protected static ?int $navigationSort = 20;

    protected static bool $isGloballySearchable = false;

    #[Override]
    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('level', 'desc')
            ->columns([
                TextColumn::make('name')->label('Role')->searchable(),
                TextColumn::make('level')->label('Level')->sortable()
                    ->tooltip('Higher levels manage lower ones. You are above every role.'),
                TextColumn::make('permissions')
                    ->label('Can')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => ClientPermissions::LABELS[$state] ?? $state),
            ])
            ->emptyStateHeading('No roles yet')
            ->recordActions([self::editAction(), self::deleteAction()]);
    }

    #[Override]
    public static function getPages(): array
    {
        return ['index' => ManageClientRoles::route('/')];
    }

    public static function createAction(): Action
    {
        return Action::make('create')
            ->label('New role')
            ->icon('heroicon-m-plus')
            ->authorize('create')
            ->modalHeading('New role')
            ->modalWidth(Width::Large)
            ->schema(self::roleFields())
            ->action(fn (array $data) => Outcome::run(fn () => self::save(null, $data), 'Role saved'));
    }

    private static function editAction(): Action
    {
        return Action::make('edit')
            ->label('Edit')
            ->icon('heroicon-m-pencil-square')
            ->authorize('update')
            ->modalWidth(Width::Large)
            ->fillForm(fn (ClientRole $record): array => $record->only(['name', 'level', 'permissions']))
            ->schema(self::roleFields())
            ->action(fn (ClientRole $record, array $data) => Outcome::run(fn () => self::save($record, $data), 'Role saved'));
    }

    private static function deleteAction(): Action
    {
        return Action::make('delete')
            ->label('Delete')
            ->icon('heroicon-m-trash')
            ->color('danger')
            ->authorize('delete')
            ->requiresConfirmation()
            ->modalDescription('You can only delete a role nobody holds.')
            ->action(fn (ClientRole $record) => Outcome::run(fn () => app(ClientAccess::class)->deleteRole($record, self::actor()), 'Role deleted'));
    }

    /** @return list<mixed> */
    private static function roleFields(): array
    {
        return [
            TextInput::make('name')->label('Name')->required()->maxLength(60),
            TextInput::make('level')->label('Level')->integer()->required()->minValue(1)->maxValue(99)
                ->helperText('1 to 99. People can only manage roles below their own level.'),
            CheckboxList::make('permissions')
                ->label('What this role can do')
                ->helperText('Only what Southern Uniforms allows for this contract is listed.')
                ->options(fn (): array => array_intersect_key(ClientPermissions::LABELS, array_flip(app(ClientAccess::class)->ceiling())))
                ->columns(2),
        ];
    }

    /** @param array<string, mixed> $data */
    private static function save(?ClientRole $role, array $data): ClientRole
    {
        return app(ClientAccess::class)->saveRole($role, (string) $data['name'], (int) $data['level'], array_values((array) ($data['permissions'] ?? [])), self::actor());
    }

    private static function actor(): ?Membership
    {
        return app(ClientAccess::class)->current();
    }
}
