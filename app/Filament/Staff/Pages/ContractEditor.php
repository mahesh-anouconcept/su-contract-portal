<?php

namespace App\Filament\Staff\Pages;

use App\Allowances\StaffActor;
use App\Auth\ClientInvitations;
use App\Auth\ClientPermissions;
use App\Auth\PanelAccess;
use App\Auth\StaffContracts;
use App\Branding\ContractBrand;
use App\Branding\ContractBranding;
use App\Branding\SignInBrand;
use App\ContractEngine\Blocks\AllowanceBlock;
use App\ContractEngine\Blocks\ApprovalBlock;
use App\ContractEngine\Blocks\BlockRegistry;
use App\ContractEngine\Blocks\ContractProductOptions;
use App\ContractEngine\Blocks\DecorationBlock;
use App\ContractEngine\Blocks\StaffDetailsBlock;
use App\ContractEngine\Blocks\StructureLimitsBlock;
use App\ContractEngine\Blocks\WhoPaysBlock;
use App\ContractEngine\ContractBlockChanged;
use App\ContractEngine\ContractGroups;
use App\ContractEngine\ContractLabel;
use App\ContractEngine\ContractLifecycle;
use App\ContractEngine\ContractParts;
use App\ContractEngine\ContractReview;
use App\ContractEngine\ContractRulesRefused;
use App\ContractEngine\ContractVersions;
use App\ContractEngine\StructureLimits;
use App\ContractEngine\TimeWindows;
use App\Enums\AllowanceMode;
use App\Enums\CheckoutFieldType;
use App\Enums\ContractGroup;
use App\Enums\ContractPartName;
use App\Enums\ContractStatus;
use App\Enums\DeliveryDestination;
use App\Enums\FieldFilledBy;
use App\Enums\FieldShowsOn;
use App\Filament\Outcome;
use App\Filament\Staff\Navigation\SidebarExtras;
use App\Filament\Staff\Pages\Concerns\ManagesContractAccounts;
use App\Filament\Staff\Pages\Concerns\ManagesContractAllowanceGroups;
use App\Filament\Staff\Pages\Concerns\ManagesContractProducts;
use App\Filament\Staff\Pages\Concerns\PublishesContract;
use App\Filament\Staff\Support\BlockSummary;
use App\Filament\Staff\Support\ContractArea;
use App\Models\Account;
use App\Models\ClientRole;
use App\Models\Contract;
use App\Models\ContractPart;
use App\Models\ContractVersion;
use App\Models\Membership;
use App\Support\ContractContext;
use Carbon\CarbonImmutable;
use Closure;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\ColorPicker;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Flex;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View as ViewContract;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;
use LogicException;
use Lunar\Admin\Models\Staff;

/**
 * The contract editor (`/admin/contracts/{slug}/edit?group=client`): nine groups on the left, the open group on the right,
 * Review and publish at the end. Rule blocks autosave one at a time to the draft (ContractParts::saveBlock); nothing
 * reaches clients until a version is published.
 *
 * Safety (the same as the older builder):
 * - The contract id is locked. The contract context is set on the first request and on every Livewire request, before any
 *   record loads, and a contract the person may no longer see ends the page with a 404.
 * - Which group, which block and which block key are saved comes from allow-lists on the server (ContractGroup), never from the
 *   browser. The keys and tokens are locked; the token is worked out on the server only.
 * - The form is a convenience. Every save goes to ContractParts, which checks the permission again.
 */
class ContractEditor extends Page
{
    use ManagesContractAccounts;
    use ManagesContractAllowanceGroups;
    use ManagesContractProducts;
    use PublishesContract;

    /** The newest version number Review and publish saw when it opened (a publish after a newer version is refused). */
    #[Locked]
    public int $publishSeenVersion = 0;

    use WithFileUploads;

    public const REVIEW = 'review';

    /** The groups whose blocks are edited on this page. The others show a summary and a link to the current editor. */
    /** @var array<string, array{string, string}> the "Who can order" cards: stored value => title and description */
    private const WHO_ORDERS = [
        'people' => ['People order for themselves', 'The default. Each person orders their own uniform.'],
        'both' => ['Admins may also order for others', 'People still order for themselves. Admins can also place orders for other people.'],
        'others' => ['Only admins order, for others', 'People cannot order for themselves. Admins place every order.'],
    ];

    private const EDITABLE = [ContractGroup::Client, ContractGroup::Accounts, ContractGroup::People, ContractGroup::Catalogue, ContractGroup::Ordering, ContractGroup::Payment, ContractGroup::Delivery, ContractGroup::Returns, ContractGroup::Invoicing];

    #[Locked]
    public int $contractId = 0;

    /** The account chosen in the Accounts group's tree. */
    public ?int $selected = null;

    #[Url(as: 'group')]
    public string $group = 'client';

    #[Url(as: 'tab')]
    public string $tab = 'details';

    /** @var array<string, array<string, mixed>> the form: each block's values, by block type */
    public array $data = [];

    /** @var array<string, string> the stored key of each block that exists, by block type */
    #[Locked]
    public array $keys = [];

    /** @var array{product_id: int|string|null, name: string, position: string, artwork: string} The decoration typed in the inline row. */
    public array $newDecoration = ['product_id' => null, 'name' => '', 'position' => 'left_chest', 'artwork' => ''];

    /** @var array<string, string> The inline decoration row's refusals, by field. */
    public array $decorationErrors = [];

    /** The return reason typed in the inline row. */
    public string $newReason = '';

    /** The checkout field open in the editor: its position in the list (the list's length for a new one). */
    public ?int $editingField = null;

    /** @var array<string, mixed> the open checkout field as typed */
    public array $fieldForm = [];

    /** @var array<string, string> what each block held when this screen loaded it (ContractParts::blockToken), by block type */
    #[Locked]
    public array $tokens = [];

    /** @var array<string, array{state: string, message: string|null, other: string|null, by: string|null, at: string|null}> how each block's last save went */
    #[Locked]
    public array $status = [];

    /** The logo chosen on the Branding tab, held until Apply branding. */
    public ?TemporaryUploadedFile $logo = null;

    /** @var array<string, list<string>> Apply branding's refusals, by field */
    #[Locked]
    public array $brandErrors = [];

    /** The last refusal of Save label, shown under the field. */
    #[Locked]
    public ?string $labelError = null;

    protected static ?string $slug = 'contracts/editor';

    protected static ?string $title = 'Contract editor';

    protected static bool $shouldRegisterNavigation = false;

    public static function getRoutePath(Panel $panel): string
    {
        return '/contracts/{contract}/edit';
    }

    public static function getRelativeRouteName(Panel $panel): string
    {
        return 'contract-editor';
    }

    public static function canAccess(): bool
    {
        return PanelAccess::staffCan(ContractList::VIEW_PERMISSION);
    }

    public static function permits(string $permission): bool
    {
        return PanelAccess::staffCan($permission);
    }

    public static function canSeePeople(): bool
    {
        return PeopleDirectory::canAccess();
    }

    /** The "Import people" button of the accounts tree opens this action. */
    public function importPeopleAction(): Action
    {
        return $this->importAction();
    }

    public function mount(string $contract): void
    {
        $found = StaffContracts::findBySlug($contract);
        abort_if($found === null, 404);

        $this->contractId = $found->id;
        $this->enterContract();
        $asked = request()->query('group');
        $this->group = $this->validGroup(is_string($asked) ? $asked : (string) session($this->sessionKey(), ContractGroup::Client->value), ContractGroup::Client->value);
        $this->tab = $this->validTab($this->tab);
        session([$this->sessionKey() => $this->group]);
        $this->loadBlocks();
        $this->formSchema()->fill($this->data);

        if ($this->group === self::REVIEW) {
            $this->openReview();
        }

        $this->storeShownLimits();
    }

    public function hydrate(): void
    {
        abort_unless(static::canAccess(), 403);
        $this->enterContract();
    }

    /**
     * The top bar's trail, "Contracts › client name" (only a contract the person may see gives a name).
     *
     * @return array{label: string, url: string, current: string}|null
     */
    public static function trail(?string $contract): ?array
    {
        $found = $contract === null ? null : StaffContracts::findBySlug($contract);

        return $found === null ? null : ['label' => 'Contracts', 'url' => ContractList::getUrl(), 'current' => $found->client_name ?? $found->name];
    }

    public function getTitle(): string
    {
        return $this->contract()->client_name ?? $this->contract()->name;
    }

    public function getBreadcrumbs(): array
    {
        return [ContractList::getUrl() => 'Contracts', $this->getTitle()];
    }

    /** The page draws its own header: tile, name, status, internal label, save state and the actions. */
    public function getHeader(): ?ViewContract
    {
        $contract = $this->contract();
        $notSaved = count(array_filter($this->status, fn (array $status): bool => $status['state'] !== 'saved'));
        $latest = ContractPart::query()->max('updated_at');

        return view('filament.staff.editor.header', [
            'area' => ContractArea::headerData($contract, 'edit'),
            'contract' => $contract,
            'title' => $this->getTitle(),
            'tile' => $contract->brand_primary ?? '#242256',
            'initials' => collect(preg_split('/\s+/', trim($this->getTitle())) ?: [])->filter()->take(2)->map(fn (string $word): string => mb_strtoupper(mb_substr($word, 0, 1)))->implode(''),
            'notSaved' => $notSaved,
            'saved' => $latest !== null,
            'actions' => $this->getCachedHeaderActions(),
        ]);
    }

    /** @return list<Action> */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('previewPortal')
                ->label('Preview portal')->icon('heroicon-o-eye')->color('gray')
                ->url(fn (): string => SidebarExtras::previewFor($this->contract()))->openUrlInNewTab(),
            Action::make('reviewAndPublish')
                ->label('Review and publish')->icon('heroicon-m-paper-airplane')
                ->visible(fn (): bool => $this->group !== self::REVIEW)
                ->action(fn () => $this->goTo(self::REVIEW)),
        ];
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Flex::make([
                View::make('filament.staff.editor.nav')->viewData(fn (): array => $this->navView())->grow(false),
                Group::make([
                    View::make('filament.staff.editor.heading')->viewData(fn (): array => $this->headingView()),
                    EmbeddedSchema::make('form'),
                    View::make('filament.staff.editor.footer')->viewData(fn (): array => $this->footerView()),
                ])->extraAttributes(['class' => 'min-w-0 flex-1']),
            ])->from('lg'),
        ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->disabled(fn (): bool => ! self::permits(ContractParts::UPDATE_PERMISSION))
            ->components(fn (): array => $this->formComponents());
    }

    /**
     * Switches group. The group and tab come from allow-lists; the last group is remembered in the session and in the address.
     */
    public function goTo(string $group, string $tab = 'details'): void
    {
        $this->enterContract();
        $this->group = $this->validGroup($group, ContractGroup::Client->value);
        $this->tab = $this->validTab($tab);
        session([$this->sessionKey() => $this->group]);

        if ($this->group === self::REVIEW) {
            $this->openReview();
        }

        $this->storeShownLimits();
    }

    /**
     * Levels and limits shows defaults (two levels) before anything is saved. What is shown must be what the engine enforces, so
     * opening Accounts saves the shown block to the draft once, when none is stored yet.
     */
    private function storeShownLimits(): void
    {
        if ($this->group !== ContractGroup::Accounts->value || isset($this->keys['structure_limits']) || ! self::permits(ContractParts::UPDATE_PERMISSION)) {
            return;
        }

        $this->enterContract();
        $this->autosave('structure_limits');
    }

    /** Review and publish opens: record what every part and the version list hold now, and default the start date to today (Sydney). */
    private function openReview(): void
    {
        $this->publishSeen = app(ContractParts::class)->stateToken();
        $this->publishSeenVersion = app(ContractReview::class)->nextNumber() - 1;
        $this->data['publish'] = ['on' => now(TimeWindows::ZONE)->toDateString(), 'mode' => AllowanceMode::NextReset->value];
        $this->formSchema()->fill($this->data);
    }

    /** After a publish: show the new state (the draft is live now). */
    protected function afterPublished(): void
    {
        $this->openReview();
    }

    public function setTab(string $tab): void
    {
        $this->tab = $this->validTab($tab);
    }

    /** Livewire hook for `data.<block type>.<field>`: a changed field saves its block. */
    public function updatedData(mixed $value, ?string $key = null): void
    {
        $type = explode('.', (string) $key)[0];

        if ($type !== '' && ! in_array($type, ['internal_label', 'brand', 'publish'], true)) {
            $this->autosave($type);
        }
    }

    /**
     * Saves one block of the open group to the draft. The block must belong to the open, editable group; the contract, the
     * block key and its token are the ones the server gave this screen.
     */
    public function autosave(string $type): void
    {
        $group = ContractGroup::tryFrom($this->group);
        abort_unless($group !== null && in_array($group, self::EDITABLE, true), 404);
        $part = $this->partOf($group, $type) ?? abort(404);
        abort_unless(self::permits(ContractParts::UPDATE_PERMISSION), 403);
        $this->enterContract();
        $by = $this->staff();
        $values = (array) ($this->data[$type] ?? []);

        if ($type === 'structure_limits' && is_numeric($values['levels'] ?? null)) {
            $depth = app(StructureLimits::class)->treeDepth();

            if ((int) $values['levels'] < $depth) {
                $this->clearFieldErrors($type);
                $this->addError('data.structure_limits.levels', "The account tree is already {$depth} levels deep. Move or deactivate accounts before lowering the levels.");
                $this->refuse($type, "The account tree is already {$depth} levels deep.", ['Levels']);

                return;
            }
        }

        try {
            $saved = app(ContractParts::class)->saveBlock($this->contract(), $part, $this->keys[$type] ?? null, $type, $values, $by, $this->tokens[$type] ?? '');
        } catch (AuthorizationException) {
            abort(403);
        } catch (ContractBlockChanged $changed) {
            $stored = $this->storedBlock($part, $type);
            $this->status[$type] = [
                'state' => 'conflict',
                'message' => $changed->getMessage(),
                'other' => $stored === null ? null : BlockSummary::of(app(BlockRegistry::class)->find($part, $type), $stored['data']),
                'by' => $changed->savedBy,
                'at' => $changed->savedAt?->timezone('Australia/Sydney')->format('d/m/Y H:i'),
            ];

            return;
        } catch (ValidationException $invalid) {
            $this->clearFieldErrors($type);
            $fields = [];

            try {
                app(BlockRegistry::class)->find($part, $type)->validate($values);
                $source = $invalid;
            } catch (ValidationException $own) {
                $source = $own;
            }

            foreach ($source->validator->failed() as $field => $rules) {
                $rule = (string) array_key_first($rules);
                $message = $this->plainError($rule, (array) $rules[$rule], data_get($values, $field), (string) collect($source->errors()[$field] ?? [])->first());
                $this->addError("data.{$type}.{$field}", $message);
                $fields[] = $this->fieldLabel($part, $type, (string) $field);
            }

            $this->refuse($type, (string) collect($invalid->errors())->flatten()->first(), array_values(array_unique($fields)));

            return;
        } catch (ContractRulesRefused $refused) {
            $this->refuse($type, str_starts_with($refused->getMessage(), 'A live contract keeps') ? 'Not saved: a live contract needs this.' : $refused->getMessage());

            return;
        }

        $this->clearFieldErrors($type);
        $this->keys[$type] = $saved['key'];
        $this->tokens[$type] = $saved['token'];
        $this->data[$type] = $this->withFormDefaults($type, $saved['data']);
        $this->status[$type] = ['state' => 'saved', 'message' => null, 'other' => null, 'by' => null, 'at' => null];
    }

    /** Throws away what this person typed in a block and shows what is saved now. */
    public function reloadBlock(string $type): void
    {
        $group = ContractGroup::tryFrom($this->group);
        abort_unless($group !== null && in_array($group, self::EDITABLE, true) && $this->partOf($group, $type) !== null, 404);
        $this->enterContract();
        $this->loadBlocks($type);
        $this->formSchema()->fill($this->data);
        unset($this->status[$type]);
    }

    /** Forgets the red field errors of one block (after a save, or before new ones are set). */
    private function clearFieldErrors(string $type): void
    {
        foreach (array_keys($this->getErrorBag()->toArray()) as $key) {
            if (str_starts_with((string) $key, "data.{$type}.")) {
                $this->resetErrorBag($key);
            }
        }
    }

    /** A failed rule in plain words, for the message under the field. */
    private function plainError(string $rule, array $parameters, mixed $value, string $fallback): string
    {
        $number = is_int($value) || (is_string($value) && is_numeric($value));
        $limit = (string) ($parameters[0] ?? '');

        return match (strtolower($rule)) {
            'required', 'present', 'filled' => 'Required.',
            'max' => $number ? "Up to {$limit}" : "Up to {$limit} characters",
            'min' => $number ? "At least {$limit}" : "At least {$limit} characters",
            'integer', 'numeric' => 'Use a whole number.',
            'email' => 'Enter a valid email address.',
            'in' => 'Choose one of the options.',
            'regex' => 'Check the format.',
            'distinct' => 'Each one must be different.',
            'date', 'dateformat' => 'Enter a valid date.',
            default => $fallback,
        };
    }

    private function fieldLabel(ContractPartName $part, string $type, string $field): string
    {
        $key = (string) collect(explode('.', $field))->first(fn (string $piece): bool => ! is_numeric($piece));
        $label = app(BlockRegistry::class)->find($part, $type)->attributes()[$key] ?? null;

        return $label !== null ? ucfirst($label) : ($key === 'abn' ? 'ABN' : ucfirst(str_replace('_', ' ', preg_replace('/_(days|cents)$/', '', $key))));
    }

    /** @param list<string> $fields */
    private function refuse(string $type, string $message, array $fields = []): void
    {
        $this->status[$type] = ['state' => 'not_saved', 'message' => $message, 'other' => null, 'by' => null, 'at' => null, 'fields' => $fields];
    }

    /** @return list<Group|Section|View> */
    private function formComponents(): array
    {
        if ($this->group === self::REVIEW) {
            return $this->reviewComponents();
        }

        $group = ContractGroup::tryFrom($this->group);

        if ($group === null) {
            return [];
        }

        if ($group === ContractGroup::Client && $this->tab === 'details') {
            return [
                View::make('filament.staff.editor.intro'),
                Group::make([
                    $this->blockCard('basic_info', 'client_details', 'heroicon-o-building-office', Grid::make(['default' => 1, 'md' => 6])->schema($this->liveFields('basic_info', 'client_details')), openText: 'The client’s legal name, ABN and main contact. Shown on invoices and in the portal.'),
                    $this->blockCard('basic_info', 'contract_dates', 'heroicon-o-calendar', Group::make([
                        View::make('filament.staff.editor.start-date')->viewData(fn (): array => $this->startDateView()),
                        ...$this->liveFields('basic_info', 'contract_dates'),
                        View::make('filament.staff.editor.reserved')->viewData(['title' => 'Seasonal dates', 'text' => 'Open ordering only in set weeks, for example before term starts.']),
                    ]), summary: fn (): string => $this->datesSummary(), openText: 'When ordering is open.'),
                    $this->blockCard('basic_info', 'help_contact', 'heroicon-o-question-mark-circle', Grid::make(['default' => 1, 'md' => 2])->schema($this->liveFields('basic_info', 'help_contact')), summary: fn (): string => $this->helpSummary(), openText: 'Shown in the portal help menu and on the sign-in page.'),
                    $this->labelCard(),
                ])->extraAttributes([
                    'x-data' => '{}',
                    'x-on:click' => "const card = \$event.target.closest('.fi-section'); if (! card || \$event.target.closest('.fi-section-content-ctn') || \$event.target.closest('.fi-section-header-after-ctn')) return; \$nextTick(() => { if (card.classList.contains('fi-collapsed')) return; \$el.querySelectorAll('.fi-section[id^=card-]').forEach((other) => { if (other !== card) \$dispatch('collapse-section', { id: other.id }) }) })",
                ])->columnSpanFull()->extraAttributes(['class' => 'flex flex-col gap-4'], merge: true),
            ];
        }

        if ($group === ContractGroup::Client) {
            return $this->brandingComponents();
        }

        if ($group === ContractGroup::Accounts) {
            return $this->accountsComponents();
        }

        if ($group === ContractGroup::Returns) {
            return $this->returnsComponents();
        }

        if ($group === ContractGroup::Delivery) {
            return $this->deliveryComponents();
        }

        if ($group === ContractGroup::Payment) {
            return $this->paymentComponents();
        }

        if ($group === ContractGroup::Ordering) {
            return $this->orderingComponents();
        }

        if ($group === ContractGroup::Catalogue) {
            return $this->catalogueComponents();
        }

        if ($group === ContractGroup::People) {
            return $this->peopleComponents();
        }

        return $this->invoicingComponents();
    }

    /**
     * Group 2, as Figma B-04: the accounts tree (live data, applies now), Levels and limits and the Access ceiling (rule blocks
     * that autosave to the draft) and the client roles (live data, read here; the client's main admin builds them).
     *
     * @return list<Section|View>
     */
    private function accountsComponents(): array
    {
        return [
            Section::make('Accounts tree')
                ->description('Click an account to see its switches. Add, rename, move and deactivate in the row.')
                ->icon('heroicon-o-share')
                ->collapsible()
                ->afterHeader([View::make('filament.staff.editor.accounts-actions')->viewData(fn (): array => ['canInvite' => self::permits(ClientInvitations::STAFF_PERMISSION)])])
                ->schema([View::make('filament.staff.accounts-tree')->viewData(fn (): array => $this->accountsView())])
                ->id('card-accounts-tree')->key('card-accounts-tree'),
            $this->blockCard('people_accounts', 'structure_limits', 'heroicon-o-square-3-stack-3d', Group::make($this->liveFields('people_accounts', 'structure_limits')), summary: fn (): string => $this->limitsSummary(), openText: 'How deep the tree may go, and how many branches and people it may hold.', title: 'Levels and limits'),
            $this->blockCard('client_access', 'access_ceiling', 'heroicon-o-shield-check', Group::make($this->liveFields('client_access', 'access_ceiling')), summary: fn (): string => 'Clients can: '.count((array) ($this->data['access_ceiling']['permissions'] ?? [])).' of '.count(ClientPermissions::all()).' permissions', openText: 'The most any client role may do. Client admins can never give more.'),
            Section::make('Client roles')
                ->description(fn (): HtmlString => $this->summaryLines($this->rolesSummary(), 'What each kind of client user may do, inside the access ceiling.'))
                ->icon('heroicon-o-users')
                ->collapsible()
                ->collapsed()
                ->afterHeader([View::make('filament.staff.editor.applies-now')])
                ->schema([View::make('filament.staff.editor.client-roles')->viewData(fn (): array => $this->rolesView())])
                ->id('card-client-roles')->key('card-client-roles'),
        ];
    }

    /**
     * Group 3, as Figma B-06: the staff-details lists (a rule block, saved to the draft), the people card and the user limits
     * (live data, applies now; the limits are read only here). The leaver rule of the frame has no stored setting yet.
     *
     * @return list<Section|View>
     */
    private function peopleComponents(): array
    {
        $registry = app(BlockRegistry::class);
        $fields = $this->makeLive($registry->find(ContractPartName::PeopleAccounts, 'staff_details')->fields(), 'staff_details', []);
        $rows = [];

        foreach (array_keys(StaffDetailsBlock::LISTS) as $i => $list) {
            $rows[] = Group::make([
                View::make('filament.staff.editor.staff-list')->viewData(fn (): array => [
                    'list' => $list,
                    'label' => StaffDetailsBlock::LISTS[$list],
                    'values' => array_values(array_filter((array) ($this->data['staff_details'][$list] ?? []), 'is_string')),
                ]),
                Group::make([$fields[$i]])->extraAttributes(['x-show' => 'open', 'x-cloak' => true]),
            ])->gap(false)->extraAttributes(['x-data' => '{ open: false }']);
        }

        return [
            $this->blockCard('people_accounts', 'staff_details', 'heroicon-o-list-bullet', Group::make($rows)->statePath('staff_details')->columnSpanFull()->gap(false), summary: fn (): string => $this->staffSummary(), openText: 'Shown on invites, imports and people lists, and used by allowance rules and reports.'),
            Section::make('Invite or import people')
                ->description('Add people one by one or from a spreadsheet. Invites wait until the first publish.')
                ->icon('heroicon-o-user-group')
                ->collapsible()
                ->afterHeader([View::make('filament.staff.editor.people-actions')->viewData(fn (): array => ['canInvite' => self::permits(ClientInvitations::STAFF_PERMISSION)])])
                ->schema([View::make('filament.staff.people-invite')->viewData(fn (): array => $this->peopleView())])
                ->id('card-people')->key('card-people'),
            Section::make('User limits')
                ->description('Set in Accounts and access. Shown here so you can see room left.')
                ->icon('heroicon-o-lock-closed')
                ->collapsible()
                ->afterHeader([View::make('filament.staff.editor.read-only')])
                ->schema([View::make('filament.staff.editor.user-limits')->viewData(fn (): array => ['limits' => app(StructureLimits::class)->usage()])])
                ->id('card-user-limits')->key('card-user-limits'),
            Section::make('Leaver rule')
                ->description('What happens when someone is marked as a leaver.')
                ->icon('heroicon-o-user')
                ->collapsible()
                ->afterHeader([View::make('filament.staff.editor.coming-later')])
                ->schema([View::make('filament.staff.editor.leaver-rule')])
                ->id('card-leaver-rule')->key('card-leaver-rule'),
        ];
    }

    /**
     * Group 5, as Figma B-08: who can order, approvals and the allowance terms (rule blocks that autosave), the allowance
     * groups and entitlements (live data, applies now), the checkout fields (a rule block) and what is not built yet. The
     * frame's dollar amounts, its "starts at the next reset or now" choice and the default PO field have no stored setting:
     * allowances are item counts, and a change applies from the version that holds it.
     *
     * @return list<Section|View>
     */
    private function orderingComponents(): array
    {
        $reserved = fn (string $title, string $text): View => View::make('filament.staff.editor.reserved')->viewData(['title' => $title, 'text' => $text]);

        return [
            $this->blockCard('ordering', 'who_can_order', 'heroicon-o-user', Group::make([
                View::make('filament.staff.editor.who-orders-cards')->viewData(['options' => self::WHO_ORDERS]),
                ...$this->makeLive([TextInput::make('order_edit_hours')->label('Order can be changed for (hours)')->integer()->minValue(0)->maxValue(720)->required()->helperText('After this, or once the order is dispatched, it can no longer be changed. 0 means never.')->extraInputAttributes(['class' => 'max-w-32'])], 'who_can_order', []),
            ])->statePath('who_can_order')->columnSpanFull(), summary: fn (): string => self::WHO_ORDERS[$this->data['who_can_order']['who_orders'] ?? 'both'][0] ?? '', openText: 'Who may place orders, and for whom.'),
            $this->blockCard('ordering', 'approval', 'heroicon-o-check-circle', Group::make($this->makeLive([
                Select::make('mode')->label('Approval rule')->options(ApprovalBlock::MODES)->selectablePlaceholder(false)->required()->live()->helperText('Choose a rule to make orders wait for the person’s manager, or for an amount.'),
                Radio::make('over_allocation_approver')->label('Who approves an order past the allowance?')->options(ApprovalBlock::APPROVERS)->visible(fn (Get $get): bool => $get('mode') === 'over_allocation_only')->required(fn (Get $get): bool => $get('mode') === 'over_allocation_only'),
                TextInput::make('expiry_days')->label('Request expires after (days)')->integer()->minValue(1)->maxValue(90)->required()->visible(fn (Get $get): bool => $get('mode') !== 'none')->helperText('An approval request nobody answers lapses after this long.')->extraInputAttributes(['class' => 'max-w-32']),
            ], 'approval', []))->statePath('approval')->columnSpanFull(), summary: fn (): string => ApprovalBlock::MODES[$this->data['approval']['mode'] ?? 'over_allocation_only'] ?? '', openText: 'Which orders wait for a yes before they are sent.', title: 'Approvals'),
            $this->blockCard('ordering', 'allowance', 'heroicon-o-calendar', Group::make([
                Grid::make(['default' => 1, 'md' => 3])->schema($this->makeLive([
                    Select::make('period_months')->label('Period')->options(AllowanceBlock::PERIODS)->selectablePlaceholder(false)->required(),
                    Select::make('reset_basis')->label('Resets on')->options(['anniversary' => 'Start anniversary', 'fixed_date' => 'Fixed date'])->selectablePlaceholder(false)->required()->live(),
                    TextInput::make('cover_days')->label('Cover days')->integer()->minValue(0)->maxValue(365)->required()->helperText('Days of grace after a reset.'),
                ], 'allowance', [])),
                ...$this->makeLive([DatePicker::make('fixed_reset_date')->label('Fixed reset date')->native(false)->displayFormat('j M Y')->visible(fn (Get $get): bool => $get('reset_basis') === 'fixed_date')->required(fn (Get $get): bool => $get('reset_basis') === 'fixed_date')], 'allowance', []),
                View::make('filament.staff.editor.note')->viewData(['text' => 'A change to these terms applies once, when its version starts. Money already reserved for orders never moves.']),
            ])->statePath('allowance')->columnSpanFull()->extraAttributes(['class' => 'flex flex-col gap-4']), summary: fn (): string => (AllowanceBlock::PERIODS[(int) ($this->data['allowance']['period_months'] ?? 12)] ?? '').' · resets '.(($this->data['allowance']['reset_basis'] ?? 'anniversary') === 'fixed_date' ? 'on a fixed date' : 'on each start anniversary'), openText: 'How allowance periods work. Used by the allowance model and the employer model.', title: 'Allowance terms'),
            Section::make('Allowance groups and entitlements')
                ->description('Who gets what. Amounts are live data and change with Apply.')
                ->icon('heroicon-o-currency-dollar')
                ->collapsible()
                ->afterHeader([View::make('filament.staff.editor.entitlements-actions')->viewData(fn (): array => ['canSet' => self::permits(StaffActor::SET_UP)])])
                ->schema([
                    View::make('filament.staff.editor.entitlements')->viewData(fn (): array => $this->entitlementsView()),
                    $reserved('Replacement period per group', 'Let each allowance group have its own replacement period.'),
                    $reserved('Open allowances for existing people', 'When a group is added to a live contract, open accounts for people already there.'),
                    $reserved('Dollar allowances', 'Give each person a spend amount instead of an item count.'),
                ])
                ->id('card-entitlements')->key('card-entitlements'),
            $this->blockCard('ordering', 'custom_fields', 'heroicon-o-pencil', Group::make([View::make('filament.staff.editor.checkout-fields')->viewData(fn (): array => $this->checkoutFieldsView())])->columnSpanFull(), summary: fn (): string => count((array) ($this->data['custom_fields']['fields'] ?? [])).' fields', openText: 'What people fill in when they order.', title: 'Checkout fields', headerBefore: [View::make('filament.staff.editor.checkout-header')]),
            $reserved('Notifications', 'Choose who gets which emails for this contract.'),
        ];
    }

    /**
     * Group 6, as Figma B-09: who pays (a required rule block, with no answer until one is chosen) and the card for extras
     * (the same block's second setting), both autosaved to the draft. Nothing here is live data.
     *
     * @return list<Section|View>
     */
    private function paymentComponents(): array
    {
        $client = (string) ($this->contract()->client_name ?? $this->contract()->name);
        $chosen = fn (): bool => isset($this->keys['who_pays']) && ($this->data['who_pays']['payer_model'] ?? null) !== null;

        return [
            $this->blockCard('payments', 'who_pays', 'heroicon-o-currency-dollar', Group::make([
                View::make('filament.staff.editor.who-pays-cards')->viewData(fn (): array => ['options' => self::WHO_PAYS($client), 'chosen' => $chosen()]),
            ])->columnSpanFull(), summary: fn (): string => WhoPaysBlock::MODELS[$this->data['who_pays']['payer_model'] ?? ''] ?? 'Not chosen', openText: 'Required. Decides the payer for each line at checkout.', headerBefore: [View::make('filament.staff.editor.not-chosen')->viewData(fn (): array => ['chosen' => $chosen()])])
                ->extraAttributes(fn (): array => $chosen() ? [] : ['class' => 'ring-1 ring-[#d92d20]']),
            $this->blockCard('payments', 'who_pays', 'heroicon-o-credit-card', Group::make([
                View::make('filament.staff.editor.card-extras-toggle')->viewData(fn (): array => ['on' => (bool) ($this->data['who_pays']['card_extras_allowed'] ?? true)])->visible(fn (): bool => in_array($this->data['who_pays']['payer_model'] ?? null, [null, 'allowance'], true) || ! $chosen()),
                View::make('filament.staff.editor.note')->viewData(fn (): array => $this->cardExtrasNote($chosen())),
            ])->statePath('who_pays')->columnSpanFull()->extraAttributes(['class' => 'flex flex-col gap-3']), summary: fn (): string => ($this->data['who_pays']['card_extras_allowed'] ?? true) ? 'Card payments for extras allowed' : 'Card payments for extras not allowed', openText: 'Let people pay by card for anything their allowance or the employer does not cover.', title: 'Card for extras', id: 'card-card-extras', required: false),
            View::make('filament.staff.editor.note')->viewData(['text' => 'On a live contract, a change of payer applies to the next checkout. Earlier orders keep the payer they were placed with, and refunds go back to that payer. Allowance balances stay.']),
        ];
    }

    /**
     * Group 8, as Figma B-11: the return window and the reasons (a required rule block that autosaves), the notes, and the
     * blocks that are not built yet.
     *
     * @return list<Section|View>
     */
    private function returnsComponents(): array
    {
        return [
            $this->blockCard('returns', 'returns', 'heroicon-o-arrow-path', Group::make([
                ...$this->makeLive([TextInput::make('return_days')->label('Return window')->extraFieldWrapperAttributes(['class' => 'sm:w-1/2'])->integer()->minValue(0)->maxValue(365)->required()->suffix('days')->helperText('Counted from delivery. 0 means no returns (faulty items can still be returned).')], 'returns', []),
                View::make('filament.staff.editor.return-reasons')->viewData(fn (): array => ['reasons' => array_values(array_filter((array) ($this->data['returns']['reasons'] ?? []), 'is_string'))]),
                View::make('filament.staff.editor.note')->viewData(['text' => 'On a live contract, a shorter window applies only to new orders. Each order keeps the window it was placed with.']),
                View::make('filament.staff.editor.plain-note')->viewData(['text' => 'Refund, restock and allowance release happen on the Returns desk.']),
            ])->statePath('returns')->columnSpanFull()->extraAttributes(['class' => 'flex flex-col gap-4']), summary: fn (): string => (int) ($this->data['returns']['return_days'] ?? 30) === 0 ? 'No returns' : ($this->data['returns']['return_days'] ?? 30).' days · '.count((array) ($this->data['returns']['reasons'] ?? [])).' reasons', openText: 'Shown on each order. Returns after the window are refused.', title: 'Window and reasons'),
            View::make('filament.staff.editor.more-blocks')->viewData(['title' => 'More blocks for this group', 'blocks' => [
                ['Size exchanges', 'Swap an item for another size without a refund.', 'Coming later · G8'],
                ['Fixed return-reason types', 'Set reason types with labels you can rename.', 'Coming later'],
            ]]),
        ];
    }

    /** Adds a decoration on a product from the inline row: the decoration (if new) and the product link go into the same block, saved at once. */
    public function addDecorationRow(): void
    {
        abort_unless($this->group === ContractGroup::Catalogue->value, 404);
        abort_unless(self::permits(ContractParts::UPDATE_PERMISSION), 403);
        $this->enterContract();
        $this->decorationErrors = [];
        $row = $this->newDecoration;
        $name = trim((string) $row['name']);
        $products = app(ContractProductOptions::class)->options();

        if (! isset($products[(int) $row['product_id']])) {
            $this->decorationErrors['product_id'] = 'Choose a product.';
        }

        if ($name === '') {
            $this->decorationErrors['name'] = 'Type the decoration, for example Company logo.';
        }

        if (! isset(DecorationBlock::POSITIONS[(string) $row['position']])) {
            $this->decorationErrors['position'] = 'Choose a position.';
        }

        if ($this->decorationErrors !== []) {
            return;
        }

        $before = $this->data['decoration'] ?? [];
        $data = [...$before];
        $decorations = array_values((array) ($data['decorations'] ?? []));

        if (! collect($decorations)->contains(fn (mixed $d): bool => mb_strtolower((string) ($d['name'] ?? '')) === mb_strtolower($name))) {
            $decorations[] = ['key' => null, 'name' => $name, 'position' => $row['position'], 'method' => 'embroidery', 'artwork_ref' => trim((string) $row['artwork']) ?: null];
        }

        $data['decorations'] = $decorations;
        $data['applies'] = [...array_values((array) ($data['applies'] ?? [])), ['product_id' => (int) $row['product_id'], 'decoration' => $name, 'mandatory' => true, 'price_cents' => 0]];
        $this->data['decoration'] = $data;
        $this->autosave('decoration');

        if (($this->status['decoration']['state'] ?? '') === 'saved') {
            $this->newDecoration = ['product_id' => null, 'name' => '', 'position' => 'left_chest', 'artwork' => ''];

            return;
        }

        $this->decorationErrors['name'] = (string) ($this->status['decoration']['message'] ?? 'This decoration was not saved.');
        $this->data['decoration'] = $before;
    }

    /** Adds a return reason typed in the inline row, saved to the draft at once. */
    public function addReturnReason(): void
    {
        $this->openReturnReasons();
        $reason = trim($this->newReason);
        $reasons = array_values((array) ($this->data['returns']['reasons'] ?? []));

        if ($reason !== '' && $this->saveReturnReasons([...$reasons, $reason])) {
            $this->newReason = '';
        }
    }

    public function removeReturnReason(int $index): void
    {
        $this->openReturnReasons();
        $reasons = array_values((array) ($this->data['returns']['reasons'] ?? []));
        abort_unless(isset($reasons[$index]), 404);
        unset($reasons[$index]);
        $this->saveReturnReasons(array_values($reasons));
    }

    /** @param list<string> $reasons */
    private function saveReturnReasons(array $reasons): bool
    {
        $before = $this->data['returns'] ?? [];
        $this->data['returns'] = [...$before, 'reasons' => $reasons];
        $this->autosave('returns');

        if (($this->status['returns']['state'] ?? '') === 'saved') {
            return true;
        }

        $this->data['returns'] = $before;

        return false;
    }

    private function openReturnReasons(): void
    {
        abort_unless($this->group === ContractGroup::Returns->value, 404);
        $this->enterContract();
    }

    /**
     * Group 7, as Figma B-10: the delivery choices (a required rule block) and the account addresses (live data, read here;
     * the addresses are edited on each account). "Head office" as a default and the freight block have no stored setting
     * yet, so they are placeholders.
     *
     * @return list<Section|View>
     */
    private function deliveryComponents(): array
    {
        return [
            $this->blockCard('delivery', 'delivery', 'heroicon-o-truck', Group::make([
                View::make('filament.staff.editor.delivery-choices')->viewData(fn (): array => $this->deliveryChoicesView()),
            ])->columnSpanFull(), summary: fn (): string => (in_array('person', (array) ($this->data['delivery']['destinations'] ?? []), true) ? 'Home delivery on' : 'Home delivery off').' · default '.mb_strtolower(DeliveryDestination::tryFrom((string) ($this->data['delivery']['default_destination'] ?? ''))?->label() ?? ''), openText: 'Where orders may go, and which address is chosen first.', title: 'Delivery choices and default'),
            Section::make('Account and campus addresses')
                ->description('Edit an address on its account in Accounts and access.')
                ->icon('heroicon-o-map-pin')
                ->collapsible()
                ->afterHeader([View::make('filament.staff.editor.applies-now')])
                ->schema([View::make('filament.staff.editor.delivery-addresses')->viewData(fn (): array => ['rows' => $this->deliveryAddressRows()])])
                ->id('card-delivery-addresses')->key('card-delivery-addresses'),
            View::make('filament.staff.editor.reserved')->viewData(['title' => 'Freight', 'text' => 'Freight charges and rules for this contract.', 'badge' => 'Coming later · B4c']),
        ];
    }

    /** @return array<string, mixed> */
    private function deliveryChoicesView(): array
    {
        $accounts = self::permits(AccountsPage::VIEW_PERMISSION) ? Account::query()->whereNotNull('parent_id')->whereNotNull('address_line_one')->orderBy('name')->first() : null;

        return [
            'home' => in_array('person', (array) ($this->data['delivery']['destinations'] ?? []), true),
            'campus' => $accounts?->name ?? 'Your campus',
            'campusAddress' => $accounts === null ? 'Campus address on file' : collect([$accounts->address_line_one, $accounts->address_suburb, $accounts->address_state?->value, $accounts->address_postcode])->filter()->implode(', '),
        ];
    }

    /** @return list<array{account: string, address: string, used: string}> */
    private function deliveryAddressRows(): array
    {
        if (! self::permits(AccountsPage::VIEW_PERMISSION)) {
            return [];
        }

        $people = Membership::query()->where('is_recipient', false)->whereNull('left_on')->whereNull('deactivated_at')->pluck('account_id')->countBy();

        return Account::query()->get()->sortBy([fn (Account $a, Account $b): int => ($a->parent_id !== null) <=> ($b->parent_id !== null), 'name'])->map(fn (Account $account): array => [
            'account' => $account->name,
            'address' => $account->hasAddress() ? collect([$account->address_line_one, $account->address_suburb, $account->address_state?->value, $account->address_postcode])->filter()->implode(', ') : 'No address yet',
            'used' => match (true) {
                $account->parent_id === null => 'Head office people',
                (bool) $account->is_sub_agent => 'Sub-agent',
                default => ($people[$account->id] ?? 0).' '.(($people[$account->id] ?? 0) === 1 ? 'person' : 'people'),
            },
        ])->all();
    }

    /** "Allow home delivery": adds or removes the person's own address from the places orders may go, saved to the draft at once. */
    public function setHomeDelivery(bool $on): void
    {
        abort_unless($this->group === ContractGroup::Delivery->value, 404);
        $this->enterContract();
        $places = array_values(array_diff((array) ($this->data['delivery']['destinations'] ?? ['branch']), ['person']));
        $default = (string) ($this->data['delivery']['default_destination'] ?? 'branch');

        if ($on) {
            $places[] = 'person';
        } elseif ($default === 'person') {
            $default = 'branch';
            $places = array_values(array_unique([...$places, 'branch']));
        }

        $this->data['delivery'] = ['destinations' => $places === [] ? ['branch'] : $places, 'default_destination' => $on || $default !== 'person' ? $default : 'branch'];
        $this->autosave('delivery');
    }

    /** The card-for-extras switch: saved to the draft at once, like every rule block. */
    public function toggleCardExtras(): void
    {
        abort_unless($this->group === ContractGroup::Payment->value, 404);
        $this->enterContract();
        $this->data['who_pays']['card_extras_allowed'] = ! ($this->data['who_pays']['card_extras_allowed'] ?? true);
        $this->autosave('who_pays');
    }

    /** The note under "Card for extras", by who pays: shown only when it applies. @return array{text: string, tone: string} */
    private function cardExtrasNote(bool $chosen): array
    {
        return match ($chosen ? ($this->data['who_pays']['payer_model'] ?? null) : null) {
            'person' => ['text' => 'Not used: with “The person pays by card”, every line is already paid by card.', 'tone' => 'info'],
            'employer' => ['text' => 'Not used: with “The employer pays”, the employer is invoiced for every line and nobody pays by card.', 'tone' => 'info'],
            'allowance' => ['text' => 'On: the person pays by card for what the allowance does not cover. Off: an order past the allowance is refused.', 'tone' => 'info'],
            default => ['text' => 'No effect until you choose who pays. With “The person pays by card”, every line is already paid by card.', 'tone' => 'warning'],
        };
    }

    /** @return array<string, array{string, string}> the "Who pays" cards: stored value => title and description */
    private static function WHO_PAYS(string $client): array
    {
        return [
            'employer' => ['The employer pays', "Every line is invoiced to {$client} on the billing cycle."],
            'person' => ['The person pays by card', 'Each person pays at checkout. No invoice to the client.'],
            'allowance' => ['Allowance first, then the person pays by card', 'The allowance covers what it can. The person pays the rest at checkout.'],
        ];
    }

    /** The checkout fields as rows: what each says in one line, and the form of the one being edited. @return array<string, mixed> */
    private function checkoutFieldsView(): array
    {
        $types = CheckoutFieldType::options();
        $by = FieldFilledBy::options();
        $on = FieldShowsOn::options();
        $rows = [];

        foreach (array_values((array) ($this->data['custom_fields']['fields'] ?? [])) as $i => $field) {
            $shows = array_map(fn (string $where): string => mb_strtolower($on[$where] ?? $where), (array) ($field['shows_on'] ?? []));
            $rows[] = [
                'index' => $i,
                'label' => (string) ($field['label'] ?? ''),
                'line' => implode(' · ', array_filter([
                    $types[$field['type'] ?? ''] ?? '',
                    ($field['required'] ?? false) ? 'required' : 'optional',
                    'filled by '.mb_strtolower($by[$field['filled_by'] ?? ''] ?? ''),
                    $shows === [] ? '' : 'shown on '.implode(', ', $shows),
                ])),
            ];
        }

        return ['rows' => $rows, 'editing' => $this->editingField, 'fieldForm' => $this->fieldForm, 'types' => $types, 'filledBy' => $by, 'showsOn' => $on, 'canEdit' => self::permits(ContractParts::UPDATE_PERMISSION)];
    }

    /** "Add field": opens an empty field inline under the last row. Nothing is saved until it is named and saved. */
    public function addCheckoutField(): void
    {
        $this->openCheckoutFields();
        $this->editingField = count((array) ($this->data['custom_fields']['fields'] ?? []));
        $this->fieldForm = ['label' => '', 'type' => 'text', 'filled_by' => array_key_first(FieldFilledBy::options()), 'shows_on' => [], 'required' => false, 'choices' => ''];
    }

    public function editCheckoutField(int $index): void
    {
        $this->openCheckoutFields();
        $field = array_values((array) ($this->data['custom_fields']['fields'] ?? []))[$index] ?? abort(404);
        $this->editingField = $index;
        $this->fieldForm = [
            'label' => (string) ($field['label'] ?? ''), 'type' => (string) ($field['type'] ?? 'text'), 'filled_by' => (string) ($field['filled_by'] ?? ''),
            'shows_on' => array_values((array) ($field['shows_on'] ?? [])), 'required' => (bool) ($field['required'] ?? false), 'choices' => implode(', ', (array) ($field['choices'] ?? [])),
        ];
    }

    public function cancelCheckoutField(): void
    {
        $this->editingField = null;
        $this->fieldForm = [];
    }

    /** Saves the open field: into the block's list, then to the draft through the same autosave as every rule block. */
    public function saveCheckoutField(): void
    {
        $this->openCheckoutFields();
        abort_if($this->editingField === null, 404);
        $form = $this->fieldForm;
        $choices = array_values(array_filter(array_map('trim', explode(',', (string) ($form['choices'] ?? '')))));
        $fields = array_values((array) ($this->data['custom_fields']['fields'] ?? []));
        $fields[$this->editingField] = [
            'key' => $fields[$this->editingField]['key'] ?? null,
            'label' => trim((string) ($form['label'] ?? '')),
            'type' => (string) ($form['type'] ?? ''),
            'filled_by' => (string) ($form['filled_by'] ?? ''),
            'shows_on' => array_values((array) ($form['shows_on'] ?? [])),
            'required' => (bool) ($form['required'] ?? false),
            'choices' => ($form['type'] ?? '') === 'choice' ? $choices : [],
        ];

        if ($this->saveCheckoutList($fields)) {
            $this->cancelCheckoutField();
        }
    }

    public function removeCheckoutField(int $index): void
    {
        $this->openCheckoutFields();
        $fields = array_values((array) ($this->data['custom_fields']['fields'] ?? []));
        abort_unless(isset($fields[$index]), 404);
        unset($fields[$index]);
        $this->cancelCheckoutField();
        $this->saveCheckoutList(array_values($fields));
    }

    /** Dragging a row: the field at `$from` moves to position `$to`. */
    public function moveCheckoutField(int $from, int $to): void
    {
        $this->openCheckoutFields();
        $fields = array_values((array) ($this->data['custom_fields']['fields'] ?? []));
        abort_unless(isset($fields[$from]), 404);
        $moved = array_splice($fields, $from, 1);
        array_splice($fields, max(0, min($to, count($fields))), 0, $moved);
        $this->saveCheckoutList($fields);
    }

    /** @param list<array<string, mixed>> $fields */
    private function saveCheckoutList(array $fields): bool
    {
        $before = $this->data['custom_fields'] ?? [];
        $this->data['custom_fields'] = [...$before, 'fields' => $fields];
        $this->autosave('custom_fields');

        if (($this->status['custom_fields']['state'] ?? '') === 'saved') {
            return true;
        }

        $this->data['custom_fields'] = $before;

        return false;
    }

    private function openCheckoutFields(): void
    {
        abort_unless($this->group === ContractGroup::Ordering->value, 404);
        $this->enterContract();
    }

    /**
     * Group 4, as Figma B-07: the products and their prices (live data, applies now) and the decoration rules (a rule block
     * that autosaves), then the blocks that are not built yet. The price effective date, price history, a category filter and
     * the product-page note of the frame have no stored setting behind them.
     *
     * @return list<Section|View|Group>
     */
    private function catalogueComponents(): array
    {
        $fields = collect($this->makeLive(app(BlockRegistry::class)->find(ContractPartName::ProductsPrices, 'decoration')->fields(), 'decoration', []))->keyBy(fn ($field) => $field->getName());
        $reserved = fn (string $title, string $text, string $badge): View => View::make('filament.staff.editor.reserved')->viewData(['title' => $title, 'text' => $text, 'badge' => $badge]);

        return [
            Section::make('Products and contract prices')
                ->description('Clients see only these products, at these prices. A price change needs a reason.')
                ->icon('heroicon-o-tag')
                ->collapsible()
                ->afterHeader([View::make('filament.staff.editor.products-actions')->viewData(fn (): array => ['canAdd' => self::permits('Update:ContractProduct'), 'canHistory' => self::permits('ViewAny:ContractCatalogue')])])
                ->schema([View::make('filament.staff.products-card')->viewData(fn (): array => $this->productsView())])
                ->id('card-products')->key('card-products'),
            $this->blockCard('products_prices', 'decoration', 'heroicon-o-swatch', Group::make([
                View::make('filament.staff.editor.decoration-table')->viewData(fn (): array => ['rows' => $this->decorationRows(), 'products' => app(ContractProductOptions::class)->options(), 'positions' => DecorationBlock::POSITIONS, 'errors' => $this->decorationErrors]),
                Group::make([$fields['decorations'], $fields['applies']])->extraAttributes(['x-show' => 'open', 'x-cloak' => true, 'class' => 'flex flex-col gap-4']),
                Grid::make(['default' => 1, 'md' => 2])->schema([$fields['lead_time_days'], View::make('filament.staff.editor.product-note')]),
                $fields['no_change_of_mind_returns'],
                $reserved('Decoration price and “employer always pays”', 'Charge for decoration and always bill it to the employer.', 'Coming later · B4c'),
            ])->statePath('decoration')->columnSpanFull()->extraAttributes(['x-data' => '{ open: false }', 'class' => 'flex flex-col gap-4']), summary: fn (): string => count($this->decorationRows()).' products carry a decoration', openText: 'How each product is decorated. Shown on the product page and the packing slip.'),
            View::make('filament.staff.editor.more-blocks')->viewData(['title' => 'More blocks for this group', 'blocks' => [
                ['Quantity rules', 'Limit how many of a product each person may order.', 'Coming later · G10'],
                ['Starter kits', 'A set of items new people get when they join.', 'Coming later · G10'],
                ['Name personalisation', 'Names embroidered on items, and whether personalised items may be returned.', 'Coming later · G10'],
                ['Range visibility', 'Show some products only to certain job roles or campuses.', 'Coming later'],
            ]]),
        ];
    }

    /** @return list<array{product: string, decoration: string, position: string, artwork: string, key: int|string}> */
    private function decorationRows(): array
    {
        $data = (array) ($this->data['decoration'] ?? []);
        $products = app(ContractProductOptions::class)->options();
        $listed = [];

        foreach ((array) ($data['decorations'] ?? []) as $decoration) {
            $listed[mb_strtolower((string) ($decoration['name'] ?? ''))] = (array) $decoration;
        }

        $rows = [];

        foreach ((array) ($data['applies'] ?? []) as $key => $apply) {
            $found = $listed[mb_strtolower((string) ($apply['decoration'] ?? ''))] ?? [];
            $rows[$key] = [
                'product' => $products[(int) ($apply['product_id'] ?? 0)] ?? 'Choose a product',
                'decoration' => (string) ($apply['decoration'] ?? ''),
                'position' => DecorationBlock::POSITIONS[$found['position'] ?? ''] ?? '—',
                'artwork' => (string) ($found['artwork_ref'] ?? ''),
            ];
        }

        $used = array_map(fn (mixed $apply): string => mb_strtolower((string) ($apply['decoration'] ?? '')), array_values((array) ($data['applies'] ?? [])));

        foreach ($listed as $name => $decoration) {
            if (! in_array($name, $used, true)) {
                $rows['listed-'.$name] = ['product' => 'Not on any product yet', 'decoration' => (string) ($decoration['name'] ?? ''), 'position' => DecorationBlock::POSITIONS[$decoration['position'] ?? ''] ?? '—', 'artwork' => (string) ($decoration['artwork_ref'] ?? '')];
            }
        }

        return $rows;
    }

    private function staffSummary(): string
    {
        $parts = [];

        foreach (StaffDetailsBlock::LISTS as $list => $label) {
            $count = count(array_filter((array) ($this->data['staff_details'][$list] ?? [])));
            $parts[] = $count.' '.mb_strtolower($label);
        }

        return implode(' · ', $parts);
    }

    private function limitsSummary(): string
    {
        $limits = (array) ($this->data['structure_limits'] ?? []);
        $levels = max(1, min(StructureLimitsBlock::MAX_LEVELS, (int) ($limits['levels'] ?? 2)));
        $typed = array_values((array) ($limits['level_names'] ?? []));
        $names = [];

        for ($i = 0; $i < $levels; $i++) {
            $name = trim((string) ($typed[$i] ?? ''));
            $names[] = $name !== '' ? $name : ($i === 0 ? 'Head office' : ($levels === 2 ? 'Branch' : StructureLimitsBlock::DEFAULT_NAMES[$i]));
        }

        $branches = $limits['max_branches'] ?? null;
        $users = $limits['max_users'] ?? null;
        $caps = match (true) {
            $branches !== null && $users !== null => "up to {$branches} branches and {$users} users",
            $branches !== null => "up to {$branches} branches",
            $users !== null => "up to {$users} users",
            default => 'no limits',
        };

        return $levels.' levels: '.implode(', ', $names).' · clients '.(($limits['clients_add_branches'] ?? false) ? 'may' : 'may not').' add branches · '.$caps;
    }

    private function rolesSummary(): string
    {
        $names = ClientRole::query()->where('level', '<', ClientRole::MAIN_ADMIN_LEVEL)->orderByDesc('level')->pluck('name')->all();

        return (count($names) + 1).' roles · Main admin'.($names === [] ? '' : ', '.implode(' and ', array_filter([implode(', ', array_slice($names, 0, -1)), end($names)])));
    }

    /** @return array<string, mixed> every client role of the contract, with how many people hold it and what it may do. */
    private function rolesView(): array
    {
        $ceiling = (array) ($this->data['access_ceiling']['permissions'] ?? []);
        $held = Membership::query()->whereNull('left_on')->whereNull('deactivated_at')->pluck('client_role_id')->countBy();
        $roles = ClientRole::query()->where('level', '<', ClientRole::MAIN_ADMIN_LEVEL)->orderByDesc('level')->get()->map(fn (ClientRole $role): array => [
            'name' => $role->name,
            'people' => (int) ($held[$role->id] ?? 0),
            'can' => collect((array) $role->permissions)->map(fn (string $permission): string => ClientPermissions::LABELS[$permission] ?? $permission)->implode(', '),
            'blocked' => array_diff((array) $role->permissions, $ceiling) !== [],
        ])->all();

        return ['roles' => $roles, 'mainAdmins' => Membership::query()->where('is_main_admin', true)->whereNull('deactivated_at')->count()];
    }

    /**
     * Group 9: the cycle, the recipient and the payment terms (required, no default), a plain summary line, and the reserved
     * cards for invoice grouping and the PO number, which have no setting behind them until the billing task.
     *
     * @return list<Section|View>
     */
    private function invoicingComponents(): array
    {
        $fields = app(BlockRegistry::class)->find(ContractPartName::Invoices, 'invoice_schedule')->fields();
        [$cycle, $name, $email, $terms] = $fields;
        $cycle->helperText(null);
        $terms->label('Payment terms')->suffix('days')->placeholder('e.g. 14 days')->helperText(fn (Get $get): ?HtmlString => blank($get('payment_terms_days')) ? new HtmlString('<span class="text-[#b42318]">Required. There is no default; enter the terms agreed with this client.</span>') : null);
        $email->label('Invoice recipient email')->placeholder('accounts@client.com.au')->helperText(function (Get $get): ?HtmlString {
            if (filled($get('recipient_email'))) {
                return null;
            }

            $contact = $this->mainContactEmail();

            return new HtmlString('<span class="text-[#b42318]">Required.'.($contact === null ? '' : ' <button type="button" wire:click="useMainContact" class="underline" data-test="use-main-contact">Use the client contact: '.e($contact).'</button>').'</span>');
        });
        $name->label('Recipient name (optional)')->placeholder('Accounts payable');

        return [
            $this->blockCard('invoices', 'invoice_schedule', 'heroicon-o-document-text', Group::make([
                ...$this->makeLive([$cycle, $terms, $email, $name], 'invoice_schedule', []),
                View::make('filament.staff.editor.note')->viewData(['text' => 'Each invoice uses the buyer name, ABN, contact and recipient from the live version when it is made. The billing cycle and payment terms stay as they were when the order was placed.'])->columnSpanFull(),
            ])->statePath('invoice_schedule')->columnSpanFull()->columns(['default' => 1, 'md' => 2]), openText: 'The billing job invoices dispatched orders on this cycle.', title: 'Cycle, recipient and payment terms')
                ->extraAttributes(fn (): array => ['class' => $this->blockProblems('invoices', 'invoice_schedule') === [] ? '' : 'border border-[#d92d20] ring-1 ring-[#d92d20]']),
            Section::make('Invoice grouping')
                ->description('How dispatched lines are split into invoices each cycle.')
                ->icon('heroicon-o-square-3-stack-3d')->collapsible()
                ->afterHeader([View::make('filament.staff.editor.coming-badge')])
                ->schema([View::make('filament.staff.editor.coming-cards')->viewData(['key' => 'invoice-grouping', 'columns' => 2, 'options' => [['Per contract', 'One invoice per cycle.'], ['Per campus or account', 'One invoice per account each cycle.'], ['Per cost centre', 'Uses the cost centre on the person or the account.'], ['Per person, per order', 'Each order is invoiced on its own.']], 'note' => null])])
                ->id('card-invoice-grouping')->key('card-invoice-grouping'),
            Section::make('PO number')
                ->description('Where the purchase order number comes from. It prints on the invoice.')
                ->icon('heroicon-o-tag')->collapsible()
                ->afterHeader([View::make('filament.staff.editor.coming-badge')])
                ->schema([View::make('filament.staff.editor.coming-cards')->viewData(['key' => 'po-number', 'columns' => 3, 'options' => [['Fixed for the contract', 'One PO for every invoice.'], ['Fixed per campus or cost centre', 'Set on each account or cost centre.'], ['Entered per order', 'Uses the checkout field “PO or reference”.']], 'note' => 'The invoice shows the grouping, and the PO for each line or for the whole invoice.'])])
                ->id('card-po-number')->key('card-po-number'),
        ];
    }

    /** The main contact's email in the draft, or null when it is empty or not an email. */
    private function mainContactEmail(): ?string
    {
        $email = trim((string) ($this->data['client_details']['contact_email'] ?? ''));

        return filter_var($email, FILTER_VALIDATE_EMAIL) === false ? null : $email;
    }

    /** Fills the invoice recipient with the main contact's email (the person confirms it by choosing; it starts empty). */
    public function useMainContact(): void
    {
        $group = ContractGroup::tryFrom($this->group);
        abort_unless($group === ContractGroup::Invoicing, 404);
        abort_unless(self::permits(ContractParts::UPDATE_PERMISSION), 403);
        $this->enterContract();
        $email = $this->mainContactEmail();

        if ($email === null) {
            return;
        }

        $this->data['invoice_schedule']['recipient_email'] = $email;
        $this->autosave('invoice_schedule');
    }

    /** The internal label: live data, saved with its own button (never autosaved), unique, staff only. */
    private function labelCard(): Section
    {
        return Section::make('Internal label')
            ->description(fn (): HtmlString => $this->summaryLines($this->contract()->name.'. Staff only, and unique: one client may hold two contracts.', 'Staff only. Tells two contracts for the same client apart.'))
            ->icon('heroicon-o-lock-closed')
            ->collapsible()
            ->collapsed()
            ->id('card-internal-label')
            ->afterHeader([View::make('filament.staff.editor.label-badges')])
            ->schema([
                Grid::make(['default' => 1, 'md' => 2])->schema([
                    Group::make([
                        TextInput::make('internal_label')->label('Internal label')->maxLength(ContractLabel::MAX)->helperText('Must be unique. Changing it never changes the web address.'),
                        View::make('filament.staff.editor.label-save')->viewData(fn (): array => ['changed' => $this->labelChanged(), 'error' => $this->labelError]),
                    ]),
                    View::make('filament.staff.editor.label-preview')->viewData(fn (): array => ['legal' => $this->data['client_details']['client_name'] ?? $this->contract()->client_name, 'label' => $this->contract()->name]),
                ]),
            ])
            ->key('card-internal-label');
    }

    /** @return list<Section|View> */
    private function brandingComponents(): array
    {
        if (! $this->canSeeBranding()) {
            return [View::make('filament.staff.editor.reserved')->viewData(['title' => 'Branding', 'text' => 'Your role doesn’t include branding.'])];
        }

        return [
            View::make('filament.staff.editor.branding-intro')->viewData(fn (): array => ['firstPublish' => ! app(ContractVersions::class)->live() instanceof ContractVersion]),
            Section::make('Logo and colours')->description('Used in the client portal’s top bar, emails and the sign-in page.')->icon('heroicon-o-swatch')
                ->afterHeader([View::make('filament.staff.editor.applies-now')])
                ->disabled(fn (): bool => ! self::permits(ContractBranding::PERMISSION))
                ->schema([
                    Grid::make(['default' => 1, 'md' => 2])->schema([
                        ColorPicker::make('primary')->live()->label('Primary colour')->helperText('Buttons and links. White text on it must be easy to read.')->regex(ContractBrand::HEX),
                        ColorPicker::make('accent')->live()->label('Accent colour (optional)')->regex(ContractBrand::HEX),
                    ])->statePath('brand'),
                    View::make('filament.staff.editor.branding-logo')->viewData(fn (): array => $this->brandingView()),
                ])->key('card-branding'),
            Section::make('Sign-in link')->description('The branded address the client uses to sign in. Only people in this contract can sign in through it.')->icon('heroicon-o-link')
                ->schema([View::make('filament.staff.editor.sign-in-link')->viewData(fn (): array => ['url' => self::permits(ContractBranding::PERMISSION) ? SignInBrand::signInUrl($this->contract()) : null, 'canRotate' => self::permits(ContractBranding::PERMISSION)])])
                ->key('card-signin-link'),
            Section::make('Sign-in page')->description('The heading and message people see beside the sign-in form. Plain text.')->icon('heroicon-o-arrow-right-on-rectangle')
                ->afterHeader([View::make('filament.staff.editor.applies-now')])
                ->disabled(fn (): bool => ! self::permits(ContractBranding::PERMISSION))
                ->schema([
                    Group::make([
                        TextInput::make('welcome_heading')->live(debounce: 300)->label('Sign-in heading')->maxLength(80)->placeholder('Uniforms for the team'),
                        TextInput::make('welcome_message')->live(debounce: 300)->label('Sign-in message')->maxLength(200)->placeholder('Order your staff uniform, see your allowance and track deliveries.'),
                    ])->statePath('brand')->columns(['default' => 1, 'md' => 2]),
                    View::make('filament.staff.editor.branding-preview')->viewData(fn (): array => $this->brandingView()),
                ])->key('card-signin'),
        ];
    }

    /** Makes a new branded sign-in link. Every earlier link for this contract stops working. */
    public function rotateKeyAction(): Action
    {
        return Action::make('rotateKey')
            ->label('Create or reset sign-in link')
            ->icon('heroicon-m-key')
            ->color('gray')
            ->authorize(fn (): bool => self::permits(ContractBranding::PERMISSION))
            ->requiresConfirmation()
            ->modalDescription('This makes a new branded sign-in link. Every earlier link for this contract stops working.')
            ->action(function (): void {
                $this->enterContract();
                Outcome::run(fn () => app(ContractBranding::class)->rotateEntryKey($this->contract(), $this->staff()), 'Sign-in link created');
            });
    }

    private function canSeeBranding(): bool
    {
        return self::permits(ContractBranding::VIEW_PERMISSION);
    }

    /** @return array<string, mixed> */
    private function brandingView(): array
    {
        $contract = $this->contract();
        $saved = ContractBrand::for($contract);
        $primary = (string) ($this->data['brand']['primary'] ?? '');
        $valid = preg_match(ContractBrand::HEX, $primary) === 1;
        $ratio = $valid ? ContractBranding::contrastWithWhite($primary) : null;

        return [
            'saved' => $saved,
            'primary' => $valid ? strtoupper($primary) : $saved->primary,
            'ratio' => $ratio,
            'passes' => $ratio === null || $ratio >= 4.5,
            'heading' => $this->data['brand']['welcome_heading'] ?? null,
            'message' => $this->data['brand']['welcome_message'] ?? null,
            'name' => $saved->name,
            'canApply' => self::permits(ContractBranding::PERMISSION),
            'changed' => $this->brandChanged(),
            'errors' => $this->brandErrors,
            'logoName' => $this->logo?->getClientOriginalName(),
            'hasLogo' => $saved->logoPath !== null,
        ];
    }

    private function brandChanged(): bool
    {
        return $this->logo !== null || ($this->data['brand']['remove_logo'] ?? false) === true || array_map(fn (mixed $v): mixed => $v === '' ? null : $v, (array) $this->data['brand']) != array_map(fn (mixed $v): mixed => $v === '' ? null : $v, $this->brandFrom($this->contract()));
    }

    /** @return array<string, mixed> */
    private function brandFrom(Contract $contract): array
    {
        return [
            'primary' => $contract->brand_primary, 'accent' => $contract->brand_accent,
            'welcome_heading' => $contract->brand_welcome_heading, 'welcome_message' => $contract->brand_welcome_message,
            'remove_logo' => false,
        ];
    }

    /** Writes the branding (colours, sign-in text, logo) in one audited save. Nothing is saved before this. */
    public function applyBranding(): void
    {
        abort_unless(self::permits(ContractBranding::PERMISSION), 403);
        $this->enterContract();
        $this->brandErrors = [];
        $brand = (array) ($this->data['brand'] ?? []);

        try {
            app(ContractBranding::class)->save($this->contract(), [
                'brand_primary' => $brand['primary'] ?? null, 'brand_accent' => $brand['accent'] ?? null,
                'brand_welcome_heading' => $brand['welcome_heading'] ?? null, 'brand_welcome_message' => $brand['welcome_message'] ?? null,
                'remove_logo' => (bool) ($brand['remove_logo'] ?? false),
            ], $this->logo, $this->staff());
        } catch (AuthorizationException) {
            abort(403);
        } catch (ValidationException $invalid) {
            $this->brandErrors = array_map(fn (array $messages): array => array_values($messages), $invalid->errors());

            return;
        } catch (ContractRulesRefused $refused) {
            $this->brandErrors = ['form' => [$refused->getMessage()]];

            return;
        }

        $this->logo = null;
        $this->enterContract();
        $this->data['brand'] = $this->brandFrom($this->contract());
        Notification::make()->success()->title('Branding applied')->send();
    }

    /** Puts the saved branding back and forgets the chosen logo. */
    public function discardBranding(): void
    {
        $this->enterContract();
        $this->logo = null;
        $this->brandErrors = [];
        $this->data['brand'] = $this->brandFrom($this->contract());
    }

    private function labelChanged(): bool
    {
        return ContractLabel::clean((string) ($this->data['internal_label'] ?? '')) !== $this->contract()->name;
    }

    /** Saves the label (only on this button), audited. A taken or empty label shows the refusal and saves nothing. */
    public function saveLabel(): void
    {
        abort_unless(self::permits(ContractLabel::PERMISSION), 403);
        $this->enterContract();
        $this->labelError = null;

        try {
            $renamed = app(ContractLabel::class)->rename($this->contract(), (string) ($this->data['internal_label'] ?? ''), $this->staff());
        } catch (AuthorizationException) {
            abort(403);
        } catch (ContractRulesRefused $refused) {
            $this->labelError = $refused->getMessage();

            return;
        }

        $this->data['internal_label'] = $renamed->name;
        $this->enterContract();
    }

    /**
     * A block as a collapsible card with its badges, its not-saved alert and its fields.
     */
    private function blockCard(string $part, string $type, string $icon, Group|Grid $fields, ?Closure $summary = null, ?string $openText = null, ?string $title = null, array $headerBefore = [], ?string $id = null, ?bool $required = null): Section
    {
        $block = app(BlockRegistry::class)->find(ContractPartName::from($part), $type);

        return Section::make($title ?? $block->label())
            ->description($summary === null ? ($openText ?? $block->description()) : fn (): HtmlString => $this->summaryLines($summary(), $openText ?? $block->description()))
            ->icon($icon)
            ->collapsible()
            ->collapsed(fn (): bool => ! in_array($type, ['client_details', 'staff_details', 'decoration', 'who_can_order', 'approval', 'allowance', 'custom_fields', 'who_pays', 'delivery', 'returns', 'invoice_schedule'], true) && ! isset($this->status[$type]) && $this->blockProblems($part, $type) === [])
            ->afterHeader([...$headerBefore, View::make('filament.staff.editor.badges')->viewData(fn (): array => [
                'required' => $required ?? $block->required(),
                'stored' => isset($this->keys[$type]),
                'status' => $this->status[$type] ?? null,
            ])])
            ->schema([$fields, View::make('filament.staff.editor.refused')->viewData(fn (): array => ['status' => $this->status[$type] ?? null, 'type' => $type, 'label' => $block->label()])])
            ->id($id ?? "card-{$type}")
            ->key($id ?? "card-{$type}");
    }

    /** A card's description: the one-line summary while it is closed, the plain description while it is open. */
    private function summaryLines(string $summary, string $open): HtmlString
    {
        return new HtmlString('<span x-show="isCollapsed" data-test="card-summary">'.e($summary).'</span><span x-show="! isCollapsed" x-cloak>'.e($open).'</span>');
    }

    private function datesSummary(): string
    {
        $live = app(ContractVersions::class)->live();
        $ends = $this->data['contract_dates']['ends_on'] ?? null;
        $start = $live === null ? 'Starts on publish' : 'Started '.$live->effective_from->timezone(TimeWindows::ZONE)->format('d/m/Y');

        return $start.' · '.(blank($ends) ? 'no end date (default)' : 'ends '.CarbonImmutable::parse($ends)->format('d/m/Y'));
    }

    private function helpSummary(): string
    {
        $help = $this->data['help_contact'] ?? [];

        if ($help === [] || ($help['use_business_details'] ?? true)) {
            return 'Uses Southern Uniforms’ help details from Business details'.($help === [] ? ' (default)' : '');
        }

        return 'Own help contact: '.collect([$help['email'] ?? null, $help['phone'] ?? null])->filter()->implode(' · ');
    }

    /**
     * The block's own form fields, saving as the person works: text on leaving the field, choices and switches at once.
     * Fields of the help block that only apply with the switch off hide while it is on.
     *
     * @param  array<string, int>  $spans  column spans by field name
     * @return list<Group>
     */
    private function liveFields(string $part, string $type, array $spans = []): array
    {
        $fields = app(BlockRegistry::class)->find(ContractPartName::from($part), $type)->fields();
        $wrapped = $this->makeLive($fields, $type, $spans);

        return [Group::make($wrapped)->statePath($type)->columnSpanFull()->columns(['default' => 1, 'md' => $type === 'client_details' ? 6 : 2])];
    }

    /**
     * Makes the block's fields save as the person works, looking inside grids (the limits block lays its fields out in rows).
     * Text inside a grid stays; text at the top level of a block is not shown here.
     *
     * @param  array<int, mixed>  $components
     * @param  array<string, int>  $spans
     * @return list<mixed>
     */
    private function makeLive(array $components, string $type, array $spans, bool $nested = false): array
    {
        $out = [];

        foreach ($components as $component) {
            if ($component instanceof Field && ! $component instanceof Repeater) {
                $name = $component->getName();
                $component->live(onBlur: $component instanceof TextInput || $component instanceof Textarea);

                if (isset($spans[$name])) {
                    $component->columnSpan($spans[$name]);
                }

                if ($type === 'client_details') {
                    $component->columnSpan(in_array($name, ['client_name', 'abn'], true) ? 3 : 2);
                }

                if ($type === 'help_contact' && in_array($name, ['email', 'phone', 'hours'], true)) {
                    $component->visible(fn (Get $get): bool => ! $get('use_business_details'));
                }

                $out[] = $component;
            } elseif ($component instanceof Repeater) {
                $component->live();
                $out[] = $component->schema($this->makeLive($component->getDefaultChildComponents(), $type, $spans, true));
            } elseif ($component instanceof Grid) {
                $children = $this->makeLive($component->getDefaultChildComponents(), $type, $spans, true);
                $out[] = $component->schema($children);
            } elseif ($nested || $type === 'structure_limits') {
                $out[] = $component;
            }
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private function startDateView(): array
    {
        $live = app(ContractVersions::class)->live();

        return ['text' => $live === null ? 'Starts when you publish' : 'Started '.$live->effective_from->timezone('Australia/Sydney')->format('d/m/Y')];
    }

    /** @return list<string> what is missing from this block, for opening its card */
    private function blockProblems(string $part, string $type): array
    {
        $group = ContractGroup::tryFrom($this->group);

        return $group === null ? [] : array_column(array_filter(app(ContractGroups::class)->all()[$group->value]['items'], fn (array $item): bool => $item['type'] === $type), 'reason');
    }

    /** @return array<string, mixed> */
    private function navView(): array
    {
        $states = app(ContractGroups::class)->all();
        $registry = app(BlockRegistry::class);
        $toFinish = array_sum(array_map(fn (array $state): int => count($state['items']), $states));
        $groups = [];

        foreach (ContractGroup::cases() as $group) {
            $unsaved = [];

            foreach ($this->status as $type => $status) {
                $part = $status['state'] === 'saved' ? null : $this->partOf($group, (string) $type);

                if ($part !== null) {
                    array_push($unsaved, ...(($status['fields'] ?? []) !== [] ? $status['fields'] : [$registry->find($part, (string) $type)->label()]));
                }
            }

            $groups[] = [
                'value' => $group->value,
                'number' => $group->number(),
                'label' => $group->label(),
                'state' => $states[$group->value]['state'],
                'summary' => $unsaved === [] ? ($this->group === $group->value && $states[$group->value]['state'] === 'not_started' ? 'In progress' : $states[$group->value]['summary']) : 'Not saved: '.implode(', ', $unsaved),
                'current' => $this->group === $group->value,
            ];
        }

        return [
            'groups' => $groups,
            'review' => ['current' => $this->group === self::REVIEW, 'summary' => $toFinish === 0 ? 'Ready to check' : $toFinish.' '.($toFinish === 1 ? 'item' : 'items').' to finish'],
            'previewUrl' => $this->portalUrl(),
        ];
    }

    /** @return array<string, mixed> */
    private function headingView(): array
    {
        $group = ContractGroup::tryFrom($this->group);

        return [
            'eyebrow' => $group === null ? 'LAST STEP' : 'GROUP '.$group->number().' OF 9',
            'title' => $group?->label() ?? 'Review and publish',
            'description' => $group?->description() ?? 'Check everything in plain words, choose when it starts, then publish. Nothing changes for anyone until you do.',
            'tabs' => $group === ContractGroup::Client ? ['details' => 'Details', ...($this->canSeeBranding() ? ['branding' => 'Branding'] : [])] : [],
            'tab' => $this->tab,
        ];
    }

    /** @return array<string, mixed> */
    private function footerView(): array
    {
        $group = ContractGroup::tryFrom($this->group);
        $next = $group === null ? null : ($group->next() === null ? self::REVIEW : $group->next()->value);
        $previous = $group === null ? ContractGroup::Invoicing : $group->previous();
        $nextLabel = $next === self::REVIEW ? 'Review and publish' : ($group?->next()?->label());

        return [
            'previous' => $previous?->value,
            'previousLabel' => $previous?->label(),
            'next' => $this->group === self::REVIEW ? null : $next,
            'nextLabel' => $nextLabel,
            'note' => $this->group === self::REVIEW ? 'The draft is saved. You can publish later.' : 'You can leave at any time. The draft is kept and reopens at this group.',
        ];
    }

    /** @return array<string, mixed> */
    private function summaryView(ContractGroup $group): array
    {
        $registry = app(BlockRegistry::class);
        $parts = ContractPart::query()->get()->keyBy(fn (ContractPart $part): string => $part->part->value);
        $state = app(ContractGroups::class)->all()[$group->value];
        $cards = [];

        foreach ($group->blocks() as $partValue => $types) {
            $part = ContractPartName::from($partValue);
            $stored = collect($parts->get($partValue)->blocks ?? [])->keyBy('type');

            foreach ($types as $type) {
                $block = $registry->forPart($part)[$type] ?? null;

                if ($block === null) {
                    continue;
                }

                $cards[] = [
                    'label' => $block->label(),
                    'description' => $block->description(),
                    'summary' => $stored->has($type) ? BlockSummary::of($block, $stored->get($type)['data']) : 'Not filled in yet.',
                    'problems' => array_column(array_filter($state['items'], fn (array $item): bool => $item['type'] === $type), 'reason'),
                ];
            }
        }

        return ['cards' => $cards, 'links' => $this->legacyLinks($group), 'problems' => array_column(array_filter($state['items'], fn (array $item): bool => $item['type'] === ''), 'reason'), 'editsHere' => $group->editsHere()];
    }

    /**
     * Where each group's content is edited until it moves into this page: the older rules editor, or the page for live data.
     *
     * @return list<array{label: string, url: string}>
     */
    private function legacyLinks(ContractGroup $group): array
    {
        $slug = $this->contract()->slug;
        $rules = fn (ContractPartName $part): array => ContractBuilder::canAccess() ? [['label' => 'Open the current editor', 'url' => ContractBuilder::getUrl(['contract' => $slug, 'tab' => $part->value])]] : [];

        return match ($group) {
            ContractGroup::Accounts => [], // edited in this page now
            ContractGroup::People => [], // edited in this page now
            ContractGroup::Catalogue => [], // edited in this page now
            ContractGroup::Ordering => [], // edited in this page now
            ContractGroup::Payment => [], // edited in this page now
            ContractGroup::Delivery => [], // edited in this page now
            ContractGroup::Returns => [], // edited in this page now
            ContractGroup::Invoicing => $rules(ContractPartName::Invoices),
            ContractGroup::Client => [],
        };
    }

    /**
     * Review and publish (Figma B-14, B-15): the checklist and the contract in plain words on the left; the spend-safety
     * warning, a scheduled version that a publish would replace, the start date and Publish on the right.
     *
     * @return list<Grid>
     */
    private function reviewComponents(): array
    {
        $review = app(ContractReview::class);
        $name = $this->contract()->client_name ?? $this->contract()->name;

        return [Grid::make(['default' => 1, 'xl' => 3])->schema([
            Group::make([
                View::make('filament.staff.editor.review')->viewData(fn (): array => ['checklist' => $review->checklist(), 'toFix' => $this->toFix()]),
                View::make('filament.staff.editor.review-words')->viewData(fn (): array => ['lines' => $review->words($name)]),
            ])->gap(false)->columnSpan(['xl' => 2]),
            Group::make([
                View::make('filament.staff.editor.review-warnings')->viewData(fn (): array => [
                    'spend' => $review->spendUnlimited(),
                    'client' => $name,
                    'scheduled' => $review->scheduled()?->effective_from->timezone(TimeWindows::ZONE)->format('d/m/Y'),
                ]),
                Section::make('When it starts')->description(fn (): string => 'Version '.app(ContractReview::class)->nextNumber())->icon('heroicon-o-calendar')->statePath('publish')->schema([Group::make([
                    DatePicker::make('on')->label('Effective date')->native(false)->required()->live()->minDate(now(TimeWindows::ZONE)->startOfDay())
                        ->helperText('Today or later, Sydney time. It starts at midnight. A later date schedules this version; only one can wait at a time.'),
                    Radio::make('mode')->label('Allowance changes')->options(AllowanceMode::options())->required()
                        ->helperText('“Apply now” changes balances when this version starts; otherwise at each person’s next reset.'),
                    View::make('filament.staff.editor.review-on-publish')->viewData(fn (): array => ['invites' => $review->invitesToSend(), 'client' => $name, 'number' => $review->nextNumber()]),
                    View::make('filament.staff.editor.review-publish'),
                    View::make('filament.staff.editor.plain-note')->viewData(fn (): array => ['text' => 'Fix '.$this->toFix().' '.($this->toFix() === 1 ? 'item' : 'items').' to publish.', 'tone' => 'danger'])->visible(fn (): bool => $this->toFix() > 0),
                    View::make('filament.staff.editor.review-stale'),
                ])->extraAttributes(['class' => 'flex flex-col gap-5'])->columnSpanFull()]),
            ])->gap(false)->columnSpan(['xl' => 1]),
        ])];
    }

    /** How many things still stop a publish. */
    private function toFix(): int
    {
        return array_sum(array_map(fn (array $state): int => count($state['items']), app(ContractGroups::class)->all()));
    }

    /** "Publish version N": asks to confirm (naming a scheduled version it replaces), and for a fresh code when the draft ends the contract sooner. */
    public function publishVersionAction(): Action
    {
        $on = fn (): string => (string) ($this->data['publish']['on'] ?? '');

        return Action::make('publishVersion')
            ->label(fn (): string => 'Publish version '.app(ContractReview::class)->nextNumber())
            ->icon('heroicon-m-paper-airplane')
            ->visible(fn (): bool => self::permits(ContractVersions::PUBLISH_PERMISSION) && $this->contract()->status !== ContractStatus::Archived)
            ->authorize(fn (): bool => self::permits(ContractVersions::PUBLISH_PERMISSION))
            ->disabled(fn (): bool => $this->toFix() > 0 || ! $this->publishChoicesValid())
            ->extraAttributes(['class' => 'w-full'])
            ->requiresConfirmation()
            ->modalHeading(fn (): string => 'Publish version '.app(ContractReview::class)->nextNumber().'?')
            ->modalDescription(function () use ($on): string {
                $scheduled = app(ContractReview::class)->scheduled();
                $replaces = $scheduled === null ? '' : 'Publishing now replaces the version scheduled for '.$scheduled->effective_from->timezone(TimeWindows::ZONE)->format('d/m/Y').'. ';

                return $replaces.'This version starts on '.CarbonImmutable::parse(substr($on(), 0, 10))->format('d/m/Y').'. Orders keep the version they were placed under.';
            })
            ->schema([Outcome::codeField(fn (): bool => $this->draftMovesEndEarlier() || ($this->publishReopens($on()) && app(ContractLifecycle::class)->reopenNeedsEndCode($this->contract())))])
            ->action(function (array $data) use ($on): void {
                abort_unless(self::permits(ContractVersions::PUBLISH_PERMISSION), 403);
                abort_unless($this->publishChoicesValid(), 422);
                $mode = AllowanceMode::from((string) $this->data['publish']['mode']);
                $effective = CarbonImmutable::parse(substr($on(), 0, 10), TimeWindows::ZONE);

                $this->runPublish($effective->toDateString(), $mode, $data['code'] ?? null, $this->publishSeenVersion);
            });
    }

    /** The effective date is a real date from today (Sydney) on, and an allowance choice is made: both checked here, on the server. */
    private function publishChoicesValid(): bool
    {
        $on = is_string($this->data['publish']['on'] ?? null) ? substr($this->data['publish']['on'], 0, 10) : null;

        if ($on === null || preg_match('/^\d{4}-\d{2}-\d{2}$/', $on) !== 1 || ! checkdate((int) substr($on, 5, 2), (int) substr($on, 8, 2), (int) substr($on, 0, 4))) {
            return false;
        }

        return AllowanceMode::tryFrom((string) ($this->data['publish']['mode'] ?? '')) !== null
            && CarbonImmutable::parse($on, TimeWindows::ZONE)->gte(now(TimeWindows::ZONE)->startOfDay());
    }

    private function partOf(ContractGroup $group, string $type): ?ContractPartName
    {
        foreach ($group->blocks() as $part => $types) {
            if (in_array($type, $types, true)) {
                return ContractPartName::from($part);
            }
        }

        return null;
    }

    /** @return array{type: string, key: string, data: array<string, mixed>}|null */
    private function storedBlock(ContractPartName $part, string $type): ?array
    {
        $row = ContractPart::query()->where('part', $part->value)->first();

        return collect($row->blocks ?? [])->firstWhere('type', $type);
    }

    /**
     * Fills the form from the stored blocks of the group's editable blocks; a block not saved yet shows the defaults a new contract gets.
     */
    private function loadBlocks(?string $only = null): void
    {
        $this->data['internal_label'] ??= $this->contract()->name;
        $this->data['brand'] ??= $this->brandFrom($this->contract());
        $parts = app(ContractParts::class);
        $contract = $this->contract();

        foreach (self::EDITABLE as $group) {
            foreach ($group->blocks() as $partValue => $types) {
                $part = ContractPartName::from($partValue);

                foreach ($types as $type) {
                    if ($only !== null && $only !== $type) {
                        continue;
                    }

                    $stored = $this->storedBlock($part, $type);
                    $this->keys = $stored === null ? array_diff_key($this->keys, [$type => true]) : [...$this->keys, $type => $stored['key']];
                    $this->tokens[$type] = $parts->blockToken($part, $stored['key'] ?? null, $type);
                    $this->data[$type] = $this->withFormDefaults($type, $stored['data'] ?? ($type === 'client_details' ? ['client_name' => $contract->client_name ?? $contract->name] : []));
                }
            }
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function withFormDefaults(string $type, array $data): array
    {
        return match (true) {
            $type === 'structure_limits' && ! array_key_exists('clients_add_branches', $data) => ['levels' => 2, 'level_names' => ['Head office', 'Branch'], 'clients_add_branches' => false, ...$data],
            $type === 'access_ceiling' => ['permissions' => ClientPermissions::all(), ...$data],
            $type === 'returns' => ['return_days' => 30, 'reasons' => ['Wrong size', 'Faulty item'], ...$data],
            $type === 'delivery' => ['destinations' => ['branch'], 'default_destination' => 'branch', ...$data],
            $type === 'who_pays' => ['card_extras_allowed' => true, ...$data],
            $type === 'who_can_order' => ['who_orders' => 'both', 'order_edit_hours' => 24, ...$data],
            $type === 'approval' => ['mode' => 'over_allocation_only', 'over_allocation_approver' => 'su', 'expiry_days' => 14, ...$data],
            $type === 'allowance' => ['period_months' => 12, 'reset_basis' => 'anniversary', 'cover_days' => 60, ...$data],
            $type === 'custom_fields' => ['fields' => [], ...$data],
            $type === 'decoration' => ['decorations' => [], 'applies' => [], 'lead_time_days' => 0, 'no_change_of_mind_returns' => true, 'employer_always_pays' => false, ...$data],
            $type === 'staff_details' => [...array_fill_keys(array_keys(StaffDetailsBlock::LISTS), []), ...$data],
            $type === 'help_contact' && ! array_key_exists('use_business_details', $data) => [...$data, 'use_business_details' => true],
            // The cycle shows 30 days on a new contract (as ContractDefaults seeds it); the recipient and the terms stay empty.
            $type === 'invoice_schedule' && ! array_key_exists('billing_cycle_days', $data) => [...$data, 'billing_cycle_days' => 30],
            default => $data,
        };
    }

    private function validGroup(string $asked, string $fallback): string
    {
        foreach ([$asked, $fallback] as $candidate) {
            if ($candidate === self::REVIEW || ContractGroup::tryFrom($candidate) !== null) {
                return $candidate;
            }
        }

        return ContractGroup::Client->value;
    }

    private function validTab(string $tab): string
    {
        return $this->group === ContractGroup::Client->value && $tab === 'branding' && $this->canSeeBranding() ? 'branding' : 'details';
    }

    private function sessionKey(): string
    {
        return "contract-editor.group.{$this->contractId}";
    }

    private function portalUrl(): ?string
    {
        return self::permits(ContractBranding::PERMISSION) ? SignInBrand::signInUrl($this->contract()) : null;
    }

    private function contract(): Contract
    {
        return app(ContractContext::class)->contract();
    }

    /** Checked on every request: a contract the person may no longer see, or that is gone, is a 404. */
    private function enterContract(): void
    {
        $found = StaffContracts::query()->whereKey($this->contractId)->first();
        abort_if($found === null, 404);
        app(ContractContext::class)->set($found);
        app()->forgetInstance(ContractProductOptions::class);
    }

    private function staff(): Staff
    {
        $by = Filament::auth()->user();
        abort_unless($by instanceof Staff, 403);

        return $by;
    }

    private function formSchema(): Schema
    {
        return $this->getSchema('form') ?? throw new LogicException('The editor form is missing.');
    }
}
