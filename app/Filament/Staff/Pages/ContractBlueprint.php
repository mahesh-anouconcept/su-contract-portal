<?php

namespace App\Filament\Staff\Pages;

use App\Audit\ActivityLog;
use App\Auth\PanelAccess;
use App\Auth\StaffRoles;
use App\Auth\StepUp;
use App\Auth\StaffContracts;
use App\ContractEngine\BlockLibrary;
use App\ContractEngine\Components\AddFieldWindow;
use App\ContractEngine\Components\CanvasEdits;
use App\ContractEngine\Components\ComponentCatalogue;
use App\ContractEngine\Components\ComponentLibrary;
use App\ContractEngine\Components\ContractBoards;
use App\ContractEngine\Components\ContractFieldChanges;
use App\ContractEngine\Components\DecorationPayerMove;
use App\ContractEngine\Components\FieldGroupControls;
use App\ContractEngine\Components\GoLiveChecklist;
use App\ContractEngine\Components\RequiredFieldGroups;
use App\ContractEngine\Components\RetiredCustomFields;
use App\ContractEngine\Components\StructureCode;
use App\ContractEngine\ContractParts;
use App\ContractEngine\ContractRulesRefused;
use App\ContractEngine\ContractVersions;
use App\ContractEngine\Guided\NotesStaffOnly;
use App\ContractEngine\SetupOverview;
use App\ContractEngine\Starts\ContractTemplates;
use App\Enums\ContractStatus;
use App\Exceptions\Refusal;
use App\Filament\Outcome;
use App\Filament\Staff\Pages\Concerns\EditsContractBoard;
use App\Filament\Staff\Pages\Concerns\EditsContractDetails;
use App\Filament\Staff\Pages\Concerns\ManagesContractAccounts;
use App\Filament\Staff\Pages\Concerns\PublishesContract;
use App\Filament\Staff\Pages\Concerns\ShowsPreviewAndGoLive;
use App\Models\Audit;
use App\Models\Contract;
use App\Models\LibraryBlock;
use App\Support\ContractContext;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View as ViewContract;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Lunar\Admin\Models\Staff;

/**
 * The contract page of the Contract builder (`/admin/contract-builder/{slug}`), in the owner-approved Strapi layout: the contract's
 * components in order, each with a drag handle, an edit pencil and a trash can, and one "+ Add a component". There is no data entry
 * here: the values come later, in the Fill step.
 *
 * Safety:
 * - The contract id is locked and the contract context is set on every request, before any record loads.
 *   A contract the person may not see is a 404.
 * - The browser sends ids (a card key, a field key or a derived `tmp:<n>` reference) and plain answers only. Every change
 *   is worked out here on a copy of the stored parts (CanvasEdits) and saved through ContractParts::saveMany(), which
 *   re-checks "Update contracts", the stale tokens, the rules and the answers between components under the contract lock.
 * - The screen keeps only the part tokens it loaded (locked). A part someone else changed is refused with a plain message.
 */
class ContractBlueprint extends Page
{
    use EditsContractBoard, ManagesContractAccounts {
        EditsContractBoard::enterContract insteadof ManagesContractAccounts;
        EditsContractBoard::staff insteadof ManagesContractAccounts;
    }
    use EditsContractDetails;
    use PublishesContract;
    use ShowsPreviewAndGoLive;

    public const DETAILS = 'details';

    public const PEOPLE = 'people';

    public const STRUCTURE = 'structure';

    public const PREVIEW = 'preview';

    /** Reached from the header's Go live button, not a tab of its own. */
    public const GOLIVE = 'golive';

    public const HISTORY = 'history';

    public const TABS = [self::DETAILS, self::PEOPLE, self::STRUCTURE, self::PREVIEW, self::GOLIVE, self::HISTORY];

    /** Which tab is open. Fixed when the page opens: a tab is a separate address. */
    #[Locked]
    public string $tab = self::DETAILS;

    /** The open Details step (a stage key, such as "client"). Fixed when the page opens: a step is a separate address. */
    public string $step = '';

    /** The account whose switches the People and sites tab shows (read inside this contract on every use). */
    public int $selected = 0;

    /**
     * "Save as template": a copy of this contract's setup (never its client) kept for starting new contracts. The service re-reads the
     * permission and that the person may see this contract.
     */
    public function saveTemplateAction(): Action
    {
        return Action::make('saveTemplate')
            ->label('Save as template')
            ->visible(fn (): bool => self::permits(ContractTemplates::MANAGE))
            ->authorize(fn (): bool => self::permits(ContractTemplates::MANAGE))
            ->modalHeading('Save as template')
            ->modalSubmitActionLabel('Save')
            ->fillForm(fn (): array => ['name' => $this->contract()->name])
            ->schema([TextInput::make('name')->label('Template name')->required()->maxLength(100)])
            ->action(function (array $data): void {
                $by = Filament::auth()->user();
                abort_unless($by instanceof Staff, 403);
                $this->enterContract();
                Outcome::run(fn () => app(ContractTemplates::class)->save($this->contract(), (string) $data['name'], $by), 'Template saved');
            });
    }

    /** Set by Go live when the publisher refuses: the "Actions required" panel is open. */
    public bool $requiredOpen = false;

    protected static ?string $slug = 'contracts/blueprint';

    protected static ?string $title = 'Contract builder';

    protected static bool $shouldRegisterNavigation = false;

    public static function getRoutePath(Panel $panel): string
    {
        return '/contract-builder/{contract}';
    }

    public static function getRelativeRouteName(Panel $panel): string
    {
        return 'contract-blueprint';
    }

    public static function canAccess(): bool
    {
        return PanelAccess::staffCan(ContractList::VIEW_PERMISSION);
    }

    /** Names and emails of people need the same permission as the People directory. */
    public static function canSeePeople(): bool
    {
        return PeopleDirectory::canAccess();
    }

    public static function permits(string $permission): bool
    {
        return PanelAccess::staffCan($permission);
    }

    /**
     * The builder's address for a contract. `?focus=<part>` is where the set-up and publish messages point a person to; the contract page shows every component.
     */
    public static function urlFor(string $slug, ?string $focus = null): string
    {
        return static::getUrl(['contract' => $slug, ...($focus === null ? [] : ['focus' => $focus])]);
    }

    public function getMaxContentWidth(): Width
    {
        return Width::Full;
    }

    public function mount(string $contract): void
    {
        $found = StaffContracts::findBySlug($contract);
        abort_if($found === null, 404);

        $this->contractId = $found->id;
        $this->enterContract();
        $tab = (string) request()->query('tab', self::DETAILS);

        $this->addRequiredFieldGroups();
        $this->loaded = $this->tokens();
        $this->tab = in_array($tab, self::TABS, true) && ($tab !== self::HISTORY || self::canSeeHistory()) && ($tab !== self::GOLIVE || ($this->contract()->status === ContractStatus::Draft && self::permits(ContractVersions::PUBLISH_PERMISSION))) ? $tab : self::DETAILS;
        $this->openPreviewAndGoLive();

        if ($this->tab === self::DETAILS) {
            $this->step = (string) ($this->currentDetailStep()['key'] ?? '');
            $this->fillDetails();
        }
    }

    /**
     * A contract made before some field groups became required gets them (the fields of the retired custom fields block move into field groups, RetiredCustomFields, and the decoration payer answer moves to Who pays, DecorationPayerMove) when a staff member who may edit it opens it (never for someone
     * who may only look). It goes through the engine's normal save, so it takes the contract lock, goes into the draft side only (a live
     * contract's published version never changes until someone publishes), is audited as this person and does nothing the second time.
     * A refusal (an archived contract, someone else saving at the same moment) leaves the page as it was.
     */
    private function addRequiredFieldGroups(): void
    {
        // A contract started blank is built by hand in Structure: nothing is added for it (requirement NEW-17).
        if (! config('ops.add_required_groups_on_open') || $this->contract()->started_blank || ! self::permits(ContractParts::UPDATE_PERMISSION) || $this->contract()->status === ContractStatus::Archived) {
            return;
        }

        foreach ([RequiredFieldGroups::class => 'ensure', RetiredCustomFields::class => 'move', DecorationPayerMove::class => 'move', NotesStaffOnly::class => 'move'] as $class => $method) {
            try {
                $class === RequiredFieldGroups::class ? app($class)->ensure($this->staff(), true) : app($class)->{$method}($this->staff());
            } catch (ContractRulesRefused|AuthorizationException|ValidationException $e) {
                // Nothing is changed and the page still opens; it is tried again the next time. The failure is logged so it is not invisible.
                report($e);
            }
        }

        try {
            $this->ensureProductsBlock();
        } catch (ContractRulesRefused|AuthorizationException|ValidationException $e) {
            report($e);
        }
    }

    public function hydrate(): void
    {
        $this->enterContract();
    }

    public function getTitle(): string
    {
        return $this->contract()->name;
    }

    /**
     * The top bar's breadcrumb: the last item is this page, unlinked.
     *
     * @return list<array{label: string, url: string|null}>
     */
    public static function crumbs(?string $slug): array
    {
        $found = StaffContracts::findBySlug($slug);

        return [['label' => 'Contracts', 'url' => ContractList::getUrl()], ['label' => $found instanceof Contract ? (string) $found->name : 'Contract', 'url' => null]];
    }

    public function getBreadcrumbs(): array
    {
        return [];
    }

    public function getHeading(): string
    {
        return '';
    }

    public function getHeader(): ?ViewContract
    {
        return null;
    }

    public static function canSeeHistory(): bool
    {
        return PanelAccess::staffCan(StaffActivityLog::PERMISSION);
    }

    /** The address of one tab of a contract. */
    public static function tabUrl(string $slug, string $tab): string
    {
        return static::getUrl(['contract' => $slug, 'tab' => $tab]);
    }

    /** Go live: nothing blocks, so the publish dialog opens (it rechecks); otherwise the real reasons are listed on the page. */
    public function goLive(): void
    {
        abort_unless(self::permits(ContractVersions::PUBLISH_PERMISSION), 403);
        $this->enterContract();
        abort_unless($this->contract()->status === ContractStatus::Draft, 403);
        $this->requiredOpen = $this->requiredActions() !== [];

        if (! $this->requiredOpen) {
            $this->mountAction('publish');
        }
    }

    /**
     * What stops this draft going live, as the publisher reports it: the rule parts that are not complete, then the other blockers.
     *
     * @return list<array{group: string, text: string, where: string, url: string|null, link: string}>
     */
    private function requiredActions(): array
    {
        $slug = (string) $this->contract()->slug;
        $urls = [
            'structure' => self::tabUrl($slug, self::STRUCTURE),
            'details' => self::tabUrl($slug, self::DETAILS),
            'people' => static::getUrl(['contract' => $slug, 'tab' => self::DETAILS, 'step' => 'access_ceiling']),
            'catalogue' => static::getUrl(['contract' => $slug, 'tab' => self::DETAILS, 'step' => 'products']),
        ];
        $labels = ['structure' => 'Open Structure', 'details' => 'Open Details', 'people' => 'Open Main admin', 'catalogue' => 'Open Products and prices'];

        return array_map(fn (array $item): array => ['group' => $item['group'], 'text' => $item['text'], 'where' => $item['where'], 'url' => $urls[$item['where']], 'link' => $labels[$item['where']]], GoLiveChecklist::grouped(app(GoLiveChecklist::class)->items()));
    }

    /**
     * The slim Setup guide line above the tabs on a draft: how many steps are done, and the first one still to do.
     *
     * @return array{done: int, total: int, next: array{label: string, url: string|null}|null}
     */
    private function setupBar(): array
    {
        $steps = $this->stepsView()['steps'];
        $next = collect($steps)->first(fn (array $step): bool => ! $step['done']);

        return ['done' => count(array_filter($steps, fn (array $step): bool => $step['done'])), 'total' => count($steps), 'next' => $next === null ? null : ['label' => $next['label'], 'url' => $next['url']]];
    }

    /**
     * The audit rows of this contract only (ActivityLog limits them to what the person may see, then this contract's id).
     *
     * @return list<array{when: string, who: string, what: string}>
     */
    private function history(): array
    {
        if (! self::canSeeHistory()) {
            return [];
        }

        return app(ActivityLog::class)->forStaff()->where('audits.contract_id', $this->contractId)->limit(50)->get()->map(fn (Audit $audit): array => [
            'when' => $audit->created_at->timezone('Australia/Sydney')->format('d/m/Y H:i'),
            'who' => ActivityLog::actorName($audit),
            'what' => ($fields = ContractFieldChanges::describe($audit)) !== [] ? implode('. ', $fields) : ActivityLog::eventLabel($audit).' · '.ActivityLog::recordLabel($audit),
        ])->all();
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            View::make('filament.staff.contract-builder.contract')->viewData(fn (): array => [
                'slug' => $this->contract()->slug,
                'tab' => $this->tab,
                'tabs' => $this->tabList(),
                'status' => $this->contract()->status,
                'setup' => $this->contract()->status === ContractStatus::Draft ? $this->setupBar() : null,
                'canGoLive' => self::permits(ContractVersions::PUBLISH_PERMISSION),
                'goLiveUrl' => self::tabUrl((string) $this->contract()->slug, self::GOLIVE),
                'required' => $this->requiredOpen ? $this->requiredActions() : [],
                'history' => $this->tab === self::HISTORY ? $this->history() : [],
                'board' => $board = $this->tab === self::STRUCTURE ? $this->board() : null,
                'afw' => $board === null ? null : AddFieldWindow::config($board, null),
                'fillUrls' => $this->tab === self::STRUCTURE ? $this->fillUrls() : [],
                'contractName' => $this->contract()->name,
                'canRename' => self::permits(ContractParts::UPDATE_PERMISSION),
                'canSaveTemplate' => self::permits(ContractTemplates::MANAGE),
                'related' => $this->contract()->status === ContractStatus::Draft ? [] : array_values(array_filter([
                    OrdersDesk::canAccess() ? ['label' => 'Orders', 'url' => OrdersDesk::getUrl(['contract' => $this->contract()->slug])] : null,
                    PeopleDirectory::canAccess() ? ['label' => 'People', 'url' => PeopleDirectory::getUrl(['contract' => $this->contract()->slug])] : null,
                ])),
                'componentNames' => array_values(app(ComponentLibrary::class)->names()),
                'stale' => self::STALE,
                'backUrl' => ContractList::getUrl(),
            ]),
            ...$this->tabBody(),
        ]);
    }

    /**
     * What sits under the tab bar for the two tabs that are filled in with Filament components (Structure and History draw their own).
     * It is as wide as the page frame.
     *
     * @return list<Group>
     */
    private function tabBody(): array
    {
        $frame = ['class' => 'cb-frame', 'style' => 'width:100%;max-width:1180px;margin:0 auto'];

        return match ($this->tab) {
            self::DETAILS => [Group::make([
                View::make('filament.staff.contract-builder.details-intro')->viewData(fn (): array => [
                    'live' => $this->contract()->status === ContractStatus::Live,
                    'own' => $this->ownGroups(),
                    'stillNeeded' => $this->stillNeeded(),
                    'readOnly' => ! self::permits(ContractParts::UPDATE_PERMISSION),
                    'structureUrl' => self::tabUrl($this->contract()->slug, self::STRUCTURE),
                    'empty' => $this->detailSteps() === [],
                ]),
                Group::make([
                    View::make('filament.staff.contract-builder.details-steps')->viewData(fn (): array => $this->stepsView()),
                    Group::make([
                        EmbeddedSchema::make('form'),
                        View::make('filament.staff.contract-builder.details-pager')->viewData(fn (): array => $this->stepsView() + ['canEdit' => self::permits(ContractParts::UPDATE_PERMISSION)]),
                    ])->extraAttributes(['class' => 'cbd-main']),
                ])->extraAttributes(['class' => 'cbd-wrap']),
            ])->extraAttributes($frame)],
            self::PEOPLE => [Group::make([
                View::make('filament.staff.hub.accounts')->viewData(fn (): array => $this->accountsView() + ['held' => app(SetupOverview::class)->read()['held']]),
            ])->extraAttributes($frame)],
            self::PREVIEW => [Group::make([View::make('filament.staff.contract-builder.preview')->viewData(fn (): array => $this->previewView())])->extraAttributes($frame)],
            self::GOLIVE => [Group::make([View::make('filament.staff.contract-builder.go-live')->viewData(fn (): array => $this->goLiveView())])->extraAttributes($frame)],
            default => [],
        };
    }

    /**
     * The Details step list and the Back and Next links. Every step, Main admin and Products and prices included, is finished inside its own step.
     *
     * @return array{steps: list<array{key: string, label: string, url: string|null, done: bool, reasons: list<string>}>, current: int}
     */
    private function stepsView(): array
    {
        $slug = (string) $this->contract()->slug;
        $steps = array_map(fn (array $step): array => [
            'key' => $step['key'], 'label' => $step['label'], 'done' => $step['done'], 'reasons' => self::firstReason($step['reasons']),
            'url' => static::getUrl(['contract' => $slug, 'tab' => self::DETAILS, 'step' => $step['key']]),
        ], $this->detailSteps());

        $current = array_search($this->step, array_column($steps, 'key'), true);

        return ['steps' => $steps, 'current' => $current === false ? 0 : $current];
    }

    /**
     * The one short reason the step list shows: the first thing missing, one sentence ("Not saved yet" stays in the yellow box).
     *
     * @param  list<array{group: string|null, text: string}>  $reasons
     * @return list<string>
     */
    private static function firstReason(array $reasons): array
    {
        $first = collect($reasons)->first(fn (array $reason): bool => $reason['text'] !== 'Not saved yet');

        return $first === null ? [] : [rtrim(explode('. ', $first['text'])[0], '.')];
    }

    /**
     * What the Go live check still misses in the open Details step, in plain words, such as "Client details: enter the client name".
     *
     * @return list<string>
     */
    private function stillNeeded(): array
    {
        $step = $this->currentDetailStep();

        if ($step === null) {
            return [];
        }

        $named = GoLiveChecklist::grouped(array_values(array_filter(array_map(fn (array $reason): array => ['group' => (string) $reason['group'], 'text' => lcfirst($reason['text'])], $step['reasons']), fn (array $reason): bool => $reason['group'] !== '')));

        return [...array_map(fn (array $reason): string => $reason['group'].': '.$reason['text'], $named), ...array_map(fn (array $reason): string => $reason['text'], array_filter($step['reasons'], fn (array $reason): bool => $reason['group'] === null))];
    }

    /**
     * For each field group on the Structure tab that has values, the address of its step on Details ("Fill in").
     *
     * @return array<string, string> component key => address
     */
    private function fillUrls(): array
    {
        $slug = (string) $this->contract()->slug;
        $urls = [];

        foreach ($this->board()['cards'] as $card) {
            // A card inside another is filled in on that card's step.
            $type = ComponentCatalogue::find(ComponentCatalogue::within($card['component']) ?? $card['component'])['block'] ?? null;
            $type === null || $urls[(string) $card['component']] = static::getUrl(['contract' => $slug, 'tab' => self::DETAILS, 'step' => $type]);
        }

        return $urls;
    }

    /** The address of the step after the open one, or null on the last. */
    protected function nextStepUrl(): ?string
    {
        $view = $this->stepsView();

        return $view['steps'][$view['current'] + 1]['url'] ?? null;
    }

    /** @return list<array{key: string, label: string, url: string}> */
    private function tabList(): array
    {
        $labels = [self::DETAILS => 'Details', self::PEOPLE => 'People and sites', self::STRUCTURE => 'Structure', self::PREVIEW => 'Preview', self::HISTORY => 'History'];
        $out = [];

        foreach ($labels as $key => $label) {
            $shown = match ($key) {
                self::HISTORY => self::canSeeHistory(),
                default => true,
            };

            $shown && $out[] = ['key' => $key, 'label' => $label, 'url' => self::tabUrl($this->contract()->slug, $key)];
        }

        return $out;
    }

    // ---- what the screen shows ----

    /**
     * Everything the page draws, from what is stored now. Cards for blocks saved before BP2 are derived here, never stored by a read.
     *
     * @return array<string, mixed>
     */
    public function board(): array
    {
        $board = app(ContractBoards::class)->board(self::permits(ContractParts::UPDATE_PERMISSION), app(ComponentLibrary::class)->all());

        $board = app(FieldGroupControls::class)->decorate($board, self::permits(FieldGroupControls::PERMISSION), $this->staff());
        $board['canLibrary'] = self::permits(ComponentLibrary::PERMISSION);
        $board['canControl'] = self::permits(FieldGroupControls::PERMISSION);

        return $board;
    }

    /**
     * Lock, Disable and Required on or off for one field group (plan piece 10). Opened from the Structure tab with `group` and `control`
     * (`lock`, `disable` or `required`) and `on`. It asks for a fresh one-time code; the service checks the permission, the lock and the code again.
     */
    public function controlGroupAction(): Action
    {
        return Action::make('controlGroup')
            ->label('Change field group')
            ->authorize(fn (): bool => self::permits(FieldGroupControls::PERMISSION))
            ->modalHeading(fn (array $arguments): string => match ($arguments['control'] ?? '') {
                'lock' => ($arguments['on'] ?? false) ? 'Lock this field group?' : 'Unlock this field group?',
                'disable' => ($arguments['on'] ?? false) ? 'Disable this field group?' : 'Enable this field group?',
                default => ($arguments['on'] ?? false) ? 'Make this field group required?' : 'Make this field group optional?',
            })
            ->modalDescription(fn (array $arguments): string => match ($arguments['control'] ?? '') {
                'lock' => ($arguments['on'] ?? false) ? 'Nobody else can change it until you unlock it.' : 'Other staff can change it again.',
                'disable' => ($arguments['on'] ?? false) ? 'It is shown as disabled. The contract keeps working as it is.' : 'It is shown as normal again.',
                default => ($arguments['on'] ?? false) ? 'The contract needs this field group again.' : 'The contract no longer needs this field group.',
            })
            ->modalSubmitActionLabel('Confirm')
            ->schema([Outcome::codeField(fn (): bool => true)])
            ->action(function (array $data, array $arguments): void {
                $this->enterContract();
                $group = (string) ($arguments['group'] ?? '');

                if (! Outcome::confirmCode(FieldGroupControls::STEP_UP, FieldGroupControls::target($this->contractId, $group), $data['code'] ?? null)) {
                    return;
                }

                $done = Outcome::run(fn () => app(FieldGroupControls::class)->set($this->staff(), $group, (string) ($arguments['control'] ?? ''), (bool) ($arguments['on'] ?? false)), 'Saved');
                $done && $this->dispatch('field-group-controls-changed');
            });
    }

    /**
     * Step 1 of Lock, Disable or Required: checks the one-time code for this group now. The change itself spends it (FieldGroupControls::set).
     *
     * @return array{ok: bool, message: string}
     */
    public function verifyControlCode(string $group, string $code): array
    {
        abort_unless(self::permits(FieldGroupControls::PERMISSION), 403);
        $this->enterContract();
        $this->skipRender();

        try {
            $ok = app(StepUp::class)->confirm(StaffRoles::GUARD, FieldGroupControls::STEP_UP, FieldGroupControls::target($this->contractId, $group), $code);
        } catch (ThrottleRequestsException) {
            return ['ok' => false, 'message' => 'Too many wrong codes. Wait a few minutes and try again.'];
        }

        return $ok ? ['ok' => true, 'message' => ''] : ['ok' => false, 'message' => StructureCode::WRONG];
    }

    /**
     * Step 2 of Lock, Disable or Required: the change, spending the code verifyControlCode granted.
     *
     * @return array{ok: bool, message: string, board: array<string, mixed>}
     */
    public function changeControl(string $group, string $control, bool $on): array
    {
        abort_unless(self::permits(FieldGroupControls::PERMISSION), 403);
        $this->enterContract();

        try {
            app(FieldGroupControls::class)->set($this->staff(), $group, $control, $on);
        } catch (Refusal|AuthorizationException $refused) {
            return $this->answer(false, $refused->getMessage());
        }

        return $this->answer(true, 'Saved');
    }

    // ---- changes: each one is worked out on a copy of the stored parts, then saved through saveMany ----

    /**
     * Adds a library component to the end of the contract. `c:<key>` is a ready-made component, `l:<slug>` one of the library's own.
     *
     * @return array{ok: bool, message: string, board: array<string, mixed>}
     */
    public function addComponent(string $ref, ?string $code = null): array
    {
        $this->requireUpdate();
        $this->enterContract();
        $before = array_column($this->board()['cards'], 'id');

        $answer = $this->change(function (CanvasEdits $edits) use ($ref): string {
            $library = app(ComponentLibrary::class);

            foreach ($library->all() as $entry) {
                if ($entry['ref'] === $ref && $entry['disabled']) {
                    throw new ContractRulesRefused('This field group is disabled, so it can’t be added to a contract.');
                }
            }

            if (str_starts_with($ref, 'c:')) {
                $key = substr($ref, 2);

                return $edits->addComponent($key, $library->extras($key), in_array($key, RequiredFieldGroups::keys(), true));
            }

            $block = str_starts_with($ref, 'l:') ? LibraryBlock::query()->where('slug', substr($ref, 2))->whereNull('component')->first() : null;

            if ($block === null) {
                throw new ContractRulesRefused('That component isn’t in the library.');
            }

            return $edits->addEntry(app(BlockLibrary::class)->entry($block));
        }, fn (string $name): string => "Added “{$name}” to this contract", $code !== self::PAID, $code);

        if ($answer['ok']) {
            str_starts_with($ref, 'c:') && app(FieldGroupControls::class)->clearRemoved(substr($ref, 2));
            $this->recordCreated($before, $answer['board']);
            $answer['board'] = $this->board();
        }

        return $answer;
    }

    /** Passed as the code when the caller has already spent this action's one-time code. */
    private const PAID = "\0paid";

    /**
     * Makes a new field group of the person's own and adds it to this contract. It is kept in the library too (every field group a contract
     * uses comes from the library). One one-time code covers the whole action. Needs "Update contracts" and the library permission; the
     * services check both again.
     *
     * @return array{ok: bool, message: string, board: array<string, mixed>, added?: string}
     */
    public function createGroup(string $name, ?string $code = null): array
    {
        $this->requireUpdate();
        $this->enterContract();
        $name = trim($name);

        try {
            app(ComponentLibrary::class)->assertCanCreate($name, $this->staff());
            app(StructureCode::class)->spend($this->contractId, $code);
            $block = app(ComponentLibrary::class)->create($name, $this->staff());
        } catch (Refusal|AuthorizationException $refused) {
            return $this->answer(false, $refused->getMessage());
        }

        $before = array_column($this->board()['cards'], 'id');
        $answer = $this->addComponent('l:'.$block->slug, self::PAID);
        $added = array_values(array_diff(array_column($answer['board']['cards'], 'id'), $before))[0] ?? null;

        return $added === null ? $answer : [...$answer, 'added' => $added];
    }

    /**
     * Notes who added each new field group and when. A failure never undoes the add: the page shows "Created with the contract" instead.
     *
     * @param  list<string>  $before
     * @param  array<string, mixed>  $board
     */
    private function recordCreated(array $before, array $board): void
    {
        try {
            foreach ($board['cards'] as $card) {
                if (! in_array($card['id'], $before, true) && $card['derived'] !== true) {
                    app(FieldGroupControls::class)->recordCreated($card['id'], $card['component'], $this->staff());
                }
            }
        } catch (Refusal|AuthorizationException $e) {
            report($e);
        }
    }

    /**
     * A locked field group refuses every change by anyone but the person who locked it.
     *
     * @return array{ok: bool, message: string, board: array<string, mixed>}|null the refusal, or null when the group may be changed
     */
    private function lockRefusal(string $card): ?array
    {
        $this->requireUpdate();
        $this->enterContract();

        try {
            app(FieldGroupControls::class)->assertEditable($card, $this->staff());
        } catch (Refusal $refused) {
            return $this->answer(false, $refused->getMessage());
        }

        return null;
    }

    /**
     * @return array{ok: bool, message: string, board: array<string, mixed>}
     */
    public function renameCard(string $card, string $name, ?string $code = null): array
    {
        return $this->lockRefusal($card) ?? $this->change(fn (CanvasEdits $edits): string => $edits->renameCard($card, $name), fn (string $name): string => "Renamed to “{$name}”", true, $code);
    }

    /**
     * Adds a field to a component (no field id), or changes one.
     *
     * @param  array<string, mixed>  $input  type, label, required, unique, private, settings, mode, choices, source
     * @return array{ok: bool, message: string, board: array<string, mixed>}
     */
    public function saveField(string $card, ?string $field, array $input, ?string $code = null): array
    {
        $new = $field === null || $field === '';

        return $this->lockRefusal($card) ?? $this->change(fn (CanvasEdits $edits): string => $edits->saveField($card, $field, $input), fn (string $label): string => $new ? "Added “{$label}”, for this contract only" : "Saved “{$label}”", true, $code);
    }

    /**
     * @return array{ok: bool, message: string, board: array<string, mixed>}
     */
    public function removeField(string $card, string $field, ?string $code = null): array
    {
        return $this->lockRefusal($card) ?? $this->change(fn (CanvasEdits $edits): string => $edits->removeField($card, $field), fn (string $label): string => "Removed “{$label}”", true, $code);
    }

    /**
     * @param  list<string>  $ids  every field of the component, in the new order
     * @return array{ok: bool, message: string, board: array<string, mixed>}
     */
    public function reorderFields(string $card, array $ids, ?string $code = null): array
    {
        return $this->lockRefusal($card) ?? $this->change(function (CanvasEdits $edits) use ($card, $ids): string {
            $edits->reorderFields($card, array_map('strval', $ids));

            return '';
        }, fn (): string => 'Saved', true, $code);
    }

    /**
     * @return array{ok: bool, message: string, board: array<string, mixed>}
     */
    public function removeCard(string $card, ?string $code = null): array
    {
        $component = null;

        foreach ($this->board()['cards'] as $each) {
            $each['id'] === $card && $component = $each['component'];
        }

        $answer = $this->lockRefusal($card) ?? $this->change(fn (CanvasEdits $edits): string => $edits->removeCard($card), fn (string $name): string => "Removed “{$name}” from this contract", true, $code);

        // A group the engine needs, taken off on purpose: opening the contract must not put it back. Go live names it as missing.
        if ($answer['ok'] && is_string($component) && in_array($component, RequiredFieldGroups::keys(), true)) {
            app(FieldGroupControls::class)->markRemoved($component);
        }

        return $answer;
    }

    /**
     * @param  list<string>  $ids  every component of the contract, in the new order
     * @return array{ok: bool, message: string, board: array<string, mixed>}
     */
    public function reorder(array $ids, ?string $code = null): array
    {
        return $this->change(function (CanvasEdits $edits) use ($ids): string {
            $edits->reorder(array_map('strval', $ids));

            return '';
        }, fn (): string => 'Saved', true, $code);
    }

    /**
     * Renames the contract (its address stays as it is).
     *
     * @return array{ok: bool, message: string, name: string}
     */
    public function renameContract(string $name): array
    {
        $this->requireUpdate();
        $this->enterContract();
        $name = trim((string) preg_replace('/\p{Cc}/u', '', $name));

        if ($name === '' || mb_strlen($name) > 100) {
            return ['ok' => false, 'message' => 'Give the contract a name of up to 100 characters.', 'name' => $this->contract()->name];
        }

        try {
            StaffContracts::query()->findOrFail($this->contractId);
            app(ContractContext::class)->set(app(ContractParts::class)->renameContract($this->contractId, $name, $this->staff()));
        } catch (Refusal|AuthorizationException $refused) {
            return ['ok' => false, 'message' => $refused->getMessage(), 'name' => $this->contract()->name];
        }

        return ['ok' => true, 'message' => 'Saved', 'name' => $name];
    }

    /**
     * Throws away what this screen holds and reads the contract again.
     *
     * @return array{ok: bool, message: string, board: array<string, mixed>}
     */
    public function reload(): array
    {
        $this->enterContract();
        $this->loaded = $this->tokens();

        return $this->answer(true, '');
    }

    // ---- helpers ----

    /**
     * @return array<string, mixed>
     */
    protected function answer(bool $ok, string $message): array
    {
        // The page holds the answer; it needs no new render.
        $this->skipRender();

        return ['ok' => $ok, 'message' => $message, 'board' => $this->board()];
    }

    protected function contract(): Contract
    {
        return app(ContractContext::class)->contract();
    }
}
