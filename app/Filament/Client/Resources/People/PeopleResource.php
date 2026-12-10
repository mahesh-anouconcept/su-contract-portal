<?php

namespace App\Filament\Client\Resources\People;

use App\Auth\ClientAccess;
use App\Auth\ClientInvitations;
use App\Auth\ClientPermissions;
use App\ContractEngine\PersonAddresses;
use App\Filament\Client\Pages\MyDetails;
use App\Filament\Client\Resources\People\Pages\ManagePeople;
use App\Filament\Outcome;
use App\Models\Account;
use App\Models\ClientRole;
use App\Models\Membership;
use App\Models\PersonAddress;
use App\People\Leavers;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Override;

/**
 * A client admin's team: the people below their level in their own part of the organisation (see
 * down, never sideways). Every change goes through ClientAccess or ClientInvitations, which apply
 * the rules again; the buttons only hide what those would refuse anyway.
 */
class PeopleResource extends Resource
{
    protected static ?string $model = Membership::class;

    protected static ?string $slug = 'people';

    protected static ?string $modelLabel = 'person';

    protected static ?string $pluralModelLabel = 'people';

    protected static ?string $navigationLabel = 'People';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-users';

    protected static ?int $navigationSort = 10;

    protected static bool $isGloballySearchable = false;

    #[Override]
    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['user', 'role', 'account'])->withExists('addresses')
                ->whereIn('contract_user.id', self::visibleIds()))
            ->defaultSort('id')
            ->columns([
                TextColumn::make('user.name')->label('Name')->searchable(),
                TextColumn::make('user.email')->label('Email')->searchable(query: fn (Builder $query, string $search): Builder => $query->where('is_recipient', false)
                    ->whereHas('user', fn (Builder $user) => $user->where('email', 'like', '%'.mb_strtolower($search).'%')))->copyable(fn (Membership $record): bool => ! $record->is_recipient)->formatStateUsing(fn (string $state, Membership $record): string => $record->is_recipient ? '' : $state),
                TextColumn::make('account.name')->label('Branch'),
                TextColumn::make('role.name')->label('Role')->badge(),
                TextColumn::make('address_state')
                    ->label('Address')
                    ->visible(fn (): bool => self::actorCan(ClientPermissions::MANAGE_ADDRESSES))
                    ->state(fn (Membership $record): string => $record->addresses_exists ? 'Has address' : 'No address')
                    ->badge()
                    ->color(fn (string $state): string => $state === 'No address' ? 'warning' : 'gray'),
                TextColumn::make('status')
                    ->label('Status')
                    ->state(fn (Membership $record): string => self::status($record))
                    ->badge()
                    ->color(fn (string $state): string => match (true) {
                        $state === 'Active' => 'success',
                        $state === 'Invited' => 'warning',
                        $state === 'Recipient (no login)' => 'info',
                        default => 'gray',
                    }),
            ])
            ->filters([
                Filter::make('left')
                    ->label('Leavers only')
                    ->query(fn (Builder $query): Builder => $query->whereNotNull('left_on')),
                Filter::make('no_address')
                    ->label('No address')
                    ->visible(fn (): bool => self::actorCan(ClientPermissions::MANAGE_ADDRESSES))
                    ->query(fn (Builder $query): Builder => $query->whereDoesntHave('addresses')),
            ])
            ->emptyStateIcon('heroicon-o-users')
            ->emptyStateHeading('Nobody here yet')
            ->emptyStateDescription('Invite someone with the “Invite person” button.')
            ->recordActions([
                ActionGroup::make([
                    self::addressAction(),
                    self::changeRoleAction(),
                    self::moveAction(),
                    self::resendAction(),
                    self::setActiveAction(false),
                    self::setActiveAction(true),
                    self::markLeaverAction(),
                ])->label('Actions')->button()->size('sm'),
            ]);
    }

    #[Override]
    public static function getPages(): array
    {
        return ['index' => ManagePeople::route('/')];
    }

    public static function inviteAction(): Action
    {
        return Action::make('invite')
            ->label('Invite person')
            ->icon('heroicon-m-envelope')
            ->authorize('create')
            ->modalHeading('Invite a person')
            ->modalDescription('They get an email with a link to set their password. The link lasts 72 hours.')
            ->modalSubmitActionLabel('Send invitation')
            ->modalWidth(Width::Large)
            ->schema([
                TextInput::make('name')->label('Name')->required()->maxLength(255),
                TextInput::make('email')->label('Email')->email()->required()->maxLength(255),
                self::accountField(),
                self::roleField(),
            ])
            ->action(fn (array $data) => Outcome::run(
                fn () => app(ClientInvitations::class)->inviteNew((string) $data['name'], (string) $data['email'], (int) $data['account_id'], (int) $data['role_id'], self::actor()),
                'Invitation sent',
            ));
    }

    public static function remindAction(): Action
    {
        return Action::make('remindAddresses')
            ->label('Remind people to add an address')
            ->icon('heroicon-m-bell')
            ->color('gray')
            ->visible(fn (): bool => self::actorCan(ClientPermissions::MANAGE_ADDRESSES))
            ->requiresConfirmation()
            ->modalHeading('Email people with no address?')
            ->modalDescription('Everyone you can see who has no delivery address gets a reminder. Nobody is emailed more than once a week.')
            ->modalSubmitActionLabel('Send reminders')
            ->action(function (): void {
                $actor = self::actor();

                if ($actor === null) {
                    return;
                }

                $sent = null;
                Outcome::run(function () use ($actor, &$sent): void {
                    $sent = app(PersonAddresses::class)->sendReminders($actor);
                }, 'Reminders sent');

                if ($sent !== null && $sent === 0) {
                    Notification::make()->title('Nobody to remind')->body('Everyone has an address, or was reminded in the last week.')->send();
                }
            });
    }

    private static function addressAction(): Action
    {
        return Action::make('address')
            ->label(fn (Membership $record): string => $record->addresses_exists ? 'Change address' : 'Add address')
            ->icon('heroicon-m-map-pin')
            ->authorize(fn (Membership $record): bool => ($actor = self::actor()) !== null && ! $actor->is($record) && app(PersonAddresses::class)->maySee($record, $actor))
            ->modalHeading(fn (Membership $record): string => "Delivery address for {$record->user->name}")
            ->modalWidth(Width::Large)
            ->fillForm(function (Membership $record): array {
                $current = PersonAddress::query()->where('membership_id', $record->id)->orderByDesc('is_default')->orderBy('id')->first();

                return $current === null ? ['label' => 'Home', 'recipient' => $record->user->name] : [
                    ...$current->only([...PersonAddress::FIELDS, 'gnaf_pid']),
                    'state' => $current->state->value,
                ];
            })
            ->schema(MyDetails::formSchema(withDefault: false))
            ->action(function (Membership $record, array $data): void {
                $actor = self::actor();

                if ($actor === null) {
                    return;
                }

                Outcome::run(function () use ($record, $actor, $data): void {
                    $current = PersonAddress::query()->where('membership_id', $record->id)->orderByDesc('is_default')->orderBy('id')->first();
                    app(PersonAddresses::class)->save($record, $current, $data, $actor);
                }, 'Address saved');
            });
    }

    private static function changeRoleAction(): Action
    {
        return Action::make('changeRole')
            ->label('Change role')
            ->icon('heroicon-m-shield-check')
            ->authorize('update')
            ->visible(fn (): bool => self::actorCan(ClientPermissions::ASSIGN_ROLES))
            ->modalHeading(fn (Membership $record): string => "Role for {$record->user->name}")
            ->modalWidth(Width::Medium)
            ->fillForm(fn (Membership $record): array => ['role_id' => $record->client_role_id])
            ->schema([self::roleField()])
            ->action(fn (Membership $record, array $data) => Outcome::run(
                fn () => app(ClientAccess::class)->assignRole($record, (int) $data['role_id'], self::actor()),
                'Role saved',
            ));
    }

    private static function moveAction(): Action
    {
        return Action::make('move')
            ->label('Move to another branch')
            ->icon('heroicon-m-arrows-right-left')
            ->authorize('update')
            ->visible(fn (): bool => (bool) self::actor()?->is_main_admin)
            ->modalWidth(Width::Medium)
            ->fillForm(fn (Membership $record): array => ['account_id' => $record->account_id])
            ->schema([self::accountField()])
            ->action(fn (Membership $record, array $data) => Outcome::run(
                fn () => app(ClientAccess::class)->moveAccount($record, (int) $data['account_id'], self::actor()),
                'Moved',
            ));
    }

    private static function resendAction(): Action
    {
        return Action::make('resend')
            ->label('Resend invitation')
            ->icon('heroicon-m-envelope')
            ->authorize('create')
            ->visible(fn (Membership $record): bool => ! $record->is_recipient && $record->user->getAttribute('activated_at') === null)
            ->requiresConfirmation()
            ->modalHeading('Resend the invitation?')
            ->modalDescription('A new link is emailed and the old link stops working.')
            ->modalSubmitActionLabel('Resend')
            ->action(fn (Membership $record) => Outcome::run(fn () => app(ClientInvitations::class)->resend($record, self::actor()), 'Invitation sent'));
    }

    private static function setActiveAction(bool $active): Action
    {
        return Action::make($active ? 'reactivate' : 'deactivate')
            ->label($active ? 'Reactivate' : 'Deactivate')
            ->icon($active ? 'heroicon-m-arrow-path' : 'heroicon-m-no-symbol')
            ->color($active ? 'gray' : 'danger')
            ->authorize('update')
            ->visible(fn (Membership $record): bool => self::actorCan(ClientPermissions::DEACTIVATE_PEOPLE) && $record->isActive() !== $active && $record->left_on === null)
            ->requiresConfirmation()
            ->modalHeading(fn (Membership $record): string => ($active ? 'Reactivate ' : 'Deactivate ').$record->user->name.'?')
            ->modalDescription($active
                ? 'They can sign in again with their existing password and app code.'
                : 'They are signed out on their next click and can’t sign in again. Their orders and history stay, and you can reactivate them later.')
            ->modalSubmitActionLabel($active ? 'Reactivate' : 'Deactivate')
            ->action(fn (Membership $record) => Outcome::run(
                fn () => app(ClientAccess::class)->setActive($record, $active, self::actor()),
                $active ? 'Reactivated' : 'Deactivated',
            ));
    }

    private static function markLeaverAction(): Action
    {
        return Action::make('markLeaver')
            ->label('Mark as leaver')
            ->icon('heroicon-m-arrow-right-start-on-rectangle')
            ->color('danger')
            ->authorize('update')
            ->visible(fn (Membership $record): bool => self::actorCan(ClientPermissions::DEACTIVATE_PEOPLE) && $record->left_on === null)
            ->requiresConfirmation()
            ->modalHeading(fn (Membership $record): string => "Mark {$record->user->name} as a leaver?")
            ->modalDescription(fn (Membership $record): string => app(Leavers::class)->summary($record))
            ->modalSubmitActionLabel('Mark as leaver')
            ->action(fn (Membership $record) => Outcome::run(
                fn () => app(Leavers::class)->markAsClient($record, self::actor()),
                'Marked as leaver',
            ));
    }

    private static function accountField(): Select
    {
        return Select::make('account_id')
            ->label('Branch')
            ->required()
            ->options(fn (): array => ($actor = self::actor()) === null ? [] : Account::query()
                ->whereIn('id', app(ClientAccess::class)->subtreeOf($actor))->orderBy('name')->pluck('name', 'id')->all())
            ->in(fn (): array => ($actor = self::actor()) === null ? [] : app(ClientAccess::class)->subtreeOf($actor));
    }

    private static function roleField(): Select
    {
        $roles = fn () => ($actor = self::actor()) === null ? collect() : app(ClientAccess::class)->assignableRoles($actor);

        return Select::make('role_id')
            ->label('Role')
            ->helperText('You can give roles below your own.')
            ->required()
            ->options(fn (): array => $roles()->mapWithKeys(fn (ClientRole $role): array => [$role->id => $role->name])->all())
            ->in(fn (): array => $roles()->pluck('id')->all());
    }

    /** @return list<int> */
    private static function visibleIds(): array
    {
        $actor = self::actor();

        return $actor === null ? [] : app(ClientAccess::class)->visibleTo($actor)->pluck('id')->all();
    }

    private static function status(Membership $record): string
    {
        return match (true) {
            $record->left_on !== null => 'Left '.$record->left_on->format('d/m/Y'),
            ! $record->isActive() => 'Deactivated',
            $record->is_recipient => 'Recipient (no login)',
            $record->user->getAttribute('activated_at') === null => 'Invited',
            default => 'Active',
        };
    }

    private static function actorCan(string $permission): bool
    {
        $actor = self::actor();

        return $actor !== null && app(ClientAccess::class)->can($actor, $permission);
    }

    private static function actor(): ?Membership
    {
        return app(ClientAccess::class)->current();
    }
}
