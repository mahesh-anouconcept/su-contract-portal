<?php

namespace App\Filament\Staff\Pages;

use App\Auth\PanelAccess;
use App\Auth\StaffContracts;
use App\ContractEngine\BlockLibrary;
use App\ContractEngine\Blocks\Block;
use App\ContractEngine\Blocks\BlockRegistry;
use App\ContractEngine\Blocks\BlueprintBlock;
use App\ContractEngine\Blocks\CustomFieldsBlock;
use App\ContractEngine\ContractParts;
use App\ContractEngine\ContractRulesRefused;
use App\Enums\ContractPartName;
use App\Enums\FieldFilledBy;
use App\Enums\FieldShowsOn;
use App\Exceptions\Refusal;
use App\Filament\Outcome;
use App\Models\Contract;
use App\Models\ContractPart;
use App\Models\LibraryBlock;
use App\Support\ContractContext;
use Closure;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Builder;
use Filament\Forms\Components\Builder\Block as BuilderBlock;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Components\ToggleButtons;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Flex;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View as ViewContract;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use LogicException;
use Lunar\Admin\Models\Staff;
use ReflectionFunction;
use ReflectionProperty;

/**
 * The Blueprint (`/admin/contracts/{slug}/blueprint`): the structure of one contract, in three columns.
 * The block library, the contract's blueprint grouped by the nine parts, and the editor for one block.
 *
 * Safety:
 * - The contract id is locked and the contract context is set on every request, before any record loads.
 *   A contract the person may not see is a 404.
 * - Nothing here is trusted from the browser. The screen keeps only the part tokens it loaded (locked)
 *   and which block is open; every change reads the stored part, changes it and saves it through
 *   ContractParts::save(blueprint: true), which re-checks "Update contracts", the stale token, the block
 *   rules and the relations under the contract lock.
 * - A ready-made block is saved only once its settings are valid (it is "not saved yet" until then).
 */
class ContractBlueprint extends Page
{
    public const STALE = 'Someone else changed this part. Reload to see their change.';

    #[Locked]
    public int $contractId = 0;

    /**
     * What each part held when this screen loaded it (ContractParts::token).
     *
     * @var array<string, string>
     */
    #[Locked]
    public array $loaded = [];

    /** The open block's part, and its key (null for a ready-made block that is not saved yet). */
    #[Locked]
    public ?string $selPart = null;

    #[Locked]
    public ?string $selKey = null;

    /** The type of the ready-made block that is not saved yet. */
    #[Locked]
    public ?string $selType = null;

    /** The reason the last change was not saved, shown in the header. */
    public string $notice = '';

    /** @var array<string, mixed>|null the editor's form state */
    public ?array $data = [];

    /** @var array<string, list<array{type: string, key: string, data: array<string, mixed>}>>|null */
    private ?array $stored = null;

    protected static string $layout = 'filament.staff.layouts.focus';

    protected static ?string $slug = 'contracts/blueprint';

    protected static ?string $title = 'Blueprint';

    protected static bool $shouldRegisterNavigation = false;

    public static function getRoutePath(Panel $panel): string
    {
        return '/contracts/{contract}/blueprint';
    }

    public static function getRelativeRouteName(Panel $panel): string
    {
        return 'contract-blueprint';
    }

    public static function canAccess(): bool
    {
        return PanelAccess::staffCan(ContractList::VIEW_PERMISSION);
    }

    public static function permits(string $permission): bool
    {
        return PanelAccess::staffCan($permission);
    }

    public function mount(string $contract): void
    {
        $found = StaffContracts::findBySlug($contract);
        abort_if($found === null, 404);

        $this->contractId = $found->id;
        $this->enterContract();
        $this->loaded = $this->tokens();
    }

    public function hydrate(): void
    {
        $this->enterContract();
    }

    public function getTitle(): string
    {
        return $this->contract()->name;
    }

    public function getBreadcrumbs(): array
    {
        return [ContractList::getUrl() => 'Contracts', $this->contract()->name];
    }

    public function getHeader(): ?ViewContract
    {
        $contract = $this->contract();

        return view('filament.staff.blueprint.topbar', [
            'contract' => $contract,
            'exitUrl' => ContractHub::canAccess() ? ContractHub::getUrl(['contract' => $contract->slug, 'tab' => 'blueprint']) : ContractList::getUrl(),
            'tile' => $contract->brand_primary ?? '#5b3cc4',
            'status' => ucfirst($contract->status->value),
            'notice' => $this->notice,
        ]);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Flex::make([
                View::make('filament.staff.blueprint.library')->viewData(fn (): array => $this->libraryView())->grow(false),
                Group::make([
                    View::make('filament.staff.blueprint.canvas')->viewData(fn (): array => $this->canvasView()),
                    View::make('filament.staff.blueprint.check')->viewData(fn (): array => ['check' => $this->check()]),
                ])->extraAttributes(['class' => 'min-w-0 bg-[#f6f6f9] px-5 pb-8 pt-5 dark:bg-transparent']),
                Group::make([
                    View::make('filament.staff.blueprint.editor-head')->viewData(fn (): array => $this->editorView()),
                    EmbeddedSchema::make('form'),
                    View::make('filament.staff.blueprint.editor-foot')->viewData(fn (): array => $this->editorView()),
                ])->extraAttributes(fn (): array => [
                    'class' => 'bg-white px-5 py-5 dark:bg-gray-900 lg:sticky lg:top-[60px] lg:h-[calc(100vh-60px)] lg:w-[380px] lg:self-start lg:overflow-y-auto lg:border-l lg:border-[#e6e6ee]',
                    'x-data' => '{}',
                    'data-open' => $this->selection() !== null && self::permits(ContractParts::UPDATE_PERMISSION) ? '1' : '0',
                    'x-on:focusout.debounce.500ms' => "\$el.dataset.open === '1' && \$wire.saveEditor()",
                    'x-on:change.debounce.500ms' => "\$el.dataset.open === '1' && \$wire.saveEditor()",
                ])->grow(false),
            ])->from('lg'),
        ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->disabled(fn (): bool => ! self::permits(ContractParts::UPDATE_PERMISSION))
            ->components($this->editorComponents());
    }

    // ---- what the screen shows ----

    /** @return array<string, mixed> */
    private function libraryView(): array
    {
        $registry = app(BlockRegistry::class);
        $ready = [];

        foreach (ContractPartName::cases() as $part) {
            foreach ($registry->pickerFor($part) as $block) {
                if (! $block instanceof CustomFieldsBlock) {
                    $ready[] = ['icon' => self::iconOfReady($block->type()), 'part' => $part->value, 'partLabel' => $part->label(), 'type' => $block->type(), 'label' => $block->label(), 'description' => $block->description()];
                }
            }
        }

        $yours = LibraryBlock::query()->whereNull('retired_at')->with('versions')->orderBy('name')->get()->map(fn (LibraryBlock $block): array => [
            'id' => $block->id,
            'icon' => self::iconOfCustom($block->icon),
            'name' => $block->name,
            'fields' => implode(', ', array_column($block->versions->last()->fields ?? [], 'label')),
        ])->all();

        return ['ready' => $ready, 'yours' => $yours, 'canEdit' => self::permits(ContractParts::UPDATE_PERMISSION)];
    }

    /** @return array<string, mixed> */
    private function canvasView(): array
    {
        $registry = app(BlockRegistry::class);
        $all = $this->blocks();
        $names = [];

        foreach ($all as $blocks) {
            foreach ($blocks as $block) {
                $names[$block['key']] = $block;
            }
        }

        $open = $this->selKey === null ? null : ($names[$this->selKey] ?? null);
        $lit = [];

        if ($open !== null) {
            foreach ($names as $key => $block) {
                foreach ($this->relationsOf($block) as $relation) {
                    if ($key === $this->selKey) {
                        $lit[$relation['relation']['block']] = true;
                    } elseif ($relation['relation']['block'] === $this->selKey) {
                        $lit[$key] = true;
                    }
                }
            }
        }

        $parts = [];

        foreach (ContractPartName::cases() as $part) {
            $cards = [];

            foreach ($all[$part->value] ?? [] as $block) {
                $isBlueprint = $block['type'] === BlueprintBlock::TYPE;
                $definition = $registry->forPart($part)[$block['type']] ?? null;
                $cards[] = [
                    'key' => $block['key'],
                    'name' => $isBlueprint ? (string) $block['data']['name'] : (string) $definition?->label(),
                    'icon' => $isBlueprint ? self::iconOfCustom((string) $block['data']['icon']) : self::iconOfReady($block['type']),
                    'part' => $part->label(),
                    'selected' => $this->selKey === $block['key'],
                    'lit' => isset($lit[$block['key']]),
                    'pending' => false,
                    'chips' => array_map(function (array $relation) use ($names): array {
                        $target = $names[$relation['relation']['block']] ?? null;
                        $field = array_column($target['data']['fields'] ?? [], 'label', 'key')[$relation['relation']['field']] ?? '?';

                        return ['target' => $relation['relation']['block'], 'text' => 'uses '.($target['data']['name'] ?? '?').' › '.$field];
                    }, $this->relationsOf($block)),
                ];
            }

            if ($this->selPart === $part->value && $this->selKey === null && $this->selType !== null) {
                $cards[] = ['key' => '', 'name' => $this->selType === BlueprintBlock::TYPE ? (string) ($this->data['name'] ?? 'New block') : (string) ($registry->forPart($part)[$this->selType] ?? null)?->label(), 'icon' => $this->selType === BlueprintBlock::TYPE ? self::iconOfCustom((string) ($this->data['icon'] ?? 'tag')) : self::iconOfReady((string) $this->selType), 'selected' => true, 'lit' => false, 'pending' => true, 'chips' => []];
            }

            $parts[] = ['part' => $part->value, 'label' => $part->label(), 'description' => $part->description(), 'cards' => $cards];
        }

        $library = $this->libraryView();

        return ['parts' => $parts, 'canEdit' => $library['canEdit'], 'ready' => $library['ready'], 'yours' => $library['yours']];
    }

    /**
     * What the Blueprint still needs before the contract can go live (the same list publishing uses).
     *
     * @return list<array{part: string, reasons: list<string>}>
     */
    private function check(): array
    {
        $registry = app(BlockRegistry::class);
        $check = [];

        foreach (ContractPartName::cases() as $part) {
            $reasons = $registry->missing($part, $this->blocks()[$part->value] ?? []);

            if ($reasons !== []) {
                $check[] = ['part' => $part->label(), 'reasons' => $reasons];
            }
        }

        return $check;
    }

    /** @return array<string, mixed> */
    private function editorView(): array
    {
        $selection = $this->selection();

        return [
            'open' => $selection !== null,
            'notice' => $this->notice,
            'name' => $selection === null ? '' : ($selection['definition'] instanceof BlueprintBlock ? (string) ($selection['stored']['data']['name'] ?? 'New block') : $selection['definition']->label()),
            'description' => $selection === null || $selection['definition'] instanceof BlueprintBlock ? '' : $selection['definition']->description(),
            'ready' => $selection !== null && ! $selection['definition'] instanceof BlueprintBlock,
            'pending' => $selection !== null && $selection['stored'] === null,
            'canEdit' => self::permits(ContractParts::UPDATE_PERMISSION),
            'canKeep' => self::permits(BlockLibrary::PERMISSION) && $selection !== null && $selection['stored'] !== null && $selection['definition'] instanceof BlueprintBlock,
        ];
    }

    // ---- the open block and its editor ----

    /** @return array{definition: Block, stored: array{type: string, key: string, data: array<string, mixed>}|null}|null */
    private function selection(): ?array
    {
        $part = ContractPartName::tryFrom((string) $this->selPart);

        if ($part === null) {
            return null;
        }

        $definitions = app(BlockRegistry::class)->forPart($part);

        if ($this->selKey === null) {
            $definition = $this->selType === null ? null : ($definitions[$this->selType] ?? null);

            return $definition === null ? null : ['definition' => $definition, 'stored' => null];
        }

        foreach ($this->blocks()[$part->value] ?? [] as $block) {
            if ($block['key'] === $this->selKey) {
                return ['definition' => $definitions[$block['type']], 'stored' => $block];
            }
        }

        return null;
    }

    /** @return list<Component> */
    private function editorComponents(): array
    {
        $selection = $this->selection();

        if ($selection === null) {
            return [];
        }

        if (! $selection['definition'] instanceof BlueprintBlock) {
            return [Group::make(self::hinted($selection['definition']->fields()))->statePath('settings')];
        }

        return [
            TextInput::make('name')->label('Name')->required()->maxLength(Block::MAX_TEXT)
                ->extraInputAttributes($selection['stored'] === null ? ['x-init' => '$nextTick(() => { $el.focus(); $el.select() })'] : []),
            Select::make('icon')->label('Icon')->options(array_combine(BlueprintBlock::ICONS, array_map('ucfirst', BlueprintBlock::ICONS)))->required(),
            Builder::make('fields')
                ->label('Fields')
                ->hintIcon('heroicon-m-information-circle', tooltip: 'These become the questions asked in step 2, Fill.')
                ->blocks($this->fieldBlocks())
                ->blockPreviews()
                ->blockPickerColumns(2)
                ->blockNumbers(false)
                ->cloneable(false)
                ->reorderableWithButtons()
                ->reorderableWithDragAndDrop(false)
                ->maxItems(BlockRegistry::MAX_FIELDS_PER_PART)
                ->partiallyRenderAfterActionsCalled(false)
                ->addActionLabel('+ Add another field')
                ->extraAttributes(['class' => '[&_.fi-fo-builder-item-content]:hidden'])
                ->addAction(fn (Action $action): Action => $action->modalHeading(fn (array $arguments): string => 'Add '.(['text' => 'a text', 'choice' => 'a pick list', 'number' => 'a number', 'money' => 'a money', 'date' => 'a date', 'yes_no' => 'a yes or no', 'relation' => 'a relation'][$arguments['block'] ?? ''] ?? 'a').' field'))
                ->editAction(fn (Action $action): Action => $action->modalHeading(fn (array $arguments, Builder $component): string => 'Edit '.(string) (($component->getRawState()[$arguments['item'] ?? '']['data']['label'] ?? null) ?: 'field')))
                ->afterStateUpdated(fn () => $this->saveEditor())
                ->deleteAction(fn (Action $action): Action => $action->requiresConfirmation()->modalHeading('Remove this field?')->modalDescription('Anything that links to it must be changed first.')),
        ];
    }

    /** @return list<BuilderBlock> one per field type: the add action picks the type, then shows its settings */
    private function fieldBlocks(): array
    {
        $common = fn (): array => [
            Hidden::make('key'),
            TextInput::make('label')->label('Name')->required()->maxLength(Block::MAX_TEXT),
            Toggle::make('required')->label('Required'),
        ];
        $fill = fn (): array => [
            Select::make('filled_by')->label('Who fills it in')->options(FieldFilledBy::options())->default(FieldFilledBy::Orderer->value)->required(),
            CheckboxList::make('shows_on')->label('Where it shows')->options(FieldShowsOn::options())->default([FieldShowsOn::OrderForm->value])->columns(3),
        ];
        $field = fn (string $type, string $typeLabel, string $icon, array $schema): BuilderBlock => BuilderBlock::make($type)->icon($icon)
            ->label(fn (?array $state): string|HtmlString => $state === null ? $typeLabel : self::fieldRow($typeLabel, $state))
            ->preview('filament.staff.blueprint.field-preview')->schema($schema);

        $blocks = [
            $field('text', 'Text', 'heroicon-m-pencil', [...$common(), ...$fill()]),
            $field('choice', 'Pick list', 'heroicon-m-list-bullet', [
                ...$common(),
                TagsInput::make('choices')->label('Options')->required()->placeholder('Type one and press Enter')->hintIcon('heroicon-m-information-circle', tooltip: 'Up to '.BlueprintBlock::MAX_CHOICES.' options. Values can be added in Fill too.'),
                ...$fill(),
            ]),
            $field('number', 'Number', 'heroicon-m-hashtag', [...$common(), ...$fill()]),
            $field('money', 'Money', 'heroicon-m-currency-dollar', [...$common(), ...$fill()]),
            $field('date', 'Date', 'heroicon-m-calendar-days', [...$common(), ...$fill()]),
            $field('yes_no', 'Yes or no', 'heroicon-m-check-circle', [...$common(), ...$fill()]),
        ];

        // A relation needs another block with a field to link to. Never offered with nothing to pick (a field already linked keeps its type).
        if ($this->relationTargets() !== [] || $this->hasRelationField()) {
            $blocks[] = $field('relation', 'Relation', 'heroicon-m-link', [
                Hidden::make('key'),
                TextInput::make('label')->label('Name')->required()->maxLength(Block::MAX_TEXT),
                ToggleButtons::make('kind')->label('How many')->options(['one' => '1 → 1', 'many' => '1 → ∞', 'many_to_many' => '∞ ↔ ∞'])->default('one')->inline()->required()
                    ->hintIcon('heroicon-m-information-circle', tooltip: 'One to one: a value picks one value from the other block. One to many: it picks several. Many to many: the same in this version.'),
                Select::make('block')->label('Links to block')->options(fn (): array => $this->relationTargets())->required()->live(),
                Select::make('field')->label('Field')->options(fn (Get $get): array => $this->relationFields((string) $get('block')))->required(),
                Toggle::make('required')->label('Required'),
            ]);
        }

        return $blocks;
    }

    private function hasRelationField(): bool
    {
        return collect((array) ($this->data['fields'] ?? []))->contains(fn (mixed $item): bool => ($item['type'] ?? null) === 'relation');
    }

    /**
     * One field as one row in its box: name, type and detail. Everything is escaped.
     *
     * @param  array<string, mixed>  $state
     */
    private static function fieldRow(string $type, array $state): HtmlString
    {
        $detail = array_filter([
            ! empty($state['required']) ? 'Required' : null,
            ! empty($state['choices']) ? count((array) $state['choices']).' '.(count((array) $state['choices']) === 1 ? 'option' : 'options') : null,
            ['one' => '1 → 1', 'many' => '1 → ∞', 'many_to_many' => '∞ ↔ ∞'][$state['kind'] ?? ''] ?? null,
        ]);
        $name = filled($state['label'] ?? null) ? (string) $state['label'] : 'Unnamed field';

        return new HtmlString('<span class="flex min-w-0 flex-wrap items-center gap-x-1.5 whitespace-normal text-[13px]"><span class="font-semibold">'.e($name).'</span><span class="text-[#6b6b80]">· '.e($type).'</span>'
            .($detail === [] ? '' : '<span class="text-[#6b6b80]">· '.e(implode(' · ', $detail)).'</span>').'</span>');
    }

    /**
     * The other blueprint blocks of this contract a relation may link to.
     *
     * @return array<string, string>
     */
    private function relationTargets(): array
    {
        $targets = [];

        foreach ($this->blocks() as $blocks) {
            foreach ($blocks as $block) {
                if ($block['type'] === BlueprintBlock::TYPE && $block['key'] !== $this->selKey && array_filter($block['data']['fields'], fn (array $field): bool => $field['type'] !== BlueprintBlock::RELATION) !== []) {
                    $targets[$block['key']] = (string) $block['data']['name'];
                }
            }
        }

        return $targets;
    }

    /** @return array<string, string> */
    private function relationFields(string $block): array
    {
        foreach ($this->blocks() as $blocks) {
            foreach ($blocks as $found) {
                if ($found['type'] === BlueprintBlock::TYPE && $found['key'] === $block && $found['key'] !== $this->selKey) {
                    return array_column(array_filter($found['data']['fields'], fn (array $field): bool => $field['type'] !== BlueprintBlock::RELATION), 'label', 'key');
                }
            }
        }

        return [];
    }

    /**
     * A stored blueprint block as the editor's form state: each field is a Builder item of its type.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function stateOf(array $data): array
    {
        $items = [];

        foreach ($data['fields'] as $field) {
            $type = $field['type'] === 'number' && ($field['unit'] ?? null) === BlueprintBlock::MONEY_UNIT ? 'money' : $field['type'];
            $values = ['key' => $field['key'], 'label' => $field['label'], 'required' => (bool) $field['required']];
            $values += $type === 'relation'
                ? ['kind' => $field['relation']['kind'], 'block' => $field['relation']['block'], 'field' => $field['relation']['field']]
                : ['filled_by' => $field['filled_by'], 'shows_on' => $field['shows_on'], 'choices' => $field['choices']];
            $items[(string) Str::uuid()] = ['type' => $type, 'data' => $values];
        }

        return ['name' => $data['name'], 'icon' => $data['icon'], 'fields' => $items];
    }

    /**
     * The editor's form state as the blueprint block's data. Only the block's own rules decide what is kept.
     *
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $previous
     * @return array<string, mixed>
     */
    private static function dataOf(array $state, array $previous): array
    {
        $fields = [];

        foreach ((array) ($state['fields'] ?? []) as $item) {
            $item = (array) $item;
            $values = (array) ($item['data'] ?? []);
            $type = (string) ($item['type'] ?? '');
            $field = ['key' => $values['key'] ?? null, 'label' => $values['label'] ?? '', 'required' => (bool) ($values['required'] ?? false)];

            if ($type === 'relation') {
                $field += ['type' => 'relation', 'relation' => ['block' => $values['block'] ?? '', 'field' => $values['field'] ?? '', 'kind' => $values['kind'] ?? '']];
            } else {
                $field += ['type' => $type === 'money' ? 'number' : $type, 'filled_by' => $values['filled_by'] ?? null, 'shows_on' => array_values((array) ($values['shows_on'] ?? [])), 'choices' => array_values((array) ($values['choices'] ?? []))];

                if ($type === 'money') {
                    $field['unit'] = BlueprintBlock::MONEY_UNIT;
                }
            }

            $fields[] = $field;
        }

        return [...array_intersect_key($previous, ['source' => true]), 'name' => (string) ($state['name'] ?? ''), 'icon' => (string) ($state['icon'] ?? ''), 'fields' => $fields];
    }

    private const READY_ICONS = [
        'client_details' => 'building-office', 'contract_dates' => 'calendar-days', 'help_contact' => 'lifebuoy', 'staff_details' => 'users',
        'branches' => 'building-storefront', 'structure_limits' => 'squares-2x2', 'access_ceiling' => 'lock-closed', 'products' => 'cube',
        'decoration' => 'paint-brush', 'who_can_order' => 'user-group', 'allowance' => 'ticket', 'approval' => 'check-badge',
        'who_pays' => 'credit-card', 'delivery' => 'truck', 'freight' => 'archive-box', 'returns' => 'arrow-uturn-left', 'invoice_schedule' => 'receipt-percent',
    ];

    private const CUSTOM_ICONS = [
        'tag' => 'tag', 'cube' => 'cube', 'user' => 'user', 'users' => 'users', 'building' => 'building-office', 'truck' => 'truck',
        'receipt' => 'receipt-percent', 'shield' => 'shield-check', 'star' => 'star', 'document' => 'document-text',
    ];

    private static function iconOfReady(string $type): string
    {
        return 'heroicon-m-'.(self::READY_ICONS[$type] ?? 'squares-2x2');
    }

    private static function iconOfCustom(string $icon): string
    {
        return 'heroicon-m-'.(self::CUSTOM_ICONS[$icon] ?? 'squares-2x2');
    }

    /**
     * Shows a field's helper text as an ⓘ hint on its label instead (help only behind ⓘ). Only this page does it:
     * the components are built here, so the old builder and the blocks' own forms are not changed.
     *
     * @param  array<mixed>  $components
     * @return array<mixed>
     */
    private static function hinted(array $components): array
    {
        foreach ($components as $component) {
            if (! $component instanceof Component) {
                continue;
            }

            if (method_exists($component, 'helperText') && method_exists($component, 'hintIcon')) {
                $schema = (new ReflectionProperty($component, 'helperTextSchema'))->getValue($component);
                $text = $schema instanceof Closure ? (new ReflectionFunction($schema))->getStaticVariables()['text'] ?? null : null;

                if ($text !== null) {
                    $component->helperText(null)->hintIcon('heroicon-m-information-circle', fn (): string => (string) $component->evaluate($text));
                }
            }

            $children = $component->getDefaultChildComponents();

            if (is_array($children)) {
                self::hinted($children);
            }
        }

        return $components;
    }

    // ---- changes: each one reads the stored part, changes it, and saves it through ContractParts ----

    /** Opens a block of the blueprint in the editor. */
    public function select(string $part, string $key): void
    {
        $this->enterContract();
        $name = ContractPartName::tryFrom($part) ?? abort(404);
        abort_unless(collect($this->blocks()[$name->value] ?? [])->contains('key', $key), 404);

        $this->selPart = $name->value;
        $this->selKey = $key;
        $this->selType = null;
        $this->openEditor();
    }

    public function closeEditor(): void
    {
        $this->selPart = $this->selKey = $this->selType = null;
        $this->notice = '';
        $this->openEditor();
    }

    /** Throws away what this screen shows and reads every part again. */
    public function reload(): void
    {
        $this->enterContract();
        $this->stored = null;
        $this->loaded = $this->tokens();
        $this->notice = '';
        $this->openEditor();
    }

    /**
     * Adds a block to a part: `ready:<type>`, `library:<id>` or `new` (an empty block of your own).
     * A ready-made block opens "not saved yet" and is saved once its settings are valid.
     */
    public function addBlock(string $part, string $source): void
    {
        $this->requireUpdate();
        $this->enterContract();
        $name = ContractPartName::tryFrom($part) ?? abort(404);
        $registry = app(BlockRegistry::class);

        if (str_starts_with($source, 'ready:')) {
            $type = substr($source, 6);
            $definition = $registry->pickerFor($name)[$type] ?? abort(404);

            if ($definition instanceof CustomFieldsBlock || ($definition->singleton() && collect($this->blocks()[$name->value] ?? [])->contains('type', $type))) {
                $this->notice = "“{$definition->label()}” is already in {$name->label()}.";

                return;
            }

            $this->notice = '';
            $this->selPart = $name->value;
            $this->selKey = null;
            $this->selType = $type;
            $this->openEditor();

            return;
        }

        if (str_starts_with($source, 'library:')) {
            $library = LibraryBlock::query()->findOrFail((int) substr($source, 8));
            $by = $this->staff();

            if ($this->attempt($name, fn () => app(BlockLibrary::class)->addToPart($library, $name, $by, $this->loaded[$name->value] ?? ''))) {
                $this->openLast($name);
            }

            return;
        }

        abort_unless($source === 'new', 404);

        // An empty block is incomplete, so it is only an unsaved card until it has a name and a field.
        $this->notice = '';
        $this->selPart = $name->value;
        $this->selKey = null;
        $this->selType = BlueprintBlock::TYPE;
        $this->openEditor();
    }

    /** Saves the open block: on blur and after each field is added, moved or removed. */
    public function saveEditor(): void
    {
        $this->requireUpdate();
        $this->enterContract();
        $selection = $this->selection();

        if ($selection === null) {
            return;
        }

        $name = ContractPartName::from((string) $this->selPart);

        try {
            $state = $this->formSchema()->getState();
        } catch (ValidationException $invalid) {
            $this->notice = 'Not saved: '.(string) collect($invalid->errors())->flatten()->first();

            return;
        }

        $definition = $selection['definition'];

        if ($selection['stored'] === null && $definition instanceof BlueprintBlock && (trim((string) ($state['name'] ?? '')) === '' || (array) ($state['fields'] ?? []) === [])) {
            $this->notice = 'Not saved: give the block a name and add at least one field.';

            return;
        }

        $data = $definition instanceof BlueprintBlock ? self::dataOf($state, $selection['stored']['data'] ?? []) : self::relist((array) ($state['settings'] ?? []));
        $key = $selection['stored']['key'] ?? null;

        // Nothing changed (a blur after a refused change, for example): keep the notice, save nothing.
        if ($definition instanceof BlueprintBlock && $selection['stored'] !== null && $data == self::dataOf(self::stateOf($selection['stored']['data']), $selection['stored']['data'])) {
            return;
        }

        $entry = ['type' => $definition->type(), 'key' => $key, 'data' => $data];

        $saved = $this->write($name, fn (array $blocks): array => $key === null
            ? [...$blocks, $entry]
            : array_map(fn (array $block): array => $block['key'] === $key ? $entry : $block, $blocks));

        if ($saved && $key === null) {
            $this->openLast($name);
        } elseif ($key !== null) {
            // Saved, or refused: the editor shows what is stored, so a refused removal brings the field back.
            $this->openEditor();
        }
    }

    /** Takes the open block out of this contract (a block that is not saved yet is just dropped). */
    public function removeBlock(): void
    {
        $this->requireUpdate();
        $this->enterContract();
        $selection = $this->selection() ?? abort(404);
        $name = ContractPartName::from((string) $this->selPart);
        $key = $selection['stored']['key'] ?? null;

        if ($key === null || $this->write($name, fn (array $blocks): array => array_values(array_filter($blocks, fn (array $block): bool => $block['key'] !== $key)))) {
            $this->closeEditor();
        }
    }

    /** Moves a block up (-1) or down (+1) inside its part. */
    public function moveBlock(string $part, string $key, int $step): void
    {
        $this->requireUpdate();
        $this->enterContract();
        $name = ContractPartName::tryFrom($part) ?? abort(404);
        $this->write($name, function (array $blocks) use ($key, $step): array {
            $from = array_search($key, array_column($blocks, 'key'), true);
            abort_if($from === false, 404);

            return self::moved($blocks, (int) $from, (int) $from + ($step < 0 ? -1 : 1));
        });
    }

    /** Drops a block at a position of its own part (drag and drop). */
    public function dropBlock(string $part, string $key, int $position): void
    {
        $this->requireUpdate();
        $this->enterContract();
        $name = ContractPartName::tryFrom($part) ?? abort(404);
        $this->write($name, function (array $blocks) use ($key, $position): array {
            $from = array_search($key, array_column($blocks, 'key'), true);
            abort_if($from === false, 404);

            return self::moved($blocks, (int) $from, $position);
        });
    }

    /**
     * @param  list<array{type: string, key: string, data: array<string, mixed>}>  $blocks
     * @return list<array{type: string, key: string, data: array<string, mixed>}>
     */
    private static function moved(array $blocks, int $from, int $to): array
    {
        $to = max(0, min(count($blocks) - 1, $to));
        [$block] = array_splice($blocks, $from, 1);
        array_splice($blocks, $to, 0, [$block]);

        return $blocks;
    }

    /** "Keep in my library": needs Manage:BlockLibrary (hidden without it, and refused by the server). */
    public function keepAction(): Action
    {
        return Action::make('keep')
            ->label('Keep in my library')
            ->icon('heroicon-m-bookmark')
            ->color('gray')
            ->visible(fn (): bool => self::permits(BlockLibrary::PERMISSION) && ($this->selection()['stored'] ?? null) !== null)
            ->authorize(fn (): bool => self::permits(BlockLibrary::PERMISSION))
            ->modalDescription('The library is shared by every contract, so pick-list options and links are not kept. Do not put the client’s name in the block or field names.')
            ->requiresConfirmation()
            ->action(function (): void {
                $selection = $this->selection();
                $by = $this->staff();

                if ($selection === null || $selection['stored'] === null || ! $selection['definition'] instanceof BlueprintBlock) {
                    return;
                }

                Outcome::run(fn () => app(BlockLibrary::class)->saveBack(ContractPartName::from((string) $this->selPart), $selection['stored']['key'], $by), 'Kept in your library');
            });
    }

    // ---- helpers ----

    /**
     * Saves one part with the change, through the only save path. The screen's token decides, so a part
     * someone else changed is refused with the "Reload" message.
     *
     * @param  callable(list<array{type: string, key: string, data: array<string, mixed>}>): array<int, mixed>  $change
     */
    private function write(ContractPartName $name, callable $change): bool
    {
        $by = $this->staff();

        return $this->attempt($name, function () use ($name, $change, $by): ContractPart {
            if (! hash_equals(app(ContractParts::class)->token($name), $this->loaded[$name->value] ?? '')) {
                throw new ContractRulesRefused(self::STALE);
            }

            return app(ContractParts::class)->save($name, $change($this->blocks()[$name->value] ?? []), $by, $this->loaded[$name->value], blueprint: true);
        });
    }

    private function attempt(ContractPartName $name, Closure $save): bool
    {
        try {
            $save();
        } catch (ValidationException $invalid) {
            $this->notice = 'Not saved: '.(string) collect($invalid->errors())->flatten()->first();

            return false;
        } catch (Refusal|AuthorizationException $refused) {
            $this->notice = str_starts_with($refused->getMessage(), 'Someone else changed') ? self::STALE : 'Not saved: '.$refused->getMessage();
            Notification::make()->danger()->title('Not saved')->body($this->notice === self::STALE ? self::STALE : $refused->getMessage())->persistent()->send();

            return false;
        }

        $this->stored = null;
        $this->loaded[$name->value] = app(ContractParts::class)->token($name);
        $this->notice = '';

        return true;
    }

    private function openLast(ContractPartName $name): void
    {
        $last = collect($this->blocks()[$name->value] ?? [])->last();
        $this->selPart = $name->value;
        $this->selKey = $last['key'] ?? null;
        $this->selType = null;
        $this->openEditor();
    }

    /** "New block", then "New block 2", "New block 3"… the first name no block of this contract has. */
    private function freshName(): string
    {
        $taken = [];

        foreach ($this->blocks() as $blocks) {
            foreach ($blocks as $block) {
                if ($block['type'] === BlueprintBlock::TYPE) {
                    $taken[mb_strtolower((string) $block['data']['name'])] = true;
                }
            }
        }

        for ($number = 1; ; $number++) {
            $name = $number === 1 ? 'New block' : "New block {$number}";

            if (! isset($taken[mb_strtolower($name)])) {
                return $name;
            }
        }
    }

    /** Fills the editor from the open block. The editor's form is built again for the open block. */
    private function openEditor(): void
    {
        $this->cacheSchema('form', null);
        $selection = $this->selection();
        $this->formSchema()->fill($selection === null ? [] : ($selection['definition'] instanceof BlueprintBlock ? self::stateOf($selection['stored']['data'] ?? ['name' => $this->freshName(), 'icon' => 'tag', 'fields' => []]) : ['settings' => $selection['stored']['data'] ?? []]));
    }

    /**
     * The stored blocks of every part of this contract.
     *
     * @return array<string, list<array{type: string, key: string, data: array<string, mixed>}>>
     */
    private function blocks(): array
    {
        return $this->stored ??= array_map(fn (ContractPart $part): array => $part->blocks, app(ContractParts::class)->all());
    }

    /**
     * @param  array{type: string, key: string, data: array<string, mixed>}  $block
     * @return list<array<string, mixed>>
     */
    private function relationsOf(array $block): array
    {
        return $block['type'] === BlueprintBlock::TYPE ? array_values(array_filter($block['data']['fields'], fn (array $field): bool => ($field['relation'] ?? null) !== null)) : [];
    }

    /** @return array<string, string> */
    private function tokens(): array
    {
        $parts = app(ContractParts::class);

        return array_combine(ContractPartName::values(), array_map(fn (ContractPartName $name): string => $parts->token($name), ContractPartName::cases()));
    }

    private function requireUpdate(): void
    {
        abort_unless(self::permits(ContractParts::UPDATE_PERMISSION), 403);
    }

    private function staff(): Staff
    {
        $by = Filament::auth()->user();
        abort_unless($by instanceof Staff, 403);

        return $by;
    }

    private function contract(): Contract
    {
        return app(ContractContext::class)->contract();
    }

    private function enterContract(): void
    {
        // Checked on every request: a contract the person may no longer see is a 404.
        $contract = StaffContracts::query()->findOrFail($this->contractId);
        app(ContractContext::class)->set($contract);
    }

    private function formSchema(): Schema
    {
        return $this->getSchema('form') ?? throw new LogicException('The Blueprint form is missing.');
    }

    /**
     * The form gives each repeater row an id as its key; stored rows are plain lists.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function relist(array $data): array
    {
        return array_map(fn (mixed $value): mixed => is_array($value) && ! array_is_list($value) && array_filter($value, 'is_array') === $value ? array_values($value) : $value, $data);
    }
}
