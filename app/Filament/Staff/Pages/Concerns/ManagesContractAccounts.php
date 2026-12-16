<?php

namespace App\Filament\Staff\Pages\Concerns;

use App\Auth\ClientInvitations;
use App\Auth\PeopleCsvImport;
use App\Auth\StaffContracts;
use App\ContractEngine\AccountAddresses as AccountAddressesEngine;
use App\ContractEngine\AccountTree;
use App\ContractEngine\Blocks\StructureLimitsBlock;
use App\ContractEngine\StructureLimits;
use App\Filament\Outcome;
use App\Filament\Staff\Pages\AccountAddresses;
use App\Filament\Staff\Pages\AccountsPage;
use App\Filament\Staff\Pages\ContractBuilder;
use App\Filament\Staff\Pages\PeopleDirectory;
use App\Models\Account;
use App\Models\ClientRole;
use App\Models\Contract;
use App\Models\Membership;
use App\Models\UserInvitation;
use App\Support\ContractContext;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Illuminate\Validation\Rule;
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
    /** The name typed in the inline "Add an account" row of the tree. */
    public string $newAccountName = '';

    /** The account the inline row adds under; the head office when empty. */
    public ?int $newAccountParent = null;

    /** The inline "Add people" row of the People card. */
    public string $newPersonName = '';

    public string $newPersonEmail = '';

    public ?int $newPersonAccount = null;

    public string $newPersonRole = '';

    /** The inline "Add an account" row: a new branch, saved at once through AccountTree (permission and contract checked again there). */
    public function addAccountInline(): void
    {
        abort_unless(self::permits(AccountTree::CREATE_PERMISSION), 403);
        $this->enterContract();
        $parent = $this->newAccountParent ?? app(AccountTree::class)->headOffice()?->getKey();
        abort_if($parent === null, 404);
        $this->resetErrorBag('newAccountName');

        if (trim($this->newAccountName) === '') {
            $this->addError('newAccountName', 'Type a name for the account.');

            return;
        }

        if (Outcome::run(fn () => app(AccountTree::class)->addBranch((int) $parent, $this->newAccountName, $this->staff()), 'Branch added')) {
            $this->newAccountName = '';
            $this->newAccountParent = null;
        }
    }

    public function renameAccountInline(int $accountId, string $name): void
    {
        abort_unless(self::permits(AccountTree::UPDATE_PERMISSION), 403);
        $this->enterContract();
        Outcome::run(fn () => app(AccountTree::class)->rename($accountId, $name, $this->staff()), 'Account renamed');
    }

    public function moveAccountInline(int $accountId, int $parentId): void
    {
        abort_unless(self::permits(AccountTree::UPDATE_PERMISSION), 403);
        $this->enterContract();
        Outcome::run(fn () => app(AccountTree::class)->move($accountId, $parentId, $this->staff()), 'Account moved');
    }

    public function deactivateAccountInline(int $accountId): void
    {
        abort_unless(self::permits(AccountTree::UPDATE_PERMISSION), 403);
        $this->enterContract();
        Outcome::run(fn () => app(AccountTree::class)->deactivate($accountId, $this->staff()), 'Account deactivated');
    }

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
            ->action(fn (array $data) => $this->invitePerson((string) $data['name'], (string) $data['email'], (int) $data['account_id'], (string) $data['role']));
    }

    /** One person invited, from the modal or the inline row: the engine checks the permission and the contract. */
    protected function invitePerson(string $rawName, string $rawEmail, int $accountId, string $role): bool
    {
        $contract = $this->openContract();
        $name = trim((string) preg_replace('/\p{Cc}/u', '', $rawName));
        $email = mb_strtolower(trim($rawEmail));

        return Outcome::run(fn () => $role === 'main'
            ? app(ClientInvitations::class)->inviteMainAdmin($contract, $name, $email, $accountId, $this->staff())
            : app(ClientInvitations::class)->inviteNewByStaff($contract, $name, $email, $accountId, (int) $role, $this->staff(), true),
            $this->heldOrSent());
    }

    /** The inline "Add people" row of the People card: validated here, then the same path as the modal. */
    public function addPersonInline(): void
    {
        abort_unless(self::permits(ClientInvitations::STAFF_PERMISSION), 403);
        $this->enterContract();

        $data = $this->validate([
            'newPersonName' => ['required', 'string', 'max:255'],
            'newPersonEmail' => ['required', 'email', 'max:255'],
            'newPersonAccount' => ['required', 'integer', Rule::in(array_keys($this->signInAccounts()))],
            'newPersonRole' => ['required', 'string', Rule::in(array_map('strval', array_keys($this->roleOptions())))],
        ]);

        if ($this->invitePerson($data['newPersonName'], $data['newPersonEmail'], (int) $data['newPersonAccount'], $data['newPersonRole'])) {
            $this->reset('newPersonName', 'newPersonEmail', 'newPersonRole');
        }
    }

    /** @return array<string, mixed> what the People card shows: the latest people, the held invitations and the form's choices. */
    protected function peopleView(): array
    {
        $see = self::canSeePeople();
        $base = Membership::query()->where('is_recipient', false);
        $held = UserInvitation::query()->held()->pluck('membership_id')->all();
        $rows = $see ? (clone $base)->with(['user', 'account', 'role'])->orderByDesc('id')->limit(4)->get()->map(fn (Membership $person): array => [
            'name' => (string) $person->user?->name,
            'account' => (string) $person->account?->name,
            'department' => $person->department,
            'employment' => $person->employment_type,
            'role' => $person->is_main_admin ? 'Main admin' : (string) $person->role?->name,
            'invite' => match (true) {
                $person->left_on !== null => 'Left',
                ! $person->isActive() => 'Deactivated',
                in_array($person->getKey(), $held, true) => 'Held',
                $person->user?->getAttribute('activated_at') === null => 'Pending',
                default => 'Active',
            },
        ])->all() : [];

        return [
            'rows' => $rows,
            'total' => $see ? (clone $base)->whereNull('left_on')->whereNull('deactivated_at')->count() : 0,
            'seePeople' => $see,
            'canInvite' => self::permits(ClientInvitations::STAFF_PERMISSION),
            'heldCount' => count($held),
            'invitesHeld' => app(ClientInvitations::class)->holdsInvitations(),
            'accounts' => $this->signInAccounts(),
            'roles' => $this->roleOptions(),
            'limits' => app(StructureLimits::class)->usage(),
            'directoryUrl' => PeopleDirectory::canAccess() ? PeopleDirectory::getUrl() : null,
        ];
    }

    protected function importAction(): Action
    {
        return Action::make('importPeople')
            ->label('Import people')->icon('heroicon-m-arrow-up-tray')->color('gray')
            ->visible(fn (): bool => self::permits(ClientInvitations::STAFF_PERMISSION))
            ->modalHeading('Import people from a CSV file')
            ->modalDescription('Columns: name, email, account and (optional) role. “account” is a name from this contract, such as East or Head office › East. Up to '.PeopleCsvImport::MAX_ROWS.' people, 256 KB. Each row is checked on its own.')
            ->schema([
                FileUpload::make('file')->label('CSV file')->required()->storeFiles(false)
                    ->acceptedFileTypes(['text/csv', 'text/plain', 'application/csv', 'application/vnd.ms-excel'])
                    ->maxSize((int) (PeopleCsvImport::MAX_BYTES / 1024)),
                Toggle::make('send')->label('Invite them')->default(true)
                    ->helperText('Before the contract is published invitations are held and nothing is emailed. Off: people are added with no invitation.'),
            ])
            ->action(function (array $data): void {
                $file = $data['file'] ?? null;
                $file = is_array($file) ? (array_values($file)[0] ?? null) : $file;
                abort_unless($file instanceof TemporaryUploadedFile, 422);

                $report = null;
                $ran = Outcome::run(function () use ($file, $data, &$report): void {
                    $report = app(PeopleCsvImport::class)->import($this->openContract(), (string) file_get_contents($file->getRealPath()), (bool) ($data['send'] ?? false), $this->staff());
                }, 'Import finished');

                if ($ran && $report !== null) {
                    $this->reportImport($report);
                }
            });
    }

    /** @param array{created: int, invited: int, held: int, errors: list<array{row: int, message: string}>} $report */
    protected function reportImport(array $report): void
    {
        $lines = array_map(fn (array $error): string => 'Row '.$error['row'].': '.$error['message'], array_slice($report['errors'], 0, 20));

        if (count($report['errors']) > 20) {
            $lines[] = '… and '.(count($report['errors']) - 20).' more.';
        }

        $note = Notification::make()
            ->title($report['created'].' '.($report['created'] === 1 ? 'person' : 'people').' added'.($report['invited'] > 0 ? ', '.$report['invited'].' invited' : '').($report['held'] > 0 ? ', '.$report['held'].' invitations held until you publish' : ''))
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
                Select::make('parent_id')->label('Under')->options(fn (): array => app(AccountTree::class)->addTargets())->required()->searchable(),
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
            'levelNames' => $this->levelNames(),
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
            'limits' => app(StructureLimits::class)->usage(),
            'limitsUrl' => ContractBuilder::canAccess() ? ContractBuilder::getUrl(['contract' => $this->contract()->slug]) : null,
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

    /** The level names in force on screen: what is typed in Levels and limits now (the draft), else the live ones, else the defaults. @return list<string> */
    protected function levelNames(): array
    {
        $typed = array_values(array_filter(array_map(fn (mixed $name): string => is_string($name) ? trim($name) : '', (array) ((property_exists($this, 'data') ? $this->data : [])['structure_limits']['level_names'] ?? [])), fn (string $name): bool => $name !== ''));

        return $typed !== [] ? $typed : (app(StructureLimits::class)->settings()['level_names'] ?: StructureLimitsBlock::DEFAULT_NAMES);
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
