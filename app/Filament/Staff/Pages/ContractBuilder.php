<?php

namespace App\Filament\Staff\Pages;

use App\Auth\PanelAccess;
use App\Auth\StaffContracts;
use App\Branding\SignInBrand;
use App\ContractEngine\Blocks\ApprovalBlock;
use App\ContractEngine\Blocks\Block;
use App\ContractEngine\Blocks\BlockRegistry;
use App\ContractEngine\Blocks\BlueprintBlock;
use App\ContractEngine\Blocks\CustomFieldsBlock;
use App\ContractEngine\ContractDates;
use App\ContractEngine\ContractFlowSummary;
use App\ContractEngine\ContractParts;
use App\ContractEngine\ContractSnapshot;
use App\ContractEngine\ContractVersions;
use App\ContractEngine\StructureLimits;
use App\Enums\CheckoutFieldType;
use App\Enums\ContractPartName;
use App\Enums\ContractStatus;
use App\Enums\DeliveryDestination;
use App\Filament\Outcome;
use App\Filament\Staff\Pages\Concerns\PublishesContract;
use App\Filament\Staff\Support\BlockSummary;
use App\Models\Contract;
use App\Models\ContractPart;
use App\Models\ContractVersion;
use App\Support\ContractContext;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Builder;
use Filament\Forms\Components\Builder\Block as BuilderBlock;
use Filament\Forms\Components\Hidden;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Flex;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Illuminate\Contracts\View\View as ViewContract;
use Illuminate\Support\Carbon;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use LogicException;
use Lunar\Admin\Models\Staff;

/**
 * The contract builder (`/admin/contracts/{slug}/rules`): one tab per part of the contract, each
 * holding premade blocks the admin adds, fills in, reorders and removes, then saves.
 *
 * Safety:
 * - The contract id is locked; the contract context is set on the first request and on every
 *   Livewire request, before any record loads. Parts are read by (the contract in context, the
 *   part name), never by an id from the browser.
 * - The form is only a convenience. Every save goes to ContractParts, which checks the person's
 *   permission again and has the block registry validate everything.
 */
class ContractBuilder extends Page
{
    use PublishesContract;

    /** The hidden field that carries a saved block's stable key through the form. */
    private const KEY_FIELD = 'block_key';

    #[Locked]
    public int $contractId = 0;

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    /**
     * What each part held when this screen loaded it (ContractParts::token). A save is refused if
     * the part has changed since, so nobody overwrites someone else's edit.
     *
     * @var array<string, string>
     */
    #[Locked]
    public array $loaded = [];

    /**
     * The parts with edits that are not saved yet (shown as "Editing"). Only a hint for the badge:
     * every save still reads the form and checks it on the server.
     *
     * @var array<string, bool>
     */
    public array $editing = [];

    protected static string $layout = 'filament.staff.layouts.focus';

    protected static ?string $slug = 'contracts/builder';

    protected static ?string $title = 'Contract builder';

    protected static bool $shouldRegisterNavigation = false;

    public static function getRoutePath(Panel $panel): string
    {
        return '/contracts/{contract}/rules';
    }

    public static function getRelativeRouteName(Panel $panel): string
    {
        return 'contract-builder';
    }

    public static function canAccess(): bool
    {
        return self::permits(ContractList::VIEW_PERMISSION);
    }

    public static function permits(string $permission): bool
    {
        return PanelAccess::staffCan($permission);
    }

    public function mount(string $contract): void
    {
        // The contract area has one editor, the Blueprint. This address answers 404 (BP2b); BP3 deletes the page.
        abort_unless(static::canAccess(), 403);
        abort_if(request()->routeIs('*contract-builder'), 404);

        $found = StaffContracts::findBySlug($contract);
        abort_if($found === null, 404);

        $this->contractId = $found->id;
        $this->enterContract();
        $this->formSchema()->fill($this->stateFrom(app(ContractParts::class)->all()));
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

    public function getSubheading(): ?string
    {
        $contract = $this->contract();

        return ($contract->client_name === null ? '' : $contract->client_name.' · ').ucfirst($contract->status->value).(($ends = ContractDates::endDateOf($contract)) === null ? '' : ' · ends '.CarbonImmutable::parse($ends)->format('j M Y'));
    }

    public function getBreadcrumbs(): array
    {
        return [ContractList::getUrl() => 'Contracts', $this->contract()->name];
    }

    /** Focus mode (Figma 15:777): the palette, the parts, and the live preview with the flow summary. */
    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Flex::make([
                View::make('filament.staff.builder.palette')->viewData(fn (): array => $this->paletteView())->grow(false),
                Group::make([EmbeddedSchema::make('form')])->extraAttributes(['class' => 'min-w-0 bg-[#f6f7f9] px-4 pb-8 pt-5 dark:bg-transparent lg:px-7']),
                View::make('filament.staff.builder.preview')->viewData(fn (): array => $this->previewView())->grow(false),
            ])->from('lg'),
        ]);
    }

    /** The top bar replaces the page header. */
    public function getHeader(): ?ViewContract
    {
        $contract = $this->contract();
        $number = (int) ContractVersion::query()->max('number');

        return view('filament.staff.builder.topbar', [
            'contract' => $contract,
            'exitUrl' => $contract->status === ContractStatus::Draft && ContractSetup::canAccess() ? ContractSetup::getUrl(['contract' => $contract->slug, 'step' => 'rules']) : (ContractHub::canAccess() ? ContractHub::getUrl(['contract' => $contract->slug]) : ContractList::getUrl()),
            'tile' => $contract->brand_primary ?? '#5b3cc4',
            'initials' => $this->initials($contract->name),
            'subline' => ($contract->status === ContractStatus::Draft ? 'Step 4 of 6 · ' : '').($number === 0 ? 'Version 1 (draft)' : ($contract->status === ContractStatus::Draft ? 'Version '.($number + 1).' (draft)' : "Version {$number} live")).' · '.$this->savedAgo(),
            'versionsUrl' => ContractVersionHistory::canAccess() ? ContractVersionHistory::getUrl(['contract' => $contract->slug]) : null,
            'actions' => array_filter($this->getCachedHeaderActions(), fn (mixed $action): bool => $action instanceof Action && $action->getName() === 'previewPortal'),
            'canSave' => self::permits(ContractParts::UPDATE_PERMISSION),
        ]);
    }

    private function savedAgo(): string
    {
        $latest = ContractPart::query()->max('updated_at');

        return $latest === null ? 'nothing saved yet' : 'saved '.Carbon::parse($latest)->diffForHumans();
    }

    private function initials(string $name): string
    {
        return collect(preg_split('/\s+/', trim($name)) ?: [])->filter()->take(2)->map(fn (string $word): string => mb_strtoupper(mb_substr($word, 0, 1)))->implode('');
    }

    /**
     * Adds an empty block of a known type to a part's form. Nothing is saved until the part is saved,
     * and the server checks the type, the part and every value again then.
     */
    public function addBlock(string $part, string $type, ?string $fieldType = null): void
    {
        $name = ContractPartName::tryFrom($part) ?? abort(404);
        abort_unless(self::permits(ContractParts::UPDATE_PERMISSION), 403);
        $this->enterContract();
        $block = app(BlockRegistry::class)->pickerFor($name)[$type] ?? abort(404);
        $items = (array) ($this->data[$part] ?? []);

        if (count($items) >= BlockRegistry::MAX_BLOCKS_PER_PART || ($block->singleton() && collect($items)->contains(fn (mixed $item): bool => ($item['type'] ?? null) === $type))) {
            Notification::make()->warning()->title('Already there')->body("“{$block->label()}” is already in {$name->label()}.")->send();

            return;
        }

        $fieldType = $fieldType === null ? null : (CheckoutFieldType::tryFrom($fieldType) ?? abort(404))->value;
        $values = [self::KEY_FIELD => null];

        if ($block instanceof CustomFieldsBlock && $fieldType !== null) {
            $values['fields'] = [['type' => $fieldType]];
        }

        $this->data[$part][(string) Str::uuid()] = ['type' => $type, 'data' => $values];
        $this->editing[$part] = true;
        $this->formSchema()->fill($this->data);
        Notification::make()->success()->title("Added to {$name->label()}")->body('Fill it in, then save the part.')->send();
    }

    /** Remembers which parts have unsaved edits, for the "Editing" badge. */
    public function updatedData(mixed $value, ?string $key = null): void
    {
        $part = explode('.', (string) $key)[0];

        if (ContractPartName::tryFrom($part) !== null) {
            $this->editing[$part] = true;
        }
    }

    /** Throws the unsaved edits away: the form goes back to what is saved. */
    public function discardChanges(): void
    {
        $this->enterContract();
        $this->formSchema()->fill($this->stateFrom(app(ContractParts::class)->all()));
        $this->loaded = $this->tokens();
        $this->editing = [];
        Notification::make()->success()->title('Unsaved changes discarded')->send();
    }

    /**
     * Saves a part, then moves to the next one; after the last part, on to the Publish step. With
     * no part named, it saves every part with unsaved edits and goes on to the Publish step.
     */
    public function saveAndContinue(string $part = ''): void
    {
        $slug = $this->contract()->slug;

        if ($part === '') {
            foreach (ContractPartName::cases() as $name) {
                if ($this->editing[$name->value] ?? false) {
                    $this->savePart($name->value);
                }
            }

            $this->redirect(ContractSetup::getUrl(['contract' => $slug, 'step' => 'publish']));

            return;
        }

        $open = ContractPartName::tryFrom($part) ?? ContractPartName::BasicInfo;
        $this->savePart($open->value);
        $cases = ContractPartName::cases();
        $next = $cases[(int) array_search($open, $cases, true) + 1] ?? null;

        $this->redirect($next === null ? ContractSetup::getUrl(['contract' => $slug, 'step' => 'publish']) : static::getUrl(['contract' => $slug, 'tab' => $next->value]));
    }

    /** @return array<string, mixed> */
    private function paletteView(): array
    {
        $registry = app(BlockRegistry::class);
        $ready = [];

        foreach (ContractPartName::cases() as $part) {
            foreach ($registry->pickerFor($part) as $block) {
                if (! $block instanceof CustomFieldsBlock) {
                    $ready[] = ['part' => $part->value, 'type' => $block->type(), 'label' => $block->label(), 'description' => $block->description()];
                }
            }
        }

        $kinds = [
            'text' => ['Text', 'Any short answer'],
            'choice' => ['Pick list', 'Choose from options'],
            'yes_no' => ['Yes or no', 'A tick box'],
            'number' => ['Number', 'A figure or amount'],
            'date' => ['Date', 'A calendar date'],
        ];
        $custom = array_map(fn (string $kind, array $text): array => ['kind' => $kind, 'label' => $text[0], 'description' => $text[1]], array_keys($kinds), $kinds);

        return ['ready' => $ready, 'custom' => $custom, 'customPart' => ContractPartName::Ordering->value, 'canEdit' => self::permits(ContractParts::UPDATE_PERMISSION)];
    }

    /** @return array<string, mixed> */
    private function previewView(): array
    {
        $contract = $this->contract();
        $parts = ContractPart::query()->get()->mapWithKeys(fn (ContractPart $part): array => [$part->part->value => $part->blocks])->all();
        $data = [];

        foreach ($parts as $blocks) {
            foreach ($blocks as $block) {
                $data[$block['type']] ??= $block['data'];
            }
        }

        $fields = [];

        foreach ($parts as $blocks) {
            foreach ($blocks as $block) {
                foreach ($block['type'] === ContractSnapshot::CUSTOM_FIELDS_BLOCK ? ($block['data']['fields'] ?? []) : [] as $field) {
                    $fields[] = ['label' => (string) $field['label'], 'type' => ucfirst(str_replace('_', ' ', (string) $field['type'])), 'required' => (bool) ($field['required'] ?? false)];
                }
            }
        }

        $total = 15300;
        $money = fn (int $cents): string => '$'.number_format($cents / 100, 2);
        $model = $data['who_pays']['payer_model'] ?? null;
        $payer = match ($model) {
            'allowance' => [['Paid from allowance', $money($total)], ['You pay by card', $money(0)]],
            'employer' => [['Paid by the company', $money($total)]],
            'person' => [['You pay by card', $money($total)]],
            default => [['Who pays isn’t chosen yet', '']],
        };
        $toPay = $model === null ? null : ($model === 'person' ? $total : 0);
        $destinations = array_map(fn (string $destination): string => DeliveryDestination::options()[$destination] ?? $destination, (array) ($data['delivery']['destinations'] ?? []));
        $approval = ($data['approval']['mode'] ?? null) === null ? 'Approval isn’t chosen yet' : (($data['approval']['mode'] === 'none') ? 'No approval needed' : (ApprovalBlock::MODES[$data['approval']['mode']] ?? 'Approval needed'));

        return [
            'client' => $contract->client_name ?? $contract->name,
            'initials' => $this->initials((string) ($contract->client_name ?? $contract->name)),
            'brand' => preg_match('/^#[0-9a-f]{6}$/i', (string) $contract->brand_primary) === 1 ? $contract->brand_primary : '#5b3cc4',
            'lines' => [['name' => 'Sample polo shirt', 'meta' => 'Size M · qty 2 (sample)', 'price' => $money(6400)], ['name' => 'Sample jacket', 'meta' => 'Size L · qty 1 (sample)', 'price' => $money(8900)]],
            'toPay' => $toPay === null ? null : $money($toPay),
            'todo' => array_map(fn (string $part): string => ContractPartName::from($part)->label(), array_keys($this->missing())),
            'payer' => $payer,
            'fields' => $fields,
            'delivery' => $destinations === [] ? 'Delivery isn’t chosen yet' : 'Can be delivered to: '.implode(', ', $destinations),
            'approval' => $approval,
            'flow' => ContractFlowSummary::lines($parts, $contract->client_name),
            'structure' => $this->structureView($data['structure_limits'] ?? null, (string) ($contract->client_name ?? $contract->name)),
        ];
    }

    /**
     * What the client's main admin sees of the structure rules (Figma 46:1149), from the saved draft.
     *
     * @param  array<string, mixed>|null  $block
     * @return array{client: string, chain: list<string>, facts: list<string>, hint: string}|null
     */
    private function structureView(?array $block, string $client): ?array
    {
        if ($block === null) {
            return null;
        }

        $limits = StructureLimits::from($block);
        $usage = app(StructureLimits::class)->usage();
        $facts = [];

        if ($limits['max_branches'] !== null) {
            $facts[] = ($limits['clients_add_branches'] ? '“Add branch” works until the client’s admin reaches ' : 'Only Southern Uniforms can add a branch, up to ').$limits['max_branches'].' branches.';
        } elseif (! $limits['clients_add_branches']) {
            $facts[] = 'Only Southern Uniforms can add a branch.';
        }

        if ($limits['max_users'] !== null) {
            $facts[] = 'The whole contract holds up to '.$limits['max_users'].' users.';
        }

        if ($limits['max_users_per_branch'] !== null) {
            $facts[] = 'One branch can hold up to '.$limits['max_users_per_branch'].' users.';
        }

        return [
            'client' => $client,
            'chain' => $limits['level_names'],
            'facts' => $facts === [] ? ['No limits are set.'] : $facts,
            'hint' => collect([$usage['users'].' of '.($limits['max_users'] ?? 'any number of').' users', $usage['branches'].' of '.($limits['max_branches'] ?? 'any number of').' branches'])->implode(' · ').(app(ContractVersions::class)->live() !== null ? ' · Changes take effect when you publish.' : ''),
        ];
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->disabled(fn (): bool => ! self::permits(ContractParts::UPDATE_PERMISSION))
            ->components([
                View::make('filament.staff.builder.chips')->viewData(fn (): array => ['chips' => $this->chips(), 'scrollTo' => ContractPartName::tryFrom((string) request()->query('tab'))?->value]),
                ...array_map(fn (ContractPartName $part): Section => $this->partCard($part), ContractPartName::cases()),
            ]);
    }

    /**
     * Each part's status for the chips and card badges: done, warning (saved but unfinished) or empty.
     *
     * @return list<array{part: string, label: string, status: string}>
     */
    private function chips(): array
    {
        return array_map(function (ContractPartName $part): array {
            $complete = ! isset($this->missing()[$part->value]);
            $started = ((array) ($this->data[$part->value] ?? [])) !== [];

            return ['part' => $part->value, 'label' => $part->label(), 'status' => $complete ? 'done' : ($started ? 'warning' : 'empty')];
        }, ContractPartName::cases());
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('previewPortal')
                ->label('Preview portal')->icon('heroicon-m-eye')->color('gray')
                ->visible(fn (): bool => SignInBrand::signInUrl(StaffContracts::query()->findOrFail($this->contractId)) !== null)
                ->url(fn (): ?string => SignInBrand::signInUrl(StaffContracts::query()->findOrFail($this->contractId)))->openUrlInNewTab(),
            $this->publishAction()->color('gray'),
        ];
    }

    /**
     * Saves one tab. The server checks everything again: a part, its blocks, their keys and data.
     */
    public function savePart(string $part): void
    {
        $name = ContractPartName::tryFrom($part) ?? abort(404);
        $by = Filament::auth()->user();
        abort_unless($by instanceof Staff && self::permits(ContractParts::UPDATE_PERMISSION), 403);
        $this->enterContract();

        try {
            $state = $this->formSchema()->getState();
        } catch (ValidationException $invalid) {
            Notification::make()->danger()->title('Not saved')->body('Some fields need attention. They are marked in red, and may be on another tab.')->persistent()->send();

            throw $invalid;
        }

        $parts = app(ContractParts::class);
        $blocks = [];

        foreach ((array) ($state[$part] ?? []) as $item) {
            $item = (array) $item;
            $data = (array) ($item['data'] ?? []);
            $key = $data[self::KEY_FIELD] ?? null;
            unset($data[self::KEY_FIELD]);

            $blocks[] = ['type' => $item['type'] ?? null, 'key' => $key, 'data' => self::relist($data)];
        }

        if (Outcome::run(fn () => $parts->save($name, $blocks, $by, $this->loaded[$name->value] ?? ''), "{$name->label()} saved")) {
            $this->missing = null;
            $this->enterContract();
            $this->formSchema()->fill([...(array) $this->data, ...$this->stateFrom($parts->all(), $name)]);
            $this->loaded[$name->value] = $parts->token($name);
            unset($this->editing[$name->value]);
        }
    }

    /** @return array<string, string> */
    private function tokens(): array
    {
        $parts = app(ContractParts::class);

        return array_combine(ContractPartName::values(), array_map(fn (ContractPartName $name): string => $parts->token($name), ContractPartName::cases()));
    }

    private function contract(): Contract
    {
        return app(ContractContext::class)->contract();
    }

    private function enterContract(): void
    {
        // Checked on every request: a contract the person may no longer see is a 404.
        app(ContractContext::class)->set(StaffContracts::query()->findOrFail($this->contractId));
    }

    private function formSchema(): Schema
    {
        return $this->getSchema('form') ?? throw new LogicException('The builder form is missing.');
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

    /** One part as a card (Figma 15:777): icon, name, what it is for, a status badge, and its blocks. */
    private function partCard(ContractPartName $part): Section
    {
        $complete = fn (): bool => ! isset($this->missing()[$part->value]);
        $required = collect(app(BlockRegistry::class)->forPart($part))->contains(fn (Block $block): bool => $block->isRequired());
        $drop = "const d = JSON.parse(\$event.dataTransfer.getData('text/plain') || '{}'); if (d.type && (d.part === null || d.part === '{$part->value}')) { \$wire.addBlock('{$part->value}', d.type, d.fieldType ?? null) }";

        return Section::make($part->label())
            ->id('part-'.$part->value)
            ->description($part->description().($required ? ' Required.' : ''))
            ->icon('heroicon-o-squares-2x2')
            ->collapsible()
            ->afterHeader([
                Text::make(fn (): string => $complete() ? 'Complete' : (($this->editing[$part->value] ?? false) ? 'Editing' : 'Needs work'))
                    ->badge()
                    ->color(fn (): string => $complete() ? 'success' : (($this->editing[$part->value] ?? false) ? 'info' : 'warning')),
            ])
            ->extraAttributes(['x-data' => '{}', 'x-on:dragover.prevent' => '', 'x-on:drop.prevent' => $drop, 'class' => 'scroll-mt-4 [&_.fi-section-header-after-ctn]:shrink-0'])
            ->schema([
                Callout::make("{$part->label()} isn’t finished")
                    ->description(fn (): string => implode(' ', $this->missing()[$part->value] ?? []))
                    ->color('warning')
                    ->icon('heroicon-o-exclamation-triangle')
                    ->visible(fn (): bool => ! $complete()),
                $this->builder($part),
                Actions::make([
                    Action::make("save_{$part->value}")
                        ->label("Save {$part->label()}")
                        ->icon('heroicon-m-check')
                        ->action(fn () => $this->savePart($part->value)),
                ])->visible(fn (): bool => self::permits(ContractParts::UPDATE_PERMISSION)),
            ]);
    }

    private function builder(ContractPartName $part): Builder
    {
        $registry = app(BlockRegistry::class);

        return Builder::make($part->value)
            ->hiddenLabel()
            ->blocks(array_values(array_map(fn (Block $block): BuilderBlock => $this->builderBlock($block), $registry->pickerFor($part))))
            ->maxItems(BlockRegistry::MAX_BLOCKS_PER_PART)
            ->collapsible()
            ->collapsed()
            ->blockNumbers(false)
            ->blockPickerColumns(2)
            ->searchable()
            ->cloneable(false)
            ->addActionLabel('Drag a block here, or click to choose')
            ->extraAttributes(['class' => '[&_.fi-fo-builder-add-action]:w-full [&_.fi-fo-builder-actions]:hidden'])
            ->deleteAction(fn (Action $action): Action => $action
                ->hidden(fn (array $arguments): bool => $this->isLocked($part, $arguments['item'] ?? null))
                ->requiresConfirmation()
                ->modalHeading('Remove this block?')
                ->modalDescription('Its settings are lost when you save this tab.')
                ->modalSubmitActionLabel('Remove block'));
    }

    /** A required block can't be removed (the server refuses it too). */
    private function isLocked(ContractPartName $part, mixed $item): bool
    {
        $type = is_string($item) ? ($this->data[$part->value][$item]['type'] ?? null) : null;

        return is_string($type) && (app(BlockRegistry::class)->forPart($part)[$type] ?? null)?->isRequired() === true;
    }

    private function builderBlock(Block $block): BuilderBlock
    {
        $badge = $block->isRequired() ? ['Required', 'bg-[#f2f4f7] text-[#475467]'] : ($block instanceof CustomFieldsBlock ? ['Your field', 'bg-[#f4f0ff] text-[#5b3cc4]'] : ['Ready-made', 'bg-[#eef4ff] text-[#2451c2]']);

        return BuilderBlock::make($block->type())
            ->icon($block->isRequired() ? 'heroicon-m-lock-closed' : ($block instanceof CustomFieldsBlock ? 'heroicon-m-pencil' : 'heroicon-m-bolt'))
            ->label(fn (?array $state): HtmlString => new HtmlString(
                '<span class="flex min-w-0 flex-col gap-0.5 whitespace-normal py-0.5"><span class="flex items-center gap-2"><span>'.e($block->label()).'</span><span class="rounded-md px-1.5 text-[11px] font-medium leading-4 '.$badge[1].'">'.$badge[0].'</span></span>'
                .'<span class="text-xs font-normal leading-4 text-[#667085]">'.e(BlockSummary::of($block, $state)).'</span></span>',
            ))
            ->schema([Hidden::make(self::KEY_FIELD), ...$block->schema()])
            ->maxItems($block->singleton() ? 1 : null);
    }

    /**
     * The builder's form state: each part's blocks in order. A saved block carries its stable key
     * in a hidden field, so it keeps the key when it is moved. The server refuses any key the part
     * doesn't hold.
     *
     * @param  array<string, ContractPart>  $parts
     * @return array<string, list<array{type: string, data: array<string, mixed>}>>
     */
    private function stateFrom(array $parts, ?ContractPartName $only = null): array
    {
        $state = [];

        foreach (ContractPartName::cases() as $name) {
            if ($only !== null && $only !== $name) {
                continue;
            }

            $state[$name->value] = array_map(
                fn (array $block): array => ['type' => $block['type'], 'data' => [...$block['data'], self::KEY_FIELD => $block['key']]],
                array_values(array_filter($parts[$name->value]->blocks ?? [], fn (array $block): bool => $block['type'] !== BlueprintBlock::TYPE)),
            );
        }

        return $state;
    }

    /** The old builder keeps linking to its own tabs until BP3 removes it. */
    protected function partFixUrl(string $part): ?string
    {
        return static::getUrl(['contract' => $this->contract()->slug, 'tab' => $part]);
    }
}
