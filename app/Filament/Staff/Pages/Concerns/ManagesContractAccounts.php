<?php

namespace App\Filament\Staff\Pages\Concerns;

use App\Auth\ClientAccessRefused;
use App\Auth\ClientInvitations;
use App\Auth\PeopleCsvImport;
use App\Auth\Recipients;
use App\Auth\StaffContracts;
use App\ContractEngine\AccountAddresses as AccountAddressesEngine;
use App\ContractEngine\AccountTree;
use App\ContractEngine\ContractParts;
use App\ContractEngine\StructureLimits;
use App\Enums\AustralianState;
use App\Enums\ContractPartName;
use App\Filament\Outcome;
use App\Filament\Staff\Pages\AccountAddresses;
use App\Filament\Staff\Pages\AccountsPage;
use App\Filament\Staff\Pages\ContractBlueprint;
use App\Models\Account;
use App\Models\ClientRole;
use App\Models\Contract;
use App\Models\Membership;
use App\Support\ContractContext;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Lunar\Admin\Models\Staff;

/**
 * The accounts tree and people actions shared by the contract hub and the guided set-up: add,
 * rename, move and deactivate accounts, the sign-in switch, inviting a person and importing a CSV.
 * The host page locks `contractId`, sets the contract context on every request, and has `$selected`
 * and `canSeePeople()`. Every action asks the engine, which checks the permission and the contract
 * again. While the contract has no published version every invitation is held (ClientInvitations).
 */
trait ManagesContractAccounts
{
    protected function heldOrSent(): string
    {
        return app(ClientInvitations::class)->holdsInvitations() ? 'Invitation saved. It is held until you publish.' : 'Invitation sent';
    }

    public function invitePeopleAction(): Action
    {
        return Action::make('invitePeople')
            ->label('Invite people')->icon('heroicon-m-user-plus')
            ->visible(fn (): bool => self::permits(ClientInvitations::STAFF_PERMISSION))
            ->modalHeading('Invite a person')
            ->modalDescription(fn (): string => (app(ClientInvitations::class)->holdsInvitations() ? 'The contract is not published yet, so the invitation is held and no email is sent until you publish. ' : 'They get an email to set a password. ').'To invite many people at once, use “Import people”.')
            ->fillForm(fn (array $arguments): array => ['account_id' => $arguments['account'] ?? app(AccountTree::class)->headOffice()?->getKey()])
            ->schema([
                TextInput::make('name')->label('Their name')->required()->maxLength(255),
                TextInput::make('email')->label('Their email')->email()->required()->maxLength(255),
                Select::make('account_id')->label('Their account')->options(fn (): array => $this->signInAccounts())->required()->searchable(),
                Select::make('role')->label('Their role')->options(fn (): array => $this->roleOptions())->required()
                    ->helperText('A contract has one main admin. The main admin then invites their own people.'),
            ])
            ->action(function (array $data): void {
                $contract = $this->openContract();
                $name = trim((string) preg_replace('/\p{Cc}/u', '', (string) $data['name']));
                $email = mb_strtolower(trim((string) $data['email']));

                Outcome::run(fn () => $data['role'] === 'main'
                    ? app(ClientInvitations::class)->inviteMainAdmin($contract, $name, $email, (int) $data['account_id'], $this->staff())
                    : app(ClientInvitations::class)->inviteNewByStaff($contract, $name, $email, (int) $data['account_id'], (int) $data['role'], $this->staff(), true),
                    $this->heldOrSent());
            });
    }

    /**
     * The Main admin step's "Invite by email": the same service, permission, limits and held-until-publish rule as "Invite people" with the
     * main admin role, with the account asked as "Place them in" (the head office by default).
     */
    public function inviteMainAdminAction(): Action
    {
        return Action::make('inviteMainAdmin')
            ->label('Invite by email')->icon('heroicon-m-envelope')->color('gray')
            ->visible(fn (): bool => self::permits(ClientInvitations::STAFF_PERMISSION))
            ->modalHeading('Invite the main admin')
            ->modalDescription(fn (): string => app(ClientInvitations::class)->holdsInvitations() ? 'The contract is not live yet, so the invitation is held and no email is sent until it goes live.' : 'They get an email to set a password.')
            ->fillForm(fn (): array => ['account_id' => app(AccountTree::class)->headOffice()?->getKey()])
            ->schema([
                TextInput::make('name')->label('Their name')->required()->maxLength(255),
                TextInput::make('email')->label('Their email')->email()->required()->maxLength(255),
                Select::make('account_id')->label('Place them in')->options(fn (): array => $this->signInAccounts())->required()->searchable()
                    ->hintIcon('heroicon-o-information-circle', 'The main admin belongs to the head office unless you choose another account.'),
            ])
            ->action(function (array $data): void {
                $name = trim((string) preg_replace('/\p{Cc}/u', '', (string) $data['name']));
                $email = mb_strtolower(trim((string) $data['email']));

                Outcome::run(fn () => app(ClientInvitations::class)->inviteMainAdmin($this->openContract(), $name, $email, (int) $data['account_id'], $this->staff()), $this->heldOrSent());
            });
    }

    /** The Main admin step's "Choose a person": somebody already in this contract becomes its main admin (ClientInvitations::chooseMainAdmin). */
    public function chooseMainAdminAction(): Action
    {
        return Action::make('chooseMainAdmin')
            ->label('Choose a person already here')->icon('heroicon-m-user')->color('gray')
            ->visible(fn (): bool => self::permits(ClientInvitations::STAFF_PERMISSION) && self::canSeePeople())
            ->modalHeading('Choose the main admin')
            ->fillForm(fn (): array => ['account_id' => app(AccountTree::class)->headOffice()?->getKey()])
            ->schema([
                Select::make('membership_id')->label('Person')->required()->searchable()
                    ->getSearchResultsUsing(fn (string $search): array => $this->mainAdminCandidates($search))
                    ->getOptionLabelUsing(fn (mixed $value): ?string => $this->mainAdminCandidates('', is_numeric($value) ? (int) $value : 0)[(int) $value] ?? null),
                Select::make('account_id')->label('Place them in')->options(fn (): array => $this->signInAccounts())->required()->searchable()
                    ->hintIcon('heroicon-o-information-circle', 'The main admin belongs to the head office unless you choose another account.'),
            ])
            ->action(fn (array $data) => Outcome::run(
                fn () => app(ClientInvitations::class)->chooseMainAdmin($this->openContract(), (int) $data['membership_id'], (int) $data['account_id'], $this->staff()),
                'Main admin chosen',
            ));
    }

    /**
     * Up to 50 people of this contract who could become main admin (active, signing in, not the main admin), by name or email. Only for a
     * person who may see people at all; the contract scope keeps every other contract's people out.
     *
     * @return array<int, string> membership id => "Name (email)"
     */
    protected function mainAdminCandidates(string $search, ?int $only = null): array
    {
        abort_unless(self::permits(ClientInvitations::STAFF_PERMISSION) && self::canSeePeople(), 403);
        $this->enterContract();

        $like = '%'.addcslashes($search, '%_\\').'%';

        return Membership::query()->with('user')->where('is_main_admin', false)->where('is_recipient', false)->whereNull('left_on')->whereNull('deactivated_at')
            ->when($only !== null, fn ($query) => $query->whereKey($only))
            ->when($search !== '', fn ($query) => $query->whereHas('user', fn ($user) => $user->where(fn ($match) => $match->whereLike('name', $like)->orWhereLike('email', $like))))
            ->orderBy('id')->limit(50)->get()
            ->mapWithKeys(fn (Membership $person): array => [$person->getKey() => (string) $person->user?->name.' ('.$person->user?->email.')'])->all();
    }

    /** The "Address" button of a site on the People and places step: the delivery address, through AccountAddresses::save (the same checks as the Addresses page). */
    public function editSiteAddressAction(): Action
    {
        return Action::make('editSiteAddress')
            ->label('Address')->icon('heroicon-m-map-pin')
            ->authorize(fn (): bool => self::permits(AccountAddressesEngine::PERMISSION))
            ->fillForm(fn (array $arguments): array => array_combine(Account::ADDRESS_FIELDS, array_map(
                fn (string $field): mixed => $this->account($arguments)->getAttribute($field) instanceof AustralianState ? $this->account($arguments)->address_state?->value : $this->account($arguments)->getAttribute($field),
                Account::ADDRESS_FIELDS,
            )))
            ->schema([
                TextInput::make('address_recipient')->label('Recipient')->maxLength(100)->hintIcon('heroicon-o-information-circle', 'The person or team who receives the parcels.'),
                TextInput::make('address_line_one')->label('Address line 1')->maxLength(100),
                TextInput::make('address_line_two')->label('Address line 2')->maxLength(100),
                TextInput::make('address_suburb')->label('Suburb')->maxLength(60),
                Select::make('address_state')->label('State')->options(AustralianState::options()),
                TextInput::make('address_postcode')->label('Postcode')->length(4),
                TextInput::make('address_phone')->label('Phone')->tel()->maxLength(20),
                TextInput::make('address_instructions')->label('Delivery instructions')->maxLength(200)->hintIcon('heroicon-o-information-circle', 'For the courier, for example “Leave at reception”.'),
            ])
            ->action(function (array $arguments, array $data): void {
                $account = $this->account($arguments);

                // The sub-agent switch is not asked here, so it is kept as it is.
                Outcome::run(fn () => app(AccountAddressesEngine::class)->save($account, [...$data, 'is_sub_agent' => $account->is_sub_agent], $this->staff()), 'Address saved');
            });
    }

    /**
     * Adds a person with no sign-in ("Who signs in and orders?": only managers). They are never invited; a manager who sees them orders for them. The engine
     * (Recipients::addByStaff) checks the permission, the contract, the setting, the account and the role again.
     */
    public function addWithoutLoginAction(): Action
    {
        return Action::make('addWithoutLogin')
            ->label('Add a person without a sign-in')->icon('heroicon-m-user-plus')
            ->visible(fn (): bool => self::permits(ClientInvitations::STAFF_PERMISSION) && app(StructureLimits::class)->managersOnly())
            ->modalHeading('Add a person without a sign-in')
            ->fillForm(fn (array $arguments): array => ['account_id' => $arguments['account'] ?? app(AccountTree::class)->headOffice()?->getKey()])
            ->schema([
                TextInput::make('name')->label('Their name')->required()->minLength(2)->maxLength(Recipients::MAX_NAME)
                    ->hintIcon('heroicon-o-information-circle', 'They get no email and never sign in: their manager orders for them. To add many at once, use Import people and leave the email empty.'),
                Select::make('account_id')->label('Their account')->options(fn (): array => app(AccountTree::class)->paths())->required()->searchable(),
                Select::make('role')->label('Their role')->options(fn (): array => ClientRole::query()->where('level', '<', ClientRole::MAIN_ADMIN_LEVEL)->orderBy('level')->pluck('name', 'id')->all())->required()
                    ->hintIcon('heroicon-o-information-circle', 'Give a role below their manager’s, so the manager sees them and can order for them.'),
            ])
            ->action(fn (array $data) => Outcome::run(
                fn () => app(Recipients::class)->addByStaff($this->openContract(), (string) $data['name'], (int) $data['account_id'], (int) $data['role'], $this->staff()),
                'Person added. They have no sign-in.',
            ));
    }

    /** The import, by the name the People and sites buttons use. */
    public function importPeopleAction(): Action
    {
        return $this->importAction();
    }

    protected function importAction(): Action
    {
        return Action::make('importPeople')
            ->label('Import people')->icon('heroicon-m-arrow-up-tray')->color('gray')
            ->visible(fn (): bool => self::permits(ClientInvitations::STAFF_PERMISSION))
            ->modalHeading('Import people from a CSV file')
            ->modalDescription(fn (): string => 'Columns: name, email, account and (optional) role, department, job title and employment type. “account” is a name from this contract, such as East or Head office › East. Department, job title and employment type must be on the contract’s Staff details lists. '
                .(app(StructureLimits::class)->managersOnly() ? 'Only managers sign in: leave the email empty for staff, and they are added without a sign-in. ' : '')
                .'Up to '.PeopleCsvImport::MAX_ROWS.' people, 256 KB. Each row is checked on its own.')
            ->schema([
                FileUpload::make('file')->label('CSV file')->required()->storeFiles(false)
                    ->acceptedFileTypes(['text/csv', 'text/plain', 'application/csv', 'application/vnd.ms-excel'])
                    ->maxSize((int) (PeopleCsvImport::MAX_BYTES / 1024))
                    ->live()->afterStateUpdated(fn (Get $get, Set $set) => $set('columns', $this->unknownColumnRows($get('file')))),
                // A column the contract has no field for is never dropped silently: each one is answered before anything is saved (plan 1d).
                Repeater::make('columns')->label('Columns this contract doesn’t have')->default([])
                    ->hintIcon('heroicon-o-information-circle', 'Add it makes a text field for each person in Staff details, named after the column, then imports its values. Ignore it imports the rest without that column.')
                    ->schema([
                        Hidden::make('column'),
                        Hidden::make('label'),
                        Hidden::make('rows'),
                        Radio::make('answer')->hiddenLabel()->inline()->required()
                            ->options([PeopleCsvImport::ADD => 'Add it', PeopleCsvImport::IGNORE => 'Ignore it'])
                            ->disableOptionWhen(fn (string $value): bool => $value === PeopleCsvImport::ADD && ! self::permits(ContractParts::UPDATE_PERMISSION)),
                    ])
                    ->itemLabel(fn (array $state): string => '“'.($state['label'] ?? '').'”: '.($state['rows'] ?? 0).' '.(($state['rows'] ?? 0) === 1 ? 'row has' : 'rows have').' a value')
                    ->addable(false)->deletable(false)->reorderable(false)
                    ->visible(fn (Get $get): bool => filled($get('columns'))),
                Toggle::make('send')->label('Invite them')->default(true)
                    ->helperText('Before the contract is published invitations are held and nothing is emailed. Off: people are added with no invitation.'),
            ])
            ->action(function (array $data): void {
                $file = $data['file'] ?? null;
                $file = is_array($file) ? (array_values($file)[0] ?? null) : $file;
                abort_unless($file instanceof TemporaryUploadedFile, 422);

                $report = null;
                $ran = Outcome::run(function () use ($file, $data, &$report): void {
                    $answers = collect((array) ($data['columns'] ?? []))->mapWithKeys(fn (mixed $row): array => is_array($row) ? [(string) ($row['column'] ?? '') => (string) ($row['answer'] ?? '')] : [])->all();
                    $report = app(PeopleCsvImport::class)->import($this->openContract(), (string) file_get_contents($file->getRealPath()), (bool) ($data['send'] ?? false), $this->staff(), $answers);
                }, 'Import finished');

                if ($ran && $report !== null) {
                    $this->reportImport($report);
                }
            });
    }

    /**
     * The file's columns that this contract has no field for, as rows for the answer list. A file that can't be read lists nothing:
     * the import shows why when it runs.
     *
     * @return list<array{column: string, label: string, rows: int, answer: null}>
     */
    private function unknownColumnRows(mixed $state): array
    {
        $file = is_array($state) ? (array_values($state)[0] ?? null) : $state;

        if (! $file instanceof TemporaryUploadedFile) {
            return [];
        }

        try {
            $columns = app(PeopleCsvImport::class)->unknownColumns($this->openContract(), (string) file_get_contents($file->getRealPath()), $this->staff());
        } catch (ClientAccessRefused) {
            return [];
        }

        return array_map(fn (array $column): array => [...$column, 'answer' => null], $columns);
    }

    /** @param array{created: int, invited: int, held: int, without_login: int, errors: list<array{row: int, message: string}>} $report */
    protected function reportImport(array $report): void
    {
        $lines = array_map(fn (array $error): string => 'Row '.$error['row'].': '.$error['message'], array_slice($report['errors'], 0, 20));

        if (count($report['errors']) > 20) {
            $lines[] = '… and '.(count($report['errors']) - 20).' more.';
        }

        $note = Notification::make()
            ->title($report['created'].' '.($report['created'] === 1 ? 'person' : 'people').' added'.($report['invited'] > 0 ? ', '.$report['invited'].' invited' : '').($report['held'] > 0 ? ', '.$report['held'].' invitations held until you publish' : '').($report['without_login'] > 0 ? ', '.$report['without_login'].' without a sign-in' : ''))
            ->body($lines === [] ? null : implode("\n", $lines))
            ->persistent();

        ($report['errors'] === [] ? $note->success() : $note->warning())->send();
    }

    public function addBranchAction(): Action
    {
        return Action::make('addBranch')
            ->label('Add branch')->icon('heroicon-m-plus')
            ->authorize(fn (): bool => self::permits(AccountTree::CREATE_PERMISSION))
            ->modalHeading('Add a branch')
            ->fillForm(fn (array $arguments): array => ['parent_id' => $arguments['account'] ?? app(AccountTree::class)->headOffice()?->getKey()])
            ->schema([
                TextInput::make('name')->label('Branch name')->required()->maxLength(100),
                Select::make('parent_id')->label('Under')->options(fn (): array => app(AccountTree::class)->paths())->required()->searchable(),
            ])
            ->action(fn (array $data) => Outcome::run(fn () => app(AccountTree::class)->addBranch((int) $data['parent_id'], (string) $data['name'], $this->staff()), 'Branch added'));
    }

    public function renameAccountAction(): Action
    {
        return Action::make('renameAccount')
            ->label('Rename')->icon('heroicon-m-pencil-square')
            ->authorize(fn (): bool => self::permits(AccountTree::UPDATE_PERMISSION))
            ->fillForm(fn (array $arguments): array => ['name' => $this->account($arguments)->name])
            ->schema([TextInput::make('name')->label('Name')->required()->maxLength(100)])
            ->action(fn (array $arguments, array $data) => Outcome::run(fn () => app(AccountTree::class)->rename($this->account($arguments)->id, (string) $data['name'], $this->staff()), 'Account renamed'));
    }

    public function moveAccountAction(): Action
    {
        return Action::make('moveAccount')
            ->label('Move to')->icon('heroicon-m-arrows-pointing-out')
            ->authorize(fn (): bool => self::permits(AccountTree::UPDATE_PERMISSION))
            ->fillForm(fn (array $arguments): array => ['parent_id' => $this->account($arguments)->parent_id])
            ->schema(fn (array $arguments): array => [
                Select::make('parent_id')->label('Move under')->options(fn (): array => app(AccountTree::class)->moveTargets($this->account($arguments)->id))->required()->searchable(),
            ])
            ->action(fn (array $arguments, array $data) => Outcome::run(fn () => app(AccountTree::class)->move($this->account($arguments)->id, (int) $data['parent_id'], $this->staff()), 'Account moved'));
    }

    public function deactivateAccountAction(): Action
    {
        return Action::make('deactivateAccount')
            ->label('Deactivate')->icon('heroicon-m-archive-box')->color('danger')
            ->authorize(fn (): bool => self::permits(AccountTree::UPDATE_PERMISSION))
            ->requiresConfirmation()
            ->modalDescription('The branch stops appearing for ordering. It must have no branches or people under it. It can be restored from the recycle bin.')
            ->action(fn (array $arguments) => Outcome::run(fn () => app(AccountTree::class)->deactivate($this->account($arguments)->id, $this->staff()), 'Account deactivated'));
    }

    /** Cancels one person's held invitation. The engine checks the permission and that it is this contract's. */
    public function cancelHeldInvitation(int $membershipId): void
    {
        $this->enterContract();
        Outcome::run(fn () => app(ClientInvitations::class)->cancelHeld($this->openContract(), $membershipId, $this->staff()), 'Held invitation cancelled');
    }

    public function selectAccount(int $accountId): void
    {
        abort_unless(self::permits(AccountsPage::VIEW_PERMISSION), 403);
        $this->enterContract();
        abort_if(Account::query()->whereKey($accountId)->doesntExist(), 404);
        $this->selected = $accountId;
    }

    /** The "People can sign in under it" switch on one account of the tree. */
    public function setSignIn(int $accountId, bool $allowed): void
    {
        abort_unless(self::permits(AccountAddressesEngine::PERMISSION), 403);
        $this->enterContract();

        $account = Account::query()->find($accountId); // this contract only: another contract's id finds nothing
        abort_if($account === null, 404);

        Outcome::run(fn () => app(AccountAddressesEngine::class)->setSubAgent($account, ! $allowed, $this->staff()), $allowed ? 'People can now sign in under this account' : 'This account is now a sub-agent');
    }

    /** @return array<string, mixed> */
    protected function accountsView(): array
    {
        $accounts = Account::query()->orderBy('name')->get();
        $byParent = $accounts->groupBy(fn (Account $account): int => (int) $account->parent_id);
        $people = Membership::query()->where('is_recipient', false)->whereNull('left_on')->whereNull('deactivated_at')->pluck('account_id')->countBy();
        $rows = [];
        $walk = function (int $parent, int $depth) use (&$walk, $byParent, $people, &$rows): void {
            foreach ($byParent->get($parent, collect()) as $account) {
                $rows[] = ['account' => $account, 'depth' => $depth, 'people' => (int) ($people[$account->id] ?? 0)];
                $walk($account->id, $depth + 1);
            }
        };
        $walk(0, 0);

        $admins = self::canSeePeople() ? Membership::query()->with('user')->where('is_main_admin', true)->whereNull('deactivated_at')->get() : collect();
        $selected = $accounts->firstWhere('id', $this->selected) ?? $accounts->firstWhere('parent_id', null);

        return [
            'rows' => $rows,
            'mainAdmins' => $admins->mapWithKeys(fn (Membership $admin): array => [$admin->account_id => (string) $admin->user?->name])->all(),
            'showAdmin' => self::canSeePeople(),
            'admin' => $admins->first(),
            'selected' => $selected,
            'selectedPeople' => $selected === null ? 0 : (int) ($people[$selected->id] ?? 0),
            'canInvite' => self::permits(ClientInvitations::STAFF_PERMISSION),
            'canEdit' => self::permits(AccountTree::UPDATE_PERMISSION),
            'canAdd' => self::permits(AccountTree::CREATE_PERMISSION),
            'addressUrl' => AccountAddresses::canAccess() ? AccountAddresses::getUrl(['contract' => $this->contract()->slug]) : null,
            // Invites are held until the first publish (ClientInvitations::holdsInvitations), then sent at once.
            'invitesHeld' => app(ClientInvitations::class)->holdsInvitations(),
            'managersOnly' => app(StructureLimits::class)->managersOnly(),
            'limits' => app(StructureLimits::class)->usage(),
            'limitsUrl' => ContractBlueprint::canAccess() ? ContractBlueprint::urlFor($this->contract()->slug, ContractPartName::PeopleAccounts->value) : null,
        ];
    }

    /** @return array<int, string> */
    protected function signInAccounts(): array
    {
        $tree = app(AccountTree::class);

        return array_filter($tree->paths(), fn (int $id): bool => $tree->allowsSignIn($id), ARRAY_FILTER_USE_KEY);
    }

    /** @return array<int|string, string> */
    protected function roleOptions(): array
    {
        $roles = ClientRole::query()->where('level', '<', ClientRole::MAIN_ADMIN_LEVEL)->orderBy('level')->pluck('name', 'id')->all();
        $hasMain = Membership::query()->where('is_main_admin', true)->whereNull('deactivated_at')->exists();

        return $hasMain ? $roles : ['main' => 'Main admin (the contract has none yet)'] + $roles;
    }

    /** @param array<string, mixed> $arguments */
    protected function account(array $arguments): Account
    {
        $id = $arguments['account'] ?? null;
        abort_unless(is_numeric($id), 404);

        return Account::query()->find((int) $id) ?? abort(404);
    }

    protected function openContract(): Contract
    {
        return StaffContracts::query()->find($this->contractId) ?? abort(404);
    }

    protected function contract(): Contract
    {
        return app(ContractContext::class)->contract();
    }

    protected function enterContract(): void
    {
        // Checked on every request: a contract the person may no longer see is a 404.
        app(ContractContext::class)->set($this->openContract());
    }

    protected function staff(): Staff
    {
        $by = Filament::auth()->user();
        abort_unless($by instanceof Staff, 403);

        return $by;
    }
}
