<?php

namespace App\Filament\Staff\Pages;

use App\Auth\PanelAccess;
use App\Auth\StaffContracts;
use App\ContractEngine\Blocks\Block;
use App\ContractEngine\Blocks\BlockRegistry;
use App\ContractEngine\Blocks\CustomFieldsBlock;
use App\ContractEngine\ContractParts;
use App\ContractEngine\ContractPublisher;
use App\ContractEngine\ContractSnapshot;
use App\ContractEngine\ContractVersions;
use App\ContractEngine\TimeWindows;
use App\Enums\AllowanceMode;
use App\Enums\ContractPartName;
use App\Enums\ContractStatus;
use App\Filament\Outcome;
use App\Models\Contract;
use App\Models\ContractPart;
use App\Models\Membership;
use App\Support\ContractContext;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Builder;
use Filament\Forms\Components\Builder\Block as BuilderBlock;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Radio;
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
 * The contract builder (`/admin/contracts/{contract}`): one tab per part of the contract, each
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

    /** What every part held when the publish dialog opened (ContractParts::stateToken). */
    #[Locked]
    public string $publishSeen = '';

    /** @var array<string, list<string>>|null */
    private ?array $missing = null;

    protected static ?string $slug = 'contracts/builder';

    protected static ?string $title = 'Contract builder';

    protected static bool $shouldRegisterNavigation = false;

    public static function getRoutePath(Panel $panel): string
    {
        return '/contracts/{contract}';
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
        $found = ctype_digit($contract) ? StaffContracts::find((int) $contract) : null;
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

    private function publishAction(): Action
    {
        $ready = fn (): bool => $this->missing() === [];

        return Action::make('publish')
            ->label('Check and publish')
            ->icon('heroicon-m-rocket-launch')
            ->visible(fn (): bool => self::permits(ContractVersions::PUBLISH_PERMISSION) && ! in_array($this->contract()->status, [ContractStatus::Ended, ContractStatus::Archived], true))
            ->authorize(fn (): bool => self::permits(ContractVersions::PUBLISH_PERMISSION))
            ->mountUsing(function (?Schema $schema = null): void {
                $this->enterContract();
                $this->publishSeen = app(ContractParts::class)->stateToken();
                $schema?->fill();
            })
            ->modalHeading('Check and publish')
            ->modalDescription(fn (): string => $ready() ? 'Check the summary, then choose when this version starts.' : 'Publishing needs every part to be complete.')
            ->modalContent(fn () => view('filament.staff.contract-publish', $this->publishSummary()))
            ->modalSubmitAction(fn () => $ready() ? null : false)
            ->modalSubmitActionLabel('Publish')
            ->modalCancelActionLabel('Close')
            ->schema(fn (): array => $ready() ? [
                DatePicker::make('effective_on')->label('Starts on')->helperText('Sydney time. Today or later; it starts at midnight.')->native(false)->required()->default(now(TimeWindows::ZONE)->toDateString())->minDate(now(TimeWindows::ZONE)->startOfDay()),
                Radio::make('allowance_mode')->label('Allowance changes')->options(AllowanceMode::options())->default(AllowanceMode::NextReset->value)->required()
                    ->helperText('“Apply now” changes balances when this version starts; otherwise at each person’s next reset.'),
            ] : [])
            ->action(function (array $data): void {
                $by = Filament::auth()->user();
                $this->enterContract();

                if ($by instanceof Staff) {
                    Outcome::run(fn () => app(ContractPublisher::class)->publish((string) $data['effective_on'], AllowanceMode::from((string) $data['allowance_mode']), $by, $this->publishSeen), 'Contract published');
                    $this->missing = null;
                    $this->enterContract();
                }
            });
    }

    /** @return array<string, mixed> */
    private function publishSummary(): array
    {
        $parts = app(ContractParts::class)->all();
        $missing = [];

        foreach ($this->missing(fresh: true) as $part => $reasons) {
            $name = ContractPartName::from($part);
            $missing[] = ['label' => $name->label(), 'reasons' => $reasons, 'url' => self::getUrl(['contract' => $this->contractId, 'tab' => $part])];
        }

        $fields = [];

        foreach ($parts as $part) {
            foreach ($part->blocks as $block) {
                foreach ($block['type'] === ContractSnapshot::CUSTOM_FIELDS_BLOCK ? $block['data']['fields'] : [] as $field) {
                    $fields[] = ['label' => $field['label'], 'part' => $part->part->label()];
                }
            }
        }

        return [
            'missing' => $missing,
            'fields' => $fields,
            'isDraft' => $this->contract()->status === ContractStatus::Draft,
            'people' => Membership::query()->whereNull('deactivated_at')->count(),
        ];
    }

    /**
     * What stops each part going live. Looked up once a request unless asked fresh.
     *
     * @return array<string, list<string>>
     */
    private function missing(bool $fresh = false): array
    {
        if ($fresh || $this->missing === null) {
            $this->missing = app(ContractPublisher::class)->missing();
        }

        return $this->missing;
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
