<?php

namespace App\Filament\Staff\Pages;

use App\Allowances\StaffActor as AllowanceStaffActor;
use App\Auth\ClientInvitations;
use App\Auth\PanelAccess;
use App\Auth\StaffContracts;
use App\Auth\StaffPins;
use App\ContractEngine\AccountTree;
use App\ContractEngine\ContractDates;
use App\ContractEngine\ContractGroups;
use App\ContractEngine\ContractLifecycle;
use App\ContractEngine\ContractPublisher;
use App\ContractEngine\ContractVersions;
use App\ContractEngine\TimeWindows;
use App\Enums\ContractStatus;
use App\Filament\Outcome;
use App\Filament\Staff\Hub\OverviewCards;
use App\Filament\Staff\Navigation\SidebarExtras;
use App\Filament\Staff\Pages\Concerns\ManagesContractAccounts;
use App\Filament\Staff\Pages\Concerns\ManagesContractProducts;
use App\Filament\Staff\Support\ContractArea;
use App\Lunar\Models\ContractProduct;
use App\Models\Account;
use App\Models\Contract;
use App\Models\ContractVersion;
use App\Models\Membership;
use App\Models\OrderDetail;
use App\Models\UserInvitation;
use App\Restore\RecycleBin;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Facades\Filament;
use Filament\Forms\Components\Textarea;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View as ViewContract;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Route;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Lunar\Admin\Models\Staff;
use Override;

/**
 * One hub per contract (`/admin/contracts/{slug}`): the header (name, status, version, "Invite
 * people", the portal preview), and tabs for everything staff do to a contract. Overview and People
 * are built here, on the engine classes the older pages use (AccountTree, AccountAddresses,
 * ClientInvitations, ContractSetupProgress). Every other tab is a card that opens the existing page
 * for this contract, shown only to a person who may open that page, so each tab asks for the same
 * permission as the page it leads to.
 *
 * Safety: the contract id is locked; the contract context is set on the first request and on every
 * Livewire request before any record loads, and only a contract the person may see is found (404
 * otherwise). Account and person ids that come from the browser are read inside that contract, and
 * the engine checks the permission again on every write.
 */
class ContractHub extends Page implements HasTable
{
    use InteractsWithTable;
    use ManagesContractAccounts;
    use ManagesContractProducts;

    #[Locked]
    public int $contractId = 0;

    #[Url(as: 'tab')]
    public string $tab = 'overview';

    /** The account whose switches the side panel shows (read inside this contract on every use). */
    public int $selected = 0;

    protected static ?string $slug = 'contracts/hub';

    protected static ?string $title = 'Contract hub';

    protected static bool $shouldRegisterNavigation = false;

    public static function getRoutePath(Panel $panel): string
    {
        return '/contracts/{contract}/overview';
    }

    public static function getRelativeRouteName(Panel $panel): string
    {
        return 'contract-hub';
    }

    public static function canAccess(): bool
    {
        return PanelAccess::staffCan(ContractList::VIEW_PERMISSION);
    }

    /** Names and emails of people need the same permission as the People directory */
    public static function canSeePeople(): bool
    {
        return PeopleDirectory::canAccess();
    }

    public static function permits(string $permission): bool
    {
        return PanelAccess::staffCan($permission);
    }

    /**
     * The hub's second address, `/contracts/{contract}/hub`, is the old one: it only redirects.
     * (Registered in the staff panel provider; the route name is declared in the contracts manifest.)
     */
    public static function registerOldAddress(): void
    {
        Route::get('/contracts/{contract}/hub', static::class)->name('pages.contract-hub-old');
        // "new" is the New contract page, so it is never read as a contract address.
        Route::get('/contracts/{contract}', static::class)->where('contract', '(?!new$)[^/]+')->name('pages.contract-hub-bare');
    }

    public function mount(string $contract): void
    {
        abort_unless(static::canAccess(), 403); // before any redirect, so an old address shows nothing to a person without the permission
        $this->redirectOldAddress($contract);

        $found = StaffContracts::findBySlug($contract);
        abort_if($found === null, 404);

        $this->contractId = $found->id;
        $this->enterContract();
        $this->tab = array_key_exists($this->tab, $this->tabs()) ? $this->tab : 'overview';
    }

    /**
     * Old addresses keep working with a permanent redirect, but only for a contract the person may open
     * (404 otherwise, so no slug is shown for one they cannot): `/contracts/12/hub` was this hub and
     * `/contracts/12` was the contract builder. `/contracts/{slug}/hub` is this hub.
     */
    private function redirectOldAddress(string $contract): void
    {
        $isOldHub = request()->routeIs('*pages.contract-hub-old');
        $isBare = request()->routeIs('*pages.contract-hub-bare');

        if (! $isOldHub && ! $isBare) {
            return;
        }

        $found = ctype_digit($contract) ? StaffContracts::find((int) $contract) : StaffContracts::findBySlug($contract);
        abort_if($found === null, 404);

        // `/contracts/12` was the old builder (permanent); `/contracts/12/hub` was the old hub (permanent); `/contracts/alpha` now opens the overview (302).
        $url = ($isOldHub || ! ctype_digit($contract)) ? static::getUrl(['contract' => $found->slug]) : ContractBuilder::getUrl(['contract' => $found->slug]);
        $query = request()->getQueryString();

        throw new HttpResponseException(new RedirectResponse($url.($query === null ? '' : '?'.$query), ($isOldHub || ctype_digit($contract)) ? 301 : 302));
    }

    public function hydrate(): void
    {
        abort_unless(static::canAccess(), 403);
        $this->enterContract();
    }

    public function getTitle(): string
    {
        return $this->contract()->name;
    }

    public function getSubheading(): ?string
    {
        $contract = $this->contract();
        $live = app(ContractVersions::class)->live();

        return collect([
            $contract->client_name,
            $contract->status->label(),
            $live === null ? 'No version live yet' : "Version {$live->number}, from ".$live->effective_from->timezone(TimeWindows::ZONE)->format('d/m/Y'),
            ($ends = ContractDates::endDateOf($contract)) === null ? null : 'ends '.CarbonImmutable::parse($ends)->format('d/m/Y'),
        ])->filter()->implode(' · ');
    }

    /** The hub draws its own header (Figma 16:3): contract tile, name, status, facts, and the actions. */
    public function getHeader(): ?ViewContract
    {
        $contract = $this->contract();
        $live = app(ContractVersions::class)->live();
        $people = Membership::query()->where('is_recipient', false)->whereNull('left_on')->whereNull('deactivated_at')->count();
        $accounts = Account::query()->count();
        $facts = collect([
            $live === null ? 'No version live yet' : "Version {$live->number} · effective ".$live->effective_from->timezone(TimeWindows::ZONE)->format('d/m/Y'),
            number_format($people).' '.($people === 1 ? 'person' : 'people').' in '.number_format($accounts).' '.($accounts === 1 ? 'account' : 'accounts'),
            ($ends = ContractDates::endDateOf($contract)) === null ? 'ongoing, no end date' : 'ends '.CarbonImmutable::parse($ends)->format('d/m/Y'),
        ])->implode(' · ');

        return view('filament.staff.hub.header', [
            'area' => ContractArea::headerData($contract, 'overview'),
            'contract' => $contract,
            'facts' => $facts,
            'initials' => collect(preg_split('/\s+/', trim($contract->name)) ?: [])->filter()->take(2)->map(fn (string $word): string => mb_strtoupper(mb_substr($word, 0, 1)))->implode(''),
            'tile' => $contract->brand_primary ?? '#242256',
            'actions' => $this->getCachedHeaderActions(),
        ]);
    }

    /**
     * The top bar's trail for this page, "Contracts › name" (read from the address; only a contract the
     * person may see gives a name). Null when the address names no such contract.
     *
     * @return array{label: string, url: string, current: string}|null
     */
    public static function trail(?string $contract): ?array
    {
        $found = $contract === null ? null : (ctype_digit($contract) ? StaffContracts::find((int) $contract) : StaffContracts::findBySlug($contract));

        return $found === null ? null : ['label' => 'Contracts', 'url' => ContractList::getUrl(), 'current' => $found->name];
    }

    public function getBreadcrumbs(): array
    {
        return [ContractList::getUrl() => 'Contracts', $this->contract()->name];
    }

    /** @return array<string, array{label: string, url: string|null}> every tab this person may open: key => label, and the page it opens (null: built here) */
    public function tabs(): array
    {
        $tabs = ['overview' => ['label' => 'Overview', 'url' => null]];

        if (AccountsPage::canAccess()) {
            $tabs['people'] = ['label' => 'People', 'url' => null];
        }

        foreach ([
            'catalogue' => ['Catalogue and prices', ContractCatalogue::canAccess()],
            'allowances' => ['Allowances', AllowanceSetup::canAccess() || PeopleAllowances::canAccess()],
            'orders' => ['Orders', OrdersDesk::canAccess()],
            'invoices' => ['Invoices', InvoicesPage::canAccess()],
            'addresses' => ['Addresses', AccountAddresses::canAccess() || PeopleAddresses::canAccess()],
            'branding' => ['Branding', ContractBrandPage::canAccess()],
            'emails' => ['Emails', ContractEmailsPage::canAccess()],
            'history' => ['History', ContractVersionHistory::canAccess()],
        ] as $key => [$label, $allowed]) {
            if ($allowed) {
                $tabs[$key] = ['label' => $label, 'url' => null];
            }
        }

        return $tabs;
    }

    /** @return array<string, int> the number shown beside a tab: people, products and orders in this contract */
    private function tabCounts(): array
    {
        return array_filter([
            'people' => Membership::query()->where('is_recipient', false)->whereNull('left_on')->whereNull('deactivated_at')->count(),
            'catalogue' => ContractProduct::query()->count(),
            'orders' => OrderDetail::query()->count(),
            'addresses' => Account::query()->whereNotNull('address_line_one')->count(),
        ]);
    }

    public function setTab(string $tab): void
    {
        if (array_key_exists($tab, $this->tabs())) {
            $this->tab = $tab;
        }
    }

    #[Override]
    public function content(Schema $schema): Schema
    {
        $tab = array_key_exists($this->tab, $this->tabs()) ? $this->tab : 'overview';

        return $schema->components([
            match ($tab) {
                'people' => Group::make([
                    View::make('filament.staff.hub.accounts')->viewData(fn (): array => $this->accountsView()),
                    Section::make('Invite or import people')->description('The same card as in the contract editor. Invites wait until the first publish.')->icon('heroicon-o-user-group')
                        ->schema([View::make('filament.staff.people-invite')->viewData(fn (): array => [...$this->peopleView(), 'showList' => false])]),
                ])->extraAttributes(['class' => 'flex flex-col gap-4']),
                'catalogue' => Group::make([
                    Section::make('Products and contract prices')->description('The same card as in the contract editor. A price change needs a reason.')->icon('heroicon-o-tag')
                        ->schema([View::make('filament.staff.products-card')->viewData(fn (): array => $this->productsView())]),
                    View::make('filament.staff.hub.links')->viewData(fn (): array => $this->linksView('catalogue')),
                ])->extraAttributes(['class' => 'flex flex-col gap-4']),
                'overview' => View::make('filament.staff.hub.overview')->viewData(fn (): array => $this->overviewView()),
                default => View::make('filament.staff.hub.links')->viewData(fn (): array => $this->linksView($tab)),
            },
            $tab === 'people' && self::canSeePeople() ? EmbeddedTable::make() : View::make('filament.staff.choose-contract-modals'),
        ]);
    }

    /** @return list<Action|ActionGroup> */
    protected function getHeaderActions(): array
    {
        $pin = Action::make('togglePin')
            ->label(fn (): string => $this->isPinned() ? 'Unpin' : 'Pin')
            ->icon(fn (): string => $this->isPinned() ? 'heroicon-s-star' : 'heroicon-o-star')->color('gray')
            ->tooltip(fn (): string => $this->isPinned() ? 'Remove this contract from your sidebar' : 'Pin this contract to your sidebar')
            ->action(function (): void {
                $pinned = $this->isPinned();
                $done = Outcome::run(function () use ($pinned): void {
                    $staff = StaffContracts::signedIn() ?? throw new AuthorizationException('You don’t have permission to do that.');
                    $pinned ? app(StaffPins::class)->unpin($staff, $this->contract()) : app(StaffPins::class)->pin($staff, $this->contract());
                }, $pinned ? 'Contract unpinned' : 'Contract pinned');

                if ($done) {
                    $this->redirect(static::getUrl(['contract' => $this->contract()->slug]));
                }
            });

        return [
            Action::make('previewPortal')
                ->label('Preview portal')->icon('heroicon-o-eye')->color('gray')
                ->url(fn (): string => SidebarExtras::previewFor($this->contract()))->openUrlInNewTab(),
            Action::make('editContract')
                ->label('Edit contract')->icon('heroicon-o-pencil-square')
                ->visible(fn (): bool => ContractEditor::canAccess())
                ->url(fn (): string => ContractEditor::getUrl(['contract' => $this->contract()->slug, 'group' => 'client'])),
            ActionGroup::make([$pin, $this->importAction(), $this->suspendAction(), $this->resumeAction(), $this->endLaterAction(), $this->endAction()])->label('More actions')->icon('heroicon-m-ellipsis-horizontal')->color('gray')->iconButton(),
        ];
    }

    /** "Suspend ordering": people keep their sign-in and can look at orders, invoices and returns, but nobody can order. */
    private function suspendAction(): Action
    {
        return Action::make('suspendContract')
            ->label('Suspend ordering')->icon('heroicon-m-pause-circle')->color('gray')
            ->authorize(fn (): bool => self::permits(ContractLifecycle::SUSPEND_PERMISSION))
            ->visible(fn (): bool => in_array($this->contract()->status, [ContractStatus::Live, ContractStatus::Ending], true))
            ->requiresConfirmation()
            ->modalHeading('Suspend ordering for this contract?')
            ->modalDescription('Ordering is paused. Orders waiting for approval can’t be approved while paused and may expire. Delivery, invoicing and returns of approved orders carry on.')
            ->action(fn () => $this->changeLifecycle(fn () => app(ContractLifecycle::class)->suspend($this->staff()), 'Ordering suspended'));
    }

    /** "Resume ordering": back to Live, or straight to Ending or Ended if the dates say so. */
    private function resumeAction(): Action
    {
        return Action::make('resumeContract')
            ->label('Resume ordering')->icon('heroicon-m-play-circle')->color('gray')
            ->authorize(fn (): bool => self::permits(ContractLifecycle::SUSPEND_PERMISSION))
            ->visible(fn (): bool => $this->contract()->status === ContractStatus::Suspended)
            ->requiresConfirmation()
            ->modalHeading('Resume ordering for this contract?')
            ->modalDescription('People can order again. If the end date has passed, the contract ends instead.')
            ->action(fn () => $this->changeLifecycle(fn () => app(ContractLifecycle::class)->resume($this->staff()), 'Ordering resumed'));
    }

    /** "End contract now": Ended at once, open orders cancelled. Needs a fresh one-time code. */
    private function endAction(): Action
    {
        return Action::make('endContract')
            ->label('End contract now')->icon('heroicon-m-stop-circle')->color('danger')
            ->authorize(fn (): bool => self::permits(ContractLifecycle::END_PERMISSION))
            ->visible(fn (): bool => in_array($this->contract()->status, [ContractStatus::Live, ContractStatus::Ending, ContractStatus::Suspended], true))
            ->requiresConfirmation()
            ->modalIcon('heroicon-o-exclamation-triangle')->modalIconColor('danger')
            ->modalHeading('End this contract now?')
            ->modalSubmitActionLabel('End contract')
            ->modalDescription('The contract is Ended at once: its people can no longer sign in and orders still waiting for approval or payment are cancelled. Orders already approved carry on to delivery and invoicing. To bring it back, publish a new version with a later end date.')
            ->schema([Outcome::codeField(fn (): bool => true)])
            ->action(function (array $data): void {
                if (! Outcome::confirmCode(ContractLifecycle::END_STEP_UP, RecycleBin::target($this->openContract()), $data['code'] ?? null)) {
                    return;
                }

                $this->changeLifecycle(function (): void {
                    app(ContractLifecycle::class)->endNow($this->staff());
                }, 'Contract ended');
            });
    }

    /** "End on a later date": the end date is a contract rule, so this points to the builder. */
    private function endLaterAction(): Action
    {
        return Action::make('endContractLater')
            ->label('End on a later date')->icon('heroicon-m-calendar-days')->color('gray')
            ->authorize(fn (): bool => self::permits(ContractLifecycle::END_PERMISSION) && ContractBuilder::canAccess())
            ->visible(fn (): bool => in_array($this->contract()->status, [ContractStatus::Live, ContractStatus::Ending, ContractStatus::Suspended], true))
            ->modalHeading('End on a later date')
            ->modalDescription('To end on a later date, or to extend, change the end date in the contract rules and publish.')
            ->modalSubmitActionLabel('Open the contract rules')
            ->action(fn () => $this->redirect(ContractBuilder::getUrl(['contract' => $this->contract()->slug, 'tab' => 'basic_info'])));
    }

    /** @param  \Closure(): void  $change */
    private function changeLifecycle(\Closure $change, string $success): void
    {
        $this->enterContract();

        if (Outcome::run($change, $success)) {
            $this->redirect(static::getUrl(['contract' => $this->contract()->slug]));
        }
    }

    /** "Roll back to this version": publishes a copy of a past version as the next one. History is never rewritten. */
    public function rollBackVersionAction(): Action
    {
        return Action::make('rollBackVersion')
            ->label('Roll back to this version')->icon('heroicon-m-arrow-uturn-left')->color('gray')
            ->authorize(fn (): bool => self::permits(ContractVersions::ROLL_BACK_PERMISSION) && self::permits(ContractVersions::PUBLISH_PERMISSION))
            ->requiresConfirmation()
            ->modalSubmitActionLabel('Roll back')
            ->modalHeading(fn (array $arguments): string => 'Roll back to version '.$this->versionFor($arguments)->number.'?')
            ->modalDescription(fn (array $arguments): string => ($this->rollBackReopens($arguments) ? 'This contract has ended. Rolling back reopens sign-in and ordering from '.now(TimeWindows::ZONE)->format('d/m/Y').'. ' : '').'This publishes a copy of that version as a new version, starting today. Older versions and existing orders are not changed. Held invitations are sent, as a normal publish sends them.')
            ->schema(fn (array $arguments): array => [
                Textarea::make('reason')->label('Reason')->required()->maxLength(500)->rows(3),
                // A version that ends the contract sooner than the newest one needs a fresh code, as a publish does (G2).
                Outcome::codeField(fn (): bool => $this->rollBackNeedsCode($arguments)),
            ])
            ->action(function (array $arguments, array $data): void {
                $version = $this->versionFor($arguments);

                if ($this->rollBackNeedsCode($arguments) && ! Outcome::confirmCode(ContractLifecycle::END_STEP_UP, RecycleBin::target($this->openContract()), $data['code'] ?? null)) {
                    return;
                }

                Outcome::run(
                    fn () => app(ContractPublisher::class)->rollBack($version, now(TimeWindows::ZONE)->format('Y-m-d'), $this->staff(), trim((string) preg_replace('/\p{Cc}/u', ' ', (string) $data['reason']))),
                    'Rolled back: a new version is live from today',
                );
            });
    }

    /**
     * Would rolling back to this version (starting today) bring an Ended contract back?
     *
     * @param  array<string, mixed>  $arguments
     */
    private function rollBackReopens(array $arguments): bool
    {
        return app(ContractLifecycle::class)->reopens($this->openContract(), ContractDates::endsIn($this->versionFor($arguments)->snapshot ?? []), now(TimeWindows::ZONE)->format('Y-m-d'));
    }

    /**
     * The roll back needs a code when it ends the contract sooner, or reopens one that staff ended.
     *
     * @param  array<string, mixed>  $arguments
     */
    private function rollBackNeedsCode(array $arguments): bool
    {
        return $this->rollBackMovesEndEarlier($arguments) || ($this->rollBackReopens($arguments) && app(ContractLifecycle::class)->reopenNeedsEndCode($this->openContract()));
    }

    /**
     * Would rolling back to this version end the contract sooner than the newest version does? Then it needs a code.
     *
     * @param  array<string, mixed>  $arguments
     */
    private function rollBackMovesEndEarlier(array $arguments): bool
    {
        return app(ContractVersions::class)->endMovesEarlier(ContractDates::endsIn($this->versionFor($arguments)->snapshot ?? []));
    }

    /**
     * The version, found inside this contract only: another contract's id finds nothing.
     *
     * @param  array<string, mixed>  $arguments
     */
    private function versionFor(array $arguments): ContractVersion
    {
        $this->enterContract();

        return ContractVersion::query()->find((int) ($arguments['version'] ?? 0)) ?? abort(404);
    }

    private function hasHeldInvitation(Membership $record): bool
    {
        return UserInvitation::query()->held()->where('membership_id', $record->getKey())->exists();
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn () => Membership::query()->with(['user', 'account', 'role'])->where('is_recipient', false)
                ->when(! self::canSeePeople(), fn ($query) => $query->whereIn('id', [])))
            ->heading('People')
            ->defaultSort('id', 'desc')
            ->paginated([25, 50])
            ->defaultPaginationPageOption(25)
            ->columns([
                TextColumn::make('user.name')->label('Name')->weight('medium')->searchable(),
                TextColumn::make('user.email')->label('Email')->searchable(),
                TextColumn::make('account.name')->label('Account'),
                TextColumn::make('role.name')->label('Role')->state(fn (Membership $record): string => $record->is_main_admin ? 'Main admin' : (string) $record->role?->name),
                TextColumn::make('status')->label('Status')->badge()
                    ->state(fn (Membership $record): string => match (true) {
                        $record->left_on !== null => 'Left '.$record->left_on->format('d/m/Y'),
                        ! $record->isActive() => 'Deactivated',
                        $record->user?->getAttribute('activated_at') === null && $this->hasHeldInvitation($record) => 'Invite held until you publish',
                        $record->user?->getAttribute('activated_at') === null => 'Invitation pending',
                        default => 'Active',
                    })
                    ->color(fn (string $state): string => match (true) {
                        $state === 'Active' => 'success',
                        $state === 'Invitation pending', str_starts_with($state, 'Invite held') => 'warning',
                        default => 'gray',
                    }),
            ])
            ->recordActions([
                Action::make('sendInvitation')
                    ->label('Send invitation')->icon('heroicon-m-envelope')->color('gray')
                    ->authorize(fn (): bool => self::permits(ClientInvitations::STAFF_PERMISSION))
                    ->visible(fn (Membership $record): bool => $record->isActive() && $record->left_on === null && $record->user?->getAttribute('activated_at') === null)
                    ->requiresConfirmation()
                    ->modalDescription(fn (): string => app(ClientInvitations::class)->holdsInvitations() ? 'The contract is not published yet, so the invitation stays held and is sent when you publish.' : 'This sends a new link. Any earlier link stops working.')
                    ->action(fn (Membership $record) => Outcome::run(fn () => app(ClientInvitations::class)->sendByStaff($this->openContract(), (int) $record->getKey(), $this->staff()), $this->heldOrSent())),
                Action::make('cancelHeldInvitation')
                    ->label('Cancel invite')->icon('heroicon-m-x-mark')->color('gray')
                    ->authorize(fn (): bool => self::permits(ClientInvitations::STAFF_PERMISSION))
                    ->visible(fn (Membership $record): bool => $this->hasHeldInvitation($record))
                    ->requiresConfirmation()
                    ->modalDescription('The held invitation is cancelled and never sent. The person stays in the contract. You can invite them again.')
                    ->action(fn (Membership $record) => Outcome::run(fn () => app(ClientInvitations::class)->cancelHeld($this->openContract(), (int) $record->getKey(), $this->staff()), 'Held invitation cancelled')),
                Action::make('openPerson')->label('Open')->icon('heroicon-m-arrow-right')->color('gray')
                    ->visible(fn (): bool => PersonRecord::canAccess())
                    ->url(fn (Membership $record): string => PersonRecord::getUrl(['contract' => ContractArea::slugOf($record->contract_id), 'personId' => $record->id])),
            ])
            ->emptyStateHeading('Nobody here yet')
            ->emptyStateDescription('Invite the main admin, or import a list of people.')
            ->emptyStateIcon('heroicon-o-users');
    }

    // ---- views ----

    /** @return array<string, mixed> */
    private function overviewView(): array
    {
        $contract = $this->contract();
        $staff = Filament::auth()->user();
        $staff = $staff instanceof Staff ? $staff : null;
        $cards = app(OverviewCards::class);
        $admins = self::canSeePeople() ? Membership::query()->with('user')->where('is_main_admin', true)->whereNull('deactivated_at')->get() : collect();
        $canReports = AllowanceStaffActor::allows($staff, StaffReports::PERMISSION);
        $canInvoices = InvoicesPage::canAccess();
        $canOrders = OrdersDesk::canAccess();
        $thirty = $canReports ? $cards->thirtyDays($contract->id, $staff) : null;
        $recent = $canOrders ? $cards->recentOrders($contract->id, $staff) : null;

        return [
            'setup' => $this->setupCard($cards),
            'kpis' => [
                'thirty' => $thirty,
                'allowance' => $canReports ? $cards->allowance($contract->id, $staff) : null,
                'showAllowance' => $canReports,
                'owed' => $canInvoices ? $cards->owed($contract->id, $staff) : null,
            ],
            'recent' => $recent,
            'ordersUrl' => $canOrders ? $this->filtered(OrdersDesk::getUrl()) : null,
            'rules' => $cards->rules(),
            'rulesUrl' => ContractBuilder::canAccess() ? ContractBuilder::getUrl(['contract' => $this->contract()->slug]) : null,
            'billing' => $canInvoices ? $cards->billing() : [],
            'showAdmins' => self::canSeePeople(),
            'admins' => $admins->map(fn (Membership $admin): array => [
                'name' => (string) $admin->user?->name,
                'pending' => $admin->user?->getAttribute('activated_at') === null,
            ])->all(),
            'contract' => $contract,
            'attention' => $this->attention($staff, $cards),
            'canInvite' => self::permits(ClientInvitations::STAFF_PERMISSION),
            'accessUrl' => StaffContractAccessPage::canAccess() ? StaffContractAccessPage::getUrl() : null,
        ];
    }

    /** @return array{url: string, done: int, complete: bool, text: string} the "Contract set-up" card: how many of the nine editor groups are done */
    private function setupCard(OverviewCards $cards): array
    {
        $states = app(ContractGroups::class)->all();
        $done = count(array_filter($states, fn (array $state): bool => $state['state'] === 'done'));
        $total = count($states);
        $live = app(ContractVersions::class)->live();
        $since = $cards->publishedOn();
        $text = $done === $total
            ? "All {$total} groups done".($live === null ? '' : " · version {$live->number} live since {$since}")
            : "{$done} of {$total} groups done";

        return ['url' => ContractEditor::getUrl(['contract' => $this->contract()->slug]), 'done' => $done, 'complete' => $done === $total, 'text' => $text];
    }

    /** @return list<array{tone: string, icon: string, title: string, note: string, label: string, tab: string, url?: string}> what needs doing in this contract, from what really exists in it */
    private function attention(?Staff $staff, OverviewCards $cards): array
    {
        $rows = [];
        $approvals = OrderApprovalsPage::canAccess() ? $cards->awaitingApproval($this->contractId, $staff) : 0;

        if ($approvals > 0) {
            $rows[] = ['tone' => 'warning', 'icon' => 'heroicon-o-check-circle', 'title' => $approvals.($approvals === 1 ? ' order is' : ' orders are').' waiting for approval', 'note' => 'They stay on hold until someone decides', 'label' => 'Review', 'tab' => 'orders', 'url' => $this->filtered(OrderApprovalsPage::getUrl())];
        }

        $noAddress = Account::query()->whereNull('address_line_one')->count();
        $waiting = Membership::query()->with('user')->where('is_recipient', false)->whereNull('left_on')->whereNull('deactivated_at')->get()
            ->filter(fn (Membership $person): bool => $person->user?->getAttribute('activated_at') === null)->count();

        if (! Membership::query()->where('is_main_admin', true)->whereNull('deactivated_at')->exists()) {
            $rows[] = ['tone' => 'warning', 'icon' => 'heroicon-m-user-plus', 'title' => 'No main admin yet', 'note' => 'Nobody at the client can sign in until one is invited', 'label' => 'Invite', 'tab' => 'people'];
        }

        if ($noAddress > 0) {
            $rows[] = ['tone' => 'info', 'icon' => 'heroicon-m-map-pin', 'title' => $noAddress.($noAddress === 1 ? ' account has' : ' accounts have').' no delivery address', 'note' => 'Orders can’t be sent there until one is added', 'label' => 'Add addresses', 'tab' => 'addresses'];
        }

        if ($waiting > 0) {
            $rows[] = ['tone' => 'violet', 'icon' => 'heroicon-m-envelope', 'title' => $waiting.($waiting === 1 ? ' person has' : ' people have').' not accepted an invitation', 'note' => 'Send the invitation again from the People list', 'label' => 'Open', 'tab' => 'people'];
        }

        return $rows;
    }

    /** @return array<string, mixed> */
    private function linksView(string $tab): array
    {
        $id = $this->contract()->slug;
        $links = match ($tab) {
            'catalogue' => ['text' => 'Choose which products this contract sells and set contract prices in the price grid.', 'items' => [['Open the price grid', ContractCatalogue::canAccess() ? ContractCatalogue::getUrl(['contract' => $id]) : null]]],
            'allowances' => ['text' => 'Set the allowance rules and see what each person has left.', 'items' => [
                ['Allowance set-up', AllowanceSetup::canAccess() ? AllowanceSetup::getUrl(['contract' => $id]) : null],
                ['Allowance per person', PeopleAllowances::canAccess() ? PeopleAllowances::getUrl(['contract' => $id]) : null],
                ['Allowance requests', AllowanceRequestsPage::canAccess() ? $this->filtered(AllowanceRequestsPage::getUrl()) : null],
            ]],
            'orders' => ['text' => 'The orders desk, already limited to this contract.', 'items' => [['Open this contract’s orders', OrdersDesk::canAccess() ? $this->filtered(OrdersDesk::getUrl()) : null], ['Approvals', OrderApprovalsPage::canAccess() ? $this->filtered(OrderApprovalsPage::getUrl()) : null]]],
            'invoices' => ['text' => 'Invoices for this contract, already filtered.', 'items' => [['Open this contract’s invoices', InvoicesPage::canAccess() ? $this->filtered(InvoicesPage::getUrl()) : null]]],
            'addresses' => ['text' => 'Where orders for each branch can be sent, and each person’s own addresses.', 'items' => [
                ['Delivery addresses', AccountAddresses::canAccess() ? AccountAddresses::getUrl(['contract' => $id]) : null],
                ['People’s addresses', PeopleAddresses::canAccess() ? PeopleAddresses::getUrl(['contract' => $id]) : null],
            ]],
            'branding' => ['text' => 'The logo, colours and help contact this contract’s people see.', 'items' => [['Open branding', ContractBrandPage::canAccess() ? ContractEditor::getUrl(['contract' => $id, 'group' => 'client', 'tab' => 'branding']) : null]]],
            'emails' => ['text' => 'Which optional emails this contract sends.', 'items' => [['Open contract emails', ContractEmailsPage::canAccess() ? ContractEmailsPage::getUrl(['contract' => $id]) : null]]],
            default => ['text' => 'Every version of this contract. Each order keeps the version it was placed under.', 'items' => [['Open versions', ContractVersionHistory::canAccess() ? ContractVersionHistory::getUrl(['contract' => $id]) : null]]],
        };

        return [
            'text' => $links['text'],
            'items' => array_values(array_filter($links['items'], fn (array $item): bool => $item[1] !== null)),
            'versions' => $tab === 'history' ? ContractVersion::query()->with('publisher')->orderByDesc('number')->limit(10)->get() : null,
            'canRollBack' => self::permits(ContractVersions::ROLL_BACK_PERMISSION) && self::permits(ContractVersions::PUBLISH_PERMISSION),
            'liveId' => $tab === 'history' ? app(ContractVersions::class)->live()?->id : null,
        ];
    }

    private function filtered(string $url): string
    {
        return $url.'?'.http_build_query(['contract' => $this->contract()->slug]);
    }

    // ---- helpers ----

    private function isPinned(): bool
    {
        $staff = StaffContracts::signedIn();

        return $staff !== null && app(StaffPins::class)->isPinned($staff, $this->contract());
    }
}
