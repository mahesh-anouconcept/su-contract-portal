<?php

namespace App\Filament\Staff\Pages;

use App\Auth\PanelAccess;
use App\Auth\StaffContracts;
use App\ContractEngine\Blocks\Block;
use App\ContractEngine\Blocks\BlockRegistry;
use App\ContractEngine\Blocks\CustomFieldsBlock;
use App\ContractEngine\ContractParts;
use App\Enums\ContractPartName;
use App\Filament\Outcome;
use App\Filament\Staff\Pages\Concerns\PublishesContract;
use App\Models\Contract;
use App\Models\ContractPart;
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
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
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

    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedSchema::make('form')]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->disabled(fn (): bool => ! self::permits(ContractParts::UPDATE_PERMISSION))
            ->components([
                Tabs::make('parts')
                    ->persistTabInQueryString()
                    ->tabs(array_map(fn (ContractPartName $part): Tab => $this->tab($part), ContractPartName::cases())),
            ]);
    }

    protected function getHeaderActions(): array
    {
        return [$this->publishAction()];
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
            ->icon($part->icon())
            ->badge('Required')
            ->badgeColor(fn (): string => $complete() ? 'success' : 'warning')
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
            ->blockNumbers(false)
            ->blockPickerColumns(2)
            ->searchable()
            ->cloneable(false)
            ->addActionLabel('Add a block')
            ->deleteAction(fn (Action $action): Action => $action
                ->requiresConfirmation()
                ->modalHeading('Remove this block?')
                ->modalDescription('Its settings are lost when you save this tab.')
                ->modalSubmitActionLabel('Remove block'));
    }

    private function builderBlock(Block $block): BuilderBlock
    {
        return BuilderBlock::make($block->type())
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
