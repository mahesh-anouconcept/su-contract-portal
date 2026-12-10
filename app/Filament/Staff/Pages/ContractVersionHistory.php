<?php

namespace App\Filament\Staff\Pages;

use App\ContractEngine\ContractSnapshot;
use App\ContractEngine\ContractVersions;
use App\ContractEngine\TimeWindows;
use App\Enums\AllowanceMode;
use App\Enums\CheckoutFieldType;
use App\Enums\DeliveryDestination;
use App\Enums\FieldFilledBy;
use App\Enums\FieldShowsOn;
use App\Filament\Outcome;
use App\Models\ContractVersion;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Lunar\Admin\Models\Staff;
use UnitEnum;

/**
 * A contract's published versions: which one is live, which are scheduled, and what each says
 * about delivery, checkout fields and time windows. Staff with "Publish a contract version"
 * publish the next one. Until the contract builder (task 8) is built, this form is where the
 * delivery rule, checkout fields and windows are set; the other parts carry over unchanged.
 */
class ContractVersionHistory extends Page implements HasTable
{
    use InteractsWithTable;
    use WorksInOneContract;

    protected static ?string $slug = 'contract-versions';

    protected static ?string $title = 'Contract versions';

    protected static string|UnitEnum|null $navigationGroup = 'Contracts';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-document-duplicate';

    protected static ?int $navigationSort = 1;

    public static function canAccess(): bool
    {
        return self::permits(ContractVersions::VIEW_PERMISSION);
    }

    public function getSubheading(): ?string
    {
        return $this->contractId === null ? null : $this->contractName().': every order keeps the version it was placed under.';
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            $this->contractId === null ? Text::make('No contracts yet. Create a contract first.') : EmbeddedTable::make(),
        ]);
    }

    protected function getHeaderActions(): array
    {
        return [$this->chooseContractAction(), $this->publishAction()];
    }

    public function table(Table $table): Table
    {
        $live = fn (): ?int => once(fn (): ?int => app(ContractVersions::class)->live()?->id);

        return $table
            ->query(fn () => ContractVersion::query()->with('publisher'))
            ->defaultSort('number', 'desc')
            ->columns([
                TextColumn::make('number')->label('Version')->formatStateUsing(fn (int $state): string => "v{$state}"),
                TextColumn::make('status')
                    ->label('Status')
                    ->state(fn (ContractVersion $record): string => match (true) {
                        $record->id === $live() => 'Live',
                        ! $record->hasStarted() => 'Scheduled',
                        default => 'Earlier',
                    })
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'Live' => 'success',
                        'Scheduled' => 'warning',
                        default => 'gray',
                    }),
                TextColumn::make('effective_from')->label('Starts')->date('j M Y', TimeWindows::ZONE),
                TextColumn::make('allowance_mode')->label('Allowance changes')->formatStateUsing(fn (AllowanceMode $state): string => $state->label()),
                TextColumn::make('published_at')->label('Published')->dateTime('j M Y, g:i a', TimeWindows::ZONE)
                    ->description(fn (ContractVersion $record): string => 'by '.($record->publisher->full_name ?? 'unknown')),
            ])
            ->emptyStateHeading('No versions yet')
            ->emptyStateDescription('Publish the first version so people can place orders.')
            ->recordActions([
                Action::make('view')
                    ->label('View')
                    ->icon('heroicon-m-eye')
                    ->color('gray')
                    ->modalHeading(fn (ContractVersion $record): string => "Version {$record->number}")
                    ->modalContent(fn (ContractVersion $record) => view('filament.staff.contract-version', [
                        'destinations' => ContractSnapshot::deliveryDestinations($record->snapshot),
                        'fields' => ContractSnapshot::customFields($record->snapshot),
                        'windows' => $record->snapshot['windows'],
                    ]))
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Close'),
            ]);
    }

    private function publishAction(): Action
    {
        return Action::make('publish')
            ->label('Publish new version')
            ->icon('heroicon-m-rocket-launch')
            ->visible(fn (): bool => $this->contractId !== null)
            ->authorize(fn (): bool => self::permits(ContractVersions::PUBLISH_PERMISSION))
            ->modalWidth(Width::FourExtraLarge)
            ->modalDescription('Orders already placed keep their own version. New orders use this one from its start date.')
            ->fillForm(fn (): array => $this->formFromLatest())
            ->schema([
                Section::make('When')->schema([
                    DatePicker::make('effective_on')->label('Starts on')->helperText('Sydney time. Today or later; it starts at midnight.')->native(false)->required()->minDate(now(TimeWindows::ZONE)->startOfDay()),
                    Radio::make('allowance_mode')->label('Allowance changes')->options(AllowanceMode::options())->helperText('“Apply now” changes balances when this version starts; otherwise at each person’s next reset.')->required(),
                ])->columns(2),
                Section::make('Delivery')->description('Where orders can go. The first is the default at checkout.')->schema([
                    Select::make('default_destination')->label('Default')->options(DeliveryDestination::options())->required(),
                    CheckboxList::make('other_destinations')->label('Also allowed')->options(DeliveryDestination::options()),
                ])->columns(2),
                Section::make('Checkout fields')->description('Extra details collected with each order, for example a cost centre or purchase order number.')->schema([
                    Repeater::make('fields')
                        ->hiddenLabel()
                        ->schema([
                            Hidden::make('key'),
                            TextInput::make('label')->label('Label')->required()->maxLength(ContractSnapshot::MAX_LABEL_LENGTH),
                            Select::make('type')->label('Type')->options(CheckoutFieldType::options())->required()->live(),
                            Select::make('filled_by')->label('Who fills it in')->options(FieldFilledBy::options())->required()->helperText('Only “the person ordering” sees it at checkout.'),
                            CheckboxList::make('shows_on')->label('Shows on')->options(FieldShowsOn::options())->columns(3),
                            Toggle::make('required')->label('Required'),
                            TagsInput::make('choices')->label('Choices')->visible(fn (Get $get): bool => $get('type') === CheckoutFieldType::Choice->value),
                        ])
                        ->columns(2)
                        ->maxItems(ContractSnapshot::MAX_FIELDS_PER_PART)
                        ->addActionLabel('Add a field')
                        ->defaultItems(0),
                ]),
                Section::make('Time windows')->description('Counted on Sydney time.')->schema([
                    TextInput::make('order_edit_hours')->label('Order changes allowed for (hours)')->helperText('Closes sooner if the order is dispatched.')->integer()->required()->minValue(0)->maxValue(720),
                    TextInput::make('return_days')->label('Returns accepted for (days after delivery)')->integer()->required()->minValue(0)->maxValue(365),
                    TextInput::make('approval_expiry_days')->label('Approval requests expire after (days)')->integer()->required()->minValue(1)->maxValue(90),
                    TextInput::make('cover_days')->label('Cover window (days after delivery)')->integer()->required()->minValue(0)->maxValue(365),
                ])->columns(2),
            ])
            ->modalSubmitActionLabel('Publish')
            ->action(function (array $data): void {
                $by = Filament::auth()->user();

                if ($by instanceof Staff) {
                    Outcome::run(fn () => app(ContractVersions::class)->publish(
                        $this->partsFrom($data),
                        array_intersect_key($data, ContractSnapshot::WINDOWS),
                        (string) $data['effective_on'],
                        AllowanceMode::from((string) $data['allowance_mode']),
                        $by,
                    ), 'Version published');
                }
            });
    }

    /** @return array<string, mixed> */
    private function formFromLatest(): array
    {
        $latest = ContractVersion::query()->orderByDesc('number')->first();
        $snapshot = $latest === null ? ['parts' => [], 'windows' => []] : $latest->snapshot;
        $destinations = array_map(fn (DeliveryDestination $destination): string => $destination->value, ContractSnapshot::deliveryDestinations($snapshot));
        $windows = $snapshot['windows'] + array_map(fn (array $window): int => $window[0], ContractSnapshot::WINDOWS);

        return [
            'effective_on' => now(TimeWindows::ZONE)->toDateString(),
            'allowance_mode' => AllowanceMode::NextReset->value,
            'default_destination' => $destinations[0] ?? DeliveryDestination::Branch->value,
            'other_destinations' => array_slice($destinations, 1),
            'fields' => ContractSnapshot::customFields($snapshot),
            ...$windows,
        ];
    }

    /**
     * The latest version's parts with this form's delivery rule and checkout fields in place.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function partsFrom(array $data): array
    {
        $parts = ContractVersion::query()->orderByDesc('number')->first()->snapshot['parts'] ?? [];
        $destinations = array_values(array_unique([(string) $data['default_destination'], ...array_map('strval', (array) ($data['other_destinations'] ?? []))]));
        $fields = array_values(array_map(fn (array $field): array => [...$field, 'choices' => array_values((array) ($field['choices'] ?? []))], (array) ($data['fields'] ?? [])));

        foreach ($parts as $part => $blocks) {
            $parts[$part] = array_values(array_filter($blocks, fn (array $block): bool => ! in_array($block['type'], [ContractSnapshot::DELIVERY_BLOCK, ContractSnapshot::CUSTOM_FIELDS_BLOCK], true)));
        }

        $parts['delivery'] = [...($parts['delivery'] ?? []), ['type' => ContractSnapshot::DELIVERY_BLOCK, 'data' => ['destinations' => $destinations]]];

        if ($fields !== []) {
            $parts['ordering'] = [...($parts['ordering'] ?? []), ['type' => ContractSnapshot::CUSTOM_FIELDS_BLOCK, 'data' => ['fields' => $fields]]];
        }

        return $parts;
    }
}
