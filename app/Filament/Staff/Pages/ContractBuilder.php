<?php

namespace App\Filament\Staff\Pages;

use App\Auth\PanelAccess;
use App\Auth\StaffContracts;
use App\Branding\SignInBrand;
use App\ContractEngine\Blocks\ApprovalBlock;
use App\ContractEngine\Blocks\Block;
use App\ContractEngine\Blocks\BlockRegistry;
use App\ContractEngine\Blocks\CustomFieldsBlock;
use App\ContractEngine\ContractFlowSummary;
use App\ContractEngine\ContractParts;
use App\ContractEngine\ContractSnapshot;
use App\Enums\ContractPartName;
use App\Enums\ContractStatus;
use App\Enums\DeliveryDestination;
use App\Filament\Outcome;
use App\Filament\Staff\Pages\Concerns\PublishesContract;
use App\Models\Contract;
use App\Models\ContractPart;
use App\Models\ContractVersion;
use App\Support\ContractContext;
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
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Illuminate\Contracts\View\View as ViewContract;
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

        return ($contract->client_name === null ? '' : $contract->client_name.' · ').ucfirst($contract->status->value).($contract->ends_on === null ? '' : ' · ends '.$contract->ends_on->format('j M Y'));
    }

    public function getBreadcrumbs(): array
    {
        return [ContractList::getUrl() => 'Contracts', $this->contract()->name];
    }

    /** Focus mode (Figma 15:777): the palette, the parts, and the live preview with the flow summary. */
    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Group::make([
                View::make('filament.staff.builder.palette')->viewData(fn (): array => $this->paletteView()),
                Group::make([EmbeddedSchema::make('form')])->extraAttributes(['class' => 'min-w-0 flex-1 bg-[#f6f7f9] px-4 pb-8 pt-5 dark:bg-transparent lg:px-7']),
                View::make('filament.staff.builder.preview')->viewData(fn (): array => $this->previewView()),
            ])->extraAttributes(['class' => 'flex flex-col items-stretch lg:flex-row']),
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
            'subline' => ($contract->status === ContractStatus::Draft ? 'Step 4 of 6 · ' : '').($number === 0 ? 'No version published yet' : "Version {$number} live").' · saved as you go',
            'versionsUrl' => ContractVersionHistory::canAccess() ? ContractVersionHistory::getUrl(['contract' => $contract->slug]) : null,
            'actions' => $this->getCachedHeaderActions(),
            'canSave' => self::permits(ContractParts::UPDATE_PERMISSION),
        ]);
    }

    private function initials(string $name): string
    {
        return collect(preg_split('/\s+/', trim($name)) ?: [])->filter()->take(2)->map(fn (string $word): string => mb_strtoupper(mb_substr($word, 0, 1)))->implode('');
    }

    /**
     * Adds an empty block of a known type to a part's form. Nothing is saved until the part is saved,
     * and the server checks the type, the part and every value again then.
     */
    public function addBlock(string $part, string $type): void
    {
        $name = ContractPartName::tryFrom($part) ?? abort(404);
        abort_unless(self::permits(ContractParts::UPDATE_PERMISSION), 403);
        $this->enterContract();
        $block = app(BlockRegistry::class)->forPart($name)[$type] ?? abort(404);
        $items = (array) ($this->data[$part] ?? []);

        if (count($items) >= BlockRegistry::MAX_BLOCKS_PER_PART || ($block->singleton() && collect($items)->contains(fn (mixed $item): bool => ($item['type'] ?? null) === $type))) {
            Notification::make()->warning()->title('Already there')->body("“{$block->label()}” is already in {$name->label()}.")->send();

            return;
        }

        $this->data[$part][(string) Str::uuid()] = ['type' => $type, 'data' => [self::KEY_FIELD => null]];
        $this->formSchema()->fill($this->data);
        Notification::make()->success()->title("Added to {$name->label()}")->body('Fill it in, then save the tab.')->send();
    }

    /** Saves the open part, then moves to the next one; after the last part, on to the Publish step. */
    public function saveAndContinue(string $part = ''): void
    {
        $open = ContractPartName::tryFrom($part) ?? ContractPartName::tryFrom((string) request()->query('tab')) ?? ContractPartName::BasicInfo;
        $this->savePart($open->value);
        $cases = ContractPartName::cases();
        $next = $cases[(int) array_search($open, $cases, true) + 1] ?? null;
        $slug = $this->contract()->slug;

        $this->redirect($next === null ? ContractSetup::getUrl(['contract' => $slug, 'step' => 'publish']) : static::getUrl(['contract' => $slug, 'tab' => $next->value]));
    }

    /** @return array<string, mixed> */
    private function paletteView(): array
    {
        $registry = app(BlockRegistry::class);
        $ready = [];
        $custom = [];

        foreach (ContractPartName::cases() as $part) {
            foreach ($registry->forPart($part) as $block) {
                $entry = ['part' => $part->value, 'partLabel' => $part->label(), 'type' => $block->type(), 'label' => $block->label(), 'description' => $block->description()];
                $block instanceof CustomFieldsBlock ? $custom[] = $entry : $ready[] = $entry;
            }
        }

        return ['ready' => $ready, 'custom' => $custom, 'canEdit' => self::permits(ContractParts::UPDATE_PERMISSION)];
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

        $payer = match ($data['who_pays']['payer_model'] ?? null) {
            'allowance' => [['Paid from allowance', '$40.00'], ['You pay by card', '$0.00']],
            'employer' => [['Paid by the company', '$40.00']],
            'person' => [['You pay by card', '$40.00']],
            default => [['Who pays isn’t chosen yet', '']],
        };
        $destinations = array_map(fn (string $destination): string => DeliveryDestination::options()[$destination] ?? $destination, (array) ($data['delivery']['destinations'] ?? []));
        $approval = ($data['approval']['mode'] ?? null) === null ? 'Approval isn’t chosen yet' : (($data['approval']['mode'] === 'none') ? 'No approval needed' : (ApprovalBlock::MODES[$data['approval']['mode']] ?? 'Approval needed'));

        return [
            'client' => $contract->client_name ?? $contract->name,
            'initials' => $this->initials((string) ($contract->client_name ?? $contract->name)),
            'brand' => preg_match('/^#[0-9a-f]{6}$/i', (string) $contract->brand_primary) === 1 ? $contract->brand_primary : '#5b3cc4',
            'lines' => [['name' => 'Sample item', 'meta' => 'Size M · qty 2 (sample)', 'price' => '$40.00']],
            'payer' => $payer,
            'fields' => $fields,
            'delivery' => $destinations === [] ? 'Delivery isn’t chosen yet' : 'Can be delivered to: '.implode(', ', $destinations),
            'approval' => $approval,
            'flow' => ContractFlowSummary::lines($parts, $contract->client_name),
        ];
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->disabled(fn (): bool => ! self::permits(ContractParts::UPDATE_PERMISSION))
            ->components([
                Tabs::make('parts')
                    ->extraAttributes(['class' => '[&_.fi-tabs]:mb-4 [&_.fi-tabs]:flex-wrap [&_.fi-tabs]:gap-1.5 [&_.fi-tabs]:border-0 [&_.fi-tabs]:bg-transparent [&_.fi-tabs]:p-0 [&_.fi-tabs]:shadow-none [&_.fi-tabs]:ring-0 [&_.fi-tabs-item]:h-7 [&_.fi-tabs-item]:rounded-full [&_.fi-tabs-item]:border [&_.fi-tabs-item]:border-[#e4e7ec] [&_.fi-tabs-item]:bg-white [&_.fi-tabs-item]:px-2.5 [&_.fi-tabs-item.fi-active]:bg-[#0e1726] [&_.fi-tabs-item.fi-active]:text-white [&_.fi-tabs-item.fi-active_*]:text-white'])
                    ->persistTabInQueryString()
                    ->tabs(array_map(fn (ContractPartName $part): Tab => $this->tab($part), ContractPartName::cases())),
            ]);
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

    private function tab(ContractPartName $part): Tab
    {
        $complete = fn (): bool => ! isset($this->missing()[$part->value]);

        return Tab::make($part->label())
            ->key($part->value)
            ->id($part->value)
            ->icon(fn (): string => $complete() ? 'heroicon-o-check-circle' : 'heroicon-o-exclamation-triangle')
            ->schema([
                Text::make($part->description())->color('gray'),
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
            ->blocks(array_values(array_map(fn (Block $block): BuilderBlock => $this->builderBlock($block), $registry->forPart($part))))
            ->maxItems(BlockRegistry::MAX_BLOCKS_PER_PART)
            ->collapsible()
            ->collapsed()
            ->blockNumbers(false)
            ->blockPickerColumns(2)
            ->searchable()
            ->cloneable(false)
            ->addActionLabel('Add a block')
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
        return BuilderBlock::make($block->type())
            ->icon($block->isRequired() ? 'heroicon-m-lock-closed' : 'heroicon-m-bolt')
            ->label($block instanceof CustomFieldsBlock
                ? fn (?array $state): string => $block->label().self::fieldLabels($state)
                : $block->label())
            ->schema([Hidden::make(self::KEY_FIELD), ...$block->schema()])
            ->maxItems($block->singleton() ? 1 : null);
    }

    /**
     * The labels of the fields in a custom fields block, as plain text for its header.
     *
     * @param  array<string, mixed>|null  $state
     */
    private static function fieldLabels(?array $state): string
    {
        $labels = array_filter(array_map(fn (mixed $field): string => is_array($field) && is_string($field['label'] ?? null) ? $field['label'] : '', (array) ($state['fields'] ?? [])));

        return $labels === [] ? '' : ': '.implode(', ', $labels);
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
                $parts[$name->value]->blocks ?? [],
            );
        }

        return $state;
    }
}
