<?php

namespace App\Filament\Staff\Resources\Roles;

use App\Auth\ActingOnBehalf;
use App\Auth\StaffPermissions;
use App\Auth\StaffRoles;
use App\Filament\Outcome;
use App\Filament\Staff\Resources\Roles\Pages\CreateRole;
use App\Filament\Staff\Resources\Roles\Pages\EditRole;
use App\Filament\Staff\Resources\Roles\Pages\ListRoles;
use App\Models\Role;
use BezhanSalleh\FilamentShield\Resources\Roles\RoleResource as ShieldRoleResource;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Lunar\Admin\Models\Staff;
use Override;

/**
 * Shield's role screens, with plain-language permission labels grouped by area, and every save
 * and delete going through the audited StaffRoles action (which applies the grant rules).
 */
class RoleResource extends ShieldRoleResource
{
    protected static ?string $model = Role::class;

    #[Override]
    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Role')
                ->schema([
                    TextInput::make('name')
                        ->label('Name')
                        ->required()
                        ->maxLength(255)
                        ->notIn([Role::SUPER_ADMIN, ...StaffRoles::LEGACY_LUNAR_ROLES])
                        ->unique(ignoreRecord: true, modifyRuleUsing: fn ($rule) => $rule->where('guard_name', Role::GUARD)),
                    TextInput::make('description')
                        ->label('What this role is for')
                        ->helperText('One line, shown on the roles list.')
                        ->maxLength(255),
                ])
                ->columns(['md' => 2])
                ->columnSpanFull(),
            ...array_map(fn (string $area): Section => Section::make($area)
                ->description(StaffPermissions::areas()[$area]['description'])
                ->schema([
                    CheckboxList::make(self::areaField($area))
                        ->label("{$area} permissions")
                        ->hiddenLabel()
                        ->options(StaffPermissions::areas()[$area]['permissions'])
                        ->disableOptionWhen(fn (string $value): bool => ! self::actorHolds($value))
                        ->helperText('You can only give permissions you have yourself; others are greyed out.')
                        ->bulkToggleable()
                        ->live()
                        ->columns(['sm' => 2]),
                ])
                ->columnSpanFull(), array_keys(StaffPermissions::areas())),
            Section::make('Fresh code')
                ->description('Letting someone act on behalf of a client person is a serious change.')
                ->schema([Outcome::codeField(fn (Get $get, ?Role $record): bool => self::grantsActOnBehalf($record, self::chosenFromForm($get)))])
                ->visible(fn (Get $get, ?Role $record): bool => self::grantsActOnBehalf($record, self::chosenFromForm($get)))
                ->columnSpanFull(),
        ]);
    }

    #[Override]
    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->where('guard_name', Role::GUARD)->with('permissions')->withCount(['users', 'permissions']))
            ->defaultSort('name')
            ->columns([
                TextColumn::make('name')
                    ->label('Role')
                    ->weight('medium')
                    ->formatStateUsing(fn (string $state): string => self::displayName($state))
                    ->description(fn (Role $record): ?string => $record->isSuperAdmin()
                        ? 'Locked: always holds every permission and can’t be edited, so someone can always manage the portal.'
                        : $record->description)
                    ->wrap()
                    ->searchable()
                    ->sortable(),
                TextColumn::make('lock')
                    ->label('Editable')
                    ->state(fn (Role $record): string => $record->isSuperAdmin() ? 'Locked' : 'Editable')
                    ->icon(fn (string $state): string => $state === 'Locked' ? 'heroicon-m-lock-closed' : 'heroicon-m-pencil-square')
                    ->badge()
                    ->color(fn (string $state): string => $state === 'Locked' ? 'gray' : 'primary'),
                TextColumn::make('users_count')->label('People')->numeric()->sortable(),
                TextColumn::make('permissions_count')->label('Permissions')->numeric(),
            ])
            ->emptyStateHeading('No roles yet')
            ->emptyStateDescription('Create a role, then give it to staff on the Staff screen.')
            ->recordActions([
                EditAction::make(),
                Action::make('delete')
                    ->label('Delete')
                    ->icon('heroicon-m-trash')
                    ->color('danger')
                    ->authorize('delete')
                    ->visible(fn (): bool => Gate::forUser(self::actor())->allows('restore.any'))
                    ->modalHeading(fn (Role $record): string => 'Delete “'.self::displayName($record->name).'”?')
                    ->modalDescription(fn (Role $record): string => $record->users()->count() > 0
                        ? 'People holding this role lose it, and anyone left with no role can no longer sign in. This can’t be undone, but the audit trail keeps its permissions.'
                        : 'This can’t be undone, but the audit trail keeps its permissions.')
                    ->modalWidth(Width::Medium)
                    ->schema([Outcome::codeField(fn (): bool => true)])
                    ->modalSubmitActionLabel('Delete role')
                    ->action(function (Role $record, array $data): void {
                        if (Outcome::confirmCode(StaffRoles::STEP_UP_DELETE_ROLE, (int) $record->getKey(), $data['code'] ?? null)) {
                            Outcome::run(fn () => app(StaffRoles::class)->deleteRole($record, self::actor()), 'Role deleted');
                        }
                    }),
            ]);
    }

    #[Override]
    public static function getPages(): array
    {
        return [
            'index' => ListRoles::route('/'),
            'create' => CreateRole::route('/create'),
            'edit' => EditRole::route('/{record}/edit'),
        ];
    }

    public static function displayName(string $name): string
    {
        return $name === Role::SUPER_ADMIN ? 'Super admin' : $name;
    }

    public static function areaField(string $area): string
    {
        return 'permissions_'.Str::snake($area);
    }

    /**
     * The chosen permissions from every area's checkboxes.
     *
     * @param  array<string, mixed>  $data
     * @return list<string>
     */
    public static function chosenPermissions(array $data): array
    {
        $chosen = [];

        foreach (array_keys(StaffPermissions::areas()) as $area) {
            array_push($chosen, ...array_values((array) ($data[self::areaField($area)] ?? [])));
        }

        return array_map('strval', $chosen);
    }

    /** @return list<string> */
    private static function chosenFromForm(Get $get): array
    {
        return self::chosenPermissions(collect(array_keys(StaffPermissions::areas()))
            ->mapWithKeys(fn (string $area): array => [self::areaField($area) => $get(self::areaField($area))])->all());
    }

    /**
     * Does this save add the act-on-behalf permission to the role? (Then it needs a fresh code.)
     *
     * @param  list<string>  $chosen
     */
    public static function grantsActOnBehalf(?Role $record, array $chosen): bool
    {
        return in_array(ActingOnBehalf::PERMISSION, $chosen, true)
            && ! ($record?->permissions()->where('name', ActingOnBehalf::PERMISSION)->exists() ?? false);
    }

    /**
     * Confirms the fresh code when a save grants act-on-behalf; false (with a notification) if it is wrong.
     *
     * @param  array<string, mixed>  $data
     */
    public static function confirmActOnBehalfCode(?Role $record, array $data): bool
    {
        return ! self::grantsActOnBehalf($record, self::chosenPermissions($data))
            || Outcome::confirmCode(StaffRoles::STEP_UP_ACT_ON_BEHALF, $record?->getKey() ?? StaffRoles::NEW_ROLE, $data['code'] ?? null);
    }

    public static function actor(): Staff
    {
        $actor = Filament::auth()->user();
        abort_unless($actor instanceof Staff, 403);

        return $actor;
    }

    private static function actorHolds(string $permission): bool
    {
        return self::actor()->getAllPermissions()->contains('name', $permission);
    }
}
