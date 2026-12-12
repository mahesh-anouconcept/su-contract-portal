<?php

namespace App\Filament\Staff\Resources\Staff;

use App\Auth\ActingOnBehalf;
use App\Auth\PanelAccess;
use App\Auth\RestoreGrants;
use App\Auth\StaffAccounts;
use App\Auth\StaffInvitations;
use App\Auth\StaffRoles;
use App\Filament\Outcome;
use App\Filament\Staff\Resources\Roles\RoleResource;
use App\Filament\Staff\Resources\Staff\Pages\ManageStaff;
use App\Models\Role;
use App\Models\StaffRestoreGrant;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Lunar\Admin\Models\Staff;
use Override;
use UnitEnum;

/**
 * Southern Uniforms staff: list, invite, change roles, resend invitations, deactivate, reactivate
 * and (super admins only) allow or stop restore. Every change goes through an audited action that
 * applies the rules again; the buttons only hide what the action would refuse anyway.
 */
class StaffResource extends Resource
{
    protected static ?string $model = Staff::class;

    protected static ?string $slug = 'staff';

    protected static ?string $modelLabel = 'staff member';

    protected static ?string $pluralModelLabel = 'staff';

    protected static string|UnitEnum|null $navigationGroup = 'Admin';

    protected static ?string $navigationLabel = 'Staff';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-users';

    protected static ?int $navigationSort = 5;

    protected static bool $isGloballySearchable = false;

    public const STATUSES = ['invited' => 'Invited', 'active' => 'Active', 'deactivated' => 'Deactivated'];

    #[Override]
    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('roles')->addSelect([
                'restore_grant_id' => StaffRestoreGrant::query()->select('id')->whereColumn('staff_id', 'lunar_staff.id')->whereNull('revoked_at')->limit(1),
            ]))
            ->defaultSort('first_name')
            ->columns([
                TextColumn::make('first_name')
                    ->label('Name')
                    ->formatStateUsing(fn (Staff $record): string => $record->full_name)
                    ->searchable(['first_name', 'last_name'])
                    ->sortable(['first_name', 'last_name']),
                TextColumn::make('email')->label('Email')->searchable()->sortable()->copyable(),
                TextColumn::make('roles.name')
                    ->label('Roles')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => RoleResource::displayName($state))
                    ->placeholder('No role'),
                TextColumn::make('status')
                    ->label('Status')
                    ->state(fn (Staff $record): string => self::STATUSES[self::status($record)])
                    ->badge()
                    ->icon(fn (string $state): string => match ($state) {
                        'Active' => 'heroicon-m-check-circle',
                        'Invited' => 'heroicon-m-envelope',
                        default => 'heroicon-m-no-symbol',
                    })
                    ->color(fn (string $state): string => match ($state) {
                        'Active' => 'success',
                        'Invited' => 'warning',
                        default => 'gray',
                    }),
                TextColumn::make('restore_grant_id')
                    ->label('Can restore')
                    ->formatStateUsing(fn (): string => 'Can restore')
                    ->badge()
                    ->icon('heroicon-m-arrow-uturn-left')
                    ->color('info')
                    ->placeholder('—')
                    ->visible(fn (): bool => PanelAccess::isActiveSuperAdmin(self::actor())),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label('Status')
                    ->options(self::STATUSES)
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        'invited' => $query->whereNull('activated_at'),
                        'active' => $query->whereNotNull('activated_at')->whereNull('deactivated_at'),
                        'deactivated' => $query->whereNotNull('deactivated_at'),
                        default => $query,
                    }),
                SelectFilter::make('roles')
                    ->label('Role')
                    ->relationship('roles', 'name', fn (Builder $query) => $query->where('guard_name', Role::GUARD))
                    ->getOptionLabelFromRecordUsing(fn (Role $record): string => RoleResource::displayName($record->name)),
            ])
            ->emptyStateIcon('heroicon-o-users')
            ->emptyStateHeading('No staff yet')
            ->emptyStateDescription('Invite someone with the “Invite staff” button.')
            ->recordActions([
                ActionGroup::make([
                    self::changeRolesAction(),
                    self::resendInvitationAction(),
                    self::allowRestoreAction(),
                    self::stopRestoreAction(),
                    self::reactivateAction(),
                    self::deactivateAction(),
                ])->label('Actions')->button()->size('sm'),
            ]);
    }

    #[Override]
    public static function getPages(): array
    {
        return ['index' => ManageStaff::route('/')];
    }

    public static function inviteAction(): Action
    {
        return Action::make('invite')
            ->label('Invite staff')
            ->icon('heroicon-m-envelope')
            ->authorize('create')
            ->modalHeading('Invite a staff member')
            ->modalDescription('They get an email with a link to set their password. The link lasts 72 hours.')
            ->modalSubmitActionLabel('Send invitation')
            ->modalWidth(Width::Large)
            ->schema([
                TextInput::make('first_name')->label('First name')->required()->maxLength(255),
                TextInput::make('last_name')->label('Last name')->required()->maxLength(255),
                TextInput::make('email')->label('Email')->email()->required()->maxLength(255)
                    ->unique(table: 'lunar_staff', column: 'email'),
                self::rolesField(null),
            ])
            ->action(fn (array $data) => Outcome::run(
                fn () => app(StaffInvitations::class)->inviteNew((string) $data['email'], (string) $data['first_name'], (string) $data['last_name'], array_map('intval', (array) $data['roles']), self::actor()),
                'Invitation sent',
            ));
    }

    private static function changeRolesAction(): Action
    {
        return Action::make('changeRoles')
            ->label('Change roles')
            ->icon('heroicon-m-shield-check')
            ->authorize('update')
            ->modalHeading(fn (Staff $record): string => "Roles for {$record->full_name}")
            ->modalWidth(Width::Large)
            ->fillForm(fn (Staff $record): array => ['roles' => $record->roles->pluck('id')->all()])
            ->schema(fn (Staff $record): array => [
                self::rolesField($record),
                Outcome::codeField(fn (Get $get): bool => self::superAdminChanged($record, (array) $get('roles')) || self::actOnBehalfAdded($record, (array) $get('roles'))),
            ])
            ->action(function (Staff $record, array $data): void {
                $roleIds = array_map('intval', (array) $data['roles']);

                if (self::superAdminChanged($record, $roleIds)
                    && ! Outcome::confirmCode(StaffRoles::STEP_UP_SUPER_ADMIN, $record->getKey(), $data['code'] ?? null)) {
                    return;
                }

                if (! self::superAdminChanged($record, $roleIds)
                    && self::actOnBehalfAdded($record, $roleIds)
                    && ! Outcome::confirmCode(StaffRoles::STEP_UP_ACT_ON_BEHALF, $record->getKey(), $data['code'] ?? null)) {
                    return;
                }

                Outcome::run(fn () => app(StaffRoles::class)->setRoles($record, $roleIds, self::actor()), 'Roles saved');
            });
    }

    private static function resendInvitationAction(): Action
    {
        return Action::make('resendInvitation')
            ->label('Resend invitation')
            ->icon('heroicon-m-envelope')
            ->authorize('create')
            ->visible(fn (Staff $record): bool => $record->getAttribute('activated_at') === null)
            ->requiresConfirmation()
            ->modalHeading('Resend the invitation?')
            ->modalDescription('A new link is emailed and the old link stops working.')
            ->modalSubmitActionLabel('Resend')
            ->action(fn (Staff $record) => Outcome::run(fn () => app(StaffInvitations::class)->invite($record, self::actor()), 'Invitation sent'));
    }

    private static function deactivateAction(): Action
    {
        return Action::make('deactivate')
            ->label('Deactivate')
            ->icon('heroicon-m-no-symbol')
            ->color('danger')
            ->authorize('update')
            ->visible(fn (Staff $record): bool => $record->getAttribute('deactivated_at') === null)
            ->requiresConfirmation()
            ->modalHeading(fn (Staff $record): string => "Deactivate {$record->full_name}?")
            ->modalDescription('They are signed out on their next click and can’t sign in again. Their roles and history stay, and you can reactivate them later.')
            ->modalSubmitActionLabel('Deactivate')
            ->action(fn (Staff $record) => Outcome::run(fn () => app(StaffAccounts::class)->deactivate($record, self::actor()), 'Deactivated'));
    }

    private static function reactivateAction(): Action
    {
        return Action::make('reactivate')
            ->label('Reactivate')
            ->icon('heroicon-m-arrow-path')
            ->authorize('update')
            ->visible(fn (Staff $record): bool => $record->getAttribute('deactivated_at') !== null)
            ->requiresConfirmation()
            ->modalHeading(fn (Staff $record): string => "Reactivate {$record->full_name}?")
            ->modalDescription('They can sign in again with their existing password, app code and roles.')
            ->modalSubmitActionLabel('Reactivate')
            ->action(fn (Staff $record) => Outcome::run(fn () => app(StaffAccounts::class)->reactivate($record, self::actor()), 'Reactivated'));
    }

    private static function allowRestoreAction(): Action
    {
        return Action::make('allowRestore')
            ->label('Allow restore')
            ->icon('heroicon-m-arrow-uturn-left')
            ->visible(fn (Staff $record): bool => self::mayChangeRestore($record) && $record->getAttribute('restore_grant_id') === null)
            ->modalHeading(fn (Staff $record): string => "Allow {$record->full_name} to restore deleted records?")
            ->modalDescription('Restoring brings back deleted records. Each restore still asks them for a fresh code.')
            ->modalWidth(Width::Medium)
            ->schema([Outcome::codeField(fn (): bool => true)])
            ->modalSubmitActionLabel('Allow restore')
            ->action(function (Staff $record, array $data): void {
                if (Outcome::confirmCode(RestoreGrants::STEP_UP_GRANT, $record->getKey(), $data['code'] ?? null)) {
                    Outcome::run(fn () => app(RestoreGrants::class)->grant($record, self::actor()), 'Restore allowed');
                }
            });
    }

    private static function stopRestoreAction(): Action
    {
        return Action::make('stopRestore')
            ->label('Stop restore')
            ->icon('heroicon-m-x-circle')
            ->color('danger')
            ->visible(fn (Staff $record): bool => self::mayChangeRestore($record) && $record->getAttribute('restore_grant_id') !== null)
            ->modalHeading(fn (Staff $record): string => "Stop {$record->full_name} restoring deleted records?")
            ->modalWidth(Width::Medium)
            ->schema([Outcome::codeField(fn (): bool => true)])
            ->modalSubmitActionLabel('Stop restore')
            ->action(function (Staff $record, array $data): void {
                if (Outcome::confirmCode(RestoreGrants::STEP_UP_REVOKE, $record->getKey(), $data['code'] ?? null)) {
                    Outcome::run(fn () => app(RestoreGrants::class)->revoke($record, self::actor()), 'Restore stopped');
                }
            });
    }

    private static function rolesField(?Staff $record): CheckboxList
    {
        return CheckboxList::make('roles')
            ->label('Roles')
            ->options(fn (): array => Role::query()->where('guard_name', Role::GUARD)->orderBy('name')->pluck('name', 'id')
                ->map(fn (string $name): string => RoleResource::displayName($name))->all())
            ->descriptions(fn (): array => Role::query()->where('guard_name', Role::GUARD)->pluck('description', 'id')->filter()->all())
            // A new person can't be made a super admin straight away: the one-time code is bound to
            // a person, so invite them first, then use "Change roles".
            ->disableOptionWhen(fn (string $value): bool => ! self::mayGrant((int) $value) || ($record === null && (int) $value === self::superAdminRoleId()))
            ->helperText($record === null
                ? 'You can only give roles whose permissions you have yourself; others are greyed out. To make someone a super admin, invite them first, then use “Change roles”.'
                : 'You can only give or remove roles whose permissions you have yourself; others are greyed out. Only a super admin can make someone a super admin.')
            ->live()
            ->required($record === null);
    }

    private static function mayGrant(int $roleId): bool
    {
        $role = Role::query()->with('permissions')->find($roleId);
        $actor = self::actor();

        if ($role === null) {
            return false;
        }

        if ($role->isSuperAdmin()) {
            return PanelAccess::isActiveSuperAdmin($actor);
        }

        return $role->permissions->pluck('name')->diff($actor->getAllPermissions()->pluck('name'))->isEmpty();
    }

    /** @param  array<int|string>  $roleIds */
    private static function superAdminChanged(Staff $record, array $roleIds): bool
    {
        $id = self::superAdminRoleId();

        return in_array($id, array_map('intval', $roleIds), true) !== $record->roles->contains('id', $id);
    }

    /**
     * Does this change add a role that holds the permission to act on behalf of a client person?
     *
     * @param  array<int|string, mixed>  $roleIds
     */
    private static function actOnBehalfAdded(Staff $record, array $roleIds): bool
    {
        $added = array_diff(array_map('intval', $roleIds), $record->roles->pluck('id')->map(fn ($id): int => (int) $id)->all());

        return $added !== [] && Role::query()->whereKey($added)->where('name', '!=', Role::SUPER_ADMIN)
            ->whereHas('permissions', fn ($query) => $query->where('name', ActingOnBehalf::PERMISSION))->exists();
    }

    private static function superAdminRoleId(): ?int
    {
        return once(fn (): ?int => Role::query()->where('guard_name', Role::GUARD)->where('name', Role::SUPER_ADMIN)->value('id'));
    }

    private static function mayChangeRestore(Staff $record): bool
    {
        return PanelAccess::isActiveSuperAdmin(self::actor()) && ! $record->is(self::actor());
    }

    private static function status(Staff $record): string
    {
        return match (true) {
            $record->getAttribute('deactivated_at') !== null => 'deactivated',
            $record->getAttribute('activated_at') === null => 'invited',
            default => 'active',
        };
    }

    private static function actor(): Staff
    {
        return RoleResource::actor();
    }
}
