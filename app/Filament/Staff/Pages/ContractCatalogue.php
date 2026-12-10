<?php

namespace App\Filament\Staff\Pages;

use App\Auth\PanelAccess;
use App\Auth\StaffContracts;
use App\Enums\ContractStatus;
use App\Filament\Outcome;
use App\Lunar\Models\Product;
use App\Lunar\Models\ProductVariant;
use App\Lunar\Staff\Cents;
use App\Lunar\Staff\ContractCatalogueWrites;
use App\Models\Contract;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Pages\Page;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Url;
use UnitEnum;

/**
 * @property-read Schema $form
 *
 * What one contract sells, and at what price: choose its products, choose its variants, set each
 * price. Every change goes through ContractCatalogueWrites (permission, same-contract checks,
 * audit). Prices are shown as stored, in AUD; the GST figures arrive with the business-details
 * setting (task 15).
 */
class ContractCatalogue extends Page implements HasSchemas, HasTable
{
    use InteractsWithSchemas;
    use InteractsWithTable;

    protected static ?string $slug = 'contract-catalogue';

    protected static string|UnitEnum|null $navigationGroup = 'Catalogue';

    protected static ?string $navigationLabel = 'Contract catalogue';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-currency-dollar';

    protected static ?int $navigationSort = 2;

    protected static ?string $title = 'Contract catalogue';

    protected string $view = 'filament.staff.pages.contract-catalogue';

    /** @var array<string, mixed> */
    public array $data = [];

    #[Url]
    public ?int $contractId = null;

    /** @var list<int> The product set this screen loaded; a save is refused if the stored set has changed since. */
    public array $loadedProductIds = [];

    /** @var array{products: list<int>, variants: array<int, int>, prices: array<int, int>}|null */
    private ?array $overviewCache = null;

    public static function canAccess(): bool
    {
        $staff = Filament::auth()->user();

        return PanelAccess::isActiveStaffWithMfa($staff) && $staff->can('ViewAny:ContractCatalogue');
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
        $this->loadedProductIds = $this->contract() === null ? [] : $this->overview()['products'];
        $this->form->fill(['contractId' => $this->contractId, 'productIds' => $this->loadedProductIds]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->components([
            Select::make('contractId')->label('Contract')->required()->searchable()->live()
                ->getSearchResultsUsing(fn (string $search): array => StaffContracts::query()->where('status', '!=', ContractStatus::Archived->value)
                    ->whereLike('name', '%'.addcslashes($search, '%_\\').'%')->orderBy('name')->limit(50)->pluck('name', 'id')->all())
                ->getOptionLabelUsing(fn (mixed $value): ?string => StaffContracts::query()->where('status', '!=', ContractStatus::Archived->value)->whereKey($value)->value('name'))
                ->afterStateUpdated(function (?string $state, $set): void {
                    $this->contractId = $state === null ? null : (int) $state;
                    $this->overviewCache = null;
                    $this->loadedProductIds = $this->contract() === null ? [] : $this->overview()['products'];
                    $set('productIds', $this->loadedProductIds);
                    $this->resetTable();
                }),
            CheckboxList::make('productIds')->label('Products this contract sells')->bulkToggleable()->searchable()->columns(['md' => 2])
                ->visible(fn (): bool => $this->contract() !== null)
                ->disabled(fn (): bool => ! Gate::allows('Update:ContractProduct'))
                ->options(fn (): array => Product::query()->orderByDesc('id')->get()
                    ->mapWithKeys(fn (Product $product): array => [$product->getKey() => (string) ($product->translateAttribute('name') ?? "Product {$product->getKey()}")])->all()),
        ]);
    }

    /** @return array<Action> */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('saveProducts')->label('Save products')
                ->visible(fn (): bool => $this->contract() !== null && Gate::allows('Update:ContractProduct'))
                ->requiresConfirmation()
                ->modalDescription('Products you untick are removed from this contract, with their variants and prices.')
                ->action(function (): void {
                    $contract = $this->contract() ?? abort(404);
                    $saved = Outcome::run(fn () => app(ContractCatalogueWrites::class)->setProducts($contract, array_map('intval', (array) ($this->data['productIds'] ?? [])), $this->loadedProductIds), 'Products saved');
                    $this->overviewCache = null;

                    // After a refusal the loaded set stays the old one, so the person must reload before saving again.
                    if ($saved) {
                        $this->loadedProductIds = $this->overview()['products'];
                    }

                    $this->resetTable();
                }),
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => ProductVariant::query()->with('product')
                ->whereIn('product_id', $this->contract() === null ? [] : $this->overview()['products'])->orderBy('product_id')->orderBy('id'))
            ->columns([
                TextColumn::make('product')->label('Product')
                    ->state(fn (ProductVariant $record): string => (string) ($this->productOf($record)->translateAttribute('name') ?? "Product {$record->product_id}")),
                TextColumn::make('sku')->label('SKU')->searchable(),
                IconColumn::make('sold')->label('Sold')->boolean()
                    ->state(fn (ProductVariant $record): bool => $this->isSold($record)),
                TextColumn::make('price')->label('Price (AUD, as stored)')
                    ->state(fn (ProductVariant $record): ?string => ($cents = $this->overview()['prices'][$record->getKey()] ?? null) === null ? null : Cents::format($cents))
                    ->placeholder('No price'),
            ])
            ->emptyStateHeading('No variants to show')
            ->emptyStateDescription('Choose and save products above to list their variants here.')
            ->recordActions([
                Action::make('toggleSold')
                    ->label(fn (ProductVariant $record): string => $this->isSold($record) ? 'Stop selling' : 'Sell on this contract')
                    ->visible(fn (): bool => Gate::allows('Update:ContractProduct'))
                    ->requiresConfirmation()
                    ->action(function (ProductVariant $record): void {
                        $contract = $this->contract() ?? abort(404);
                        $sold = $this->isSold($record);
                        Outcome::run(fn () => app(ContractCatalogueWrites::class)->changeVariant($contract, $record, ! $sold), $sold ? 'Variant removed' : 'Variant added');
                        $this->overviewCache = null;
                    }),
                Action::make('setPrice')->label('Set price')
                    ->visible(fn (ProductVariant $record): bool => Gate::allows('Update:ContractPrice') && $this->isSold($record))
                    ->modalHeading(fn (ProductVariant $record): string => "Price for {$record->sku}")
                    ->modalDescription(fn (ProductVariant $record): string => 'Current price: '.(($cents = $this->overview()['prices'][$record->getKey()] ?? null) === null ? 'none' : Cents::format($cents)).' (AUD, as stored). Your reason is kept with the change.')
                    ->schema([
                        TextInput::make('price')->label('New price in dollars')->required()->maxLength(11)->regex('/^\d{1,7}(\.\d{1,2})?$/')->placeholder('12.50'),
                        TextInput::make('reason')->label('Reason')->required()->minLength(3)->maxLength(200),
                    ])
                    ->action(function (ProductVariant $record, array $data): void {
                        $contract = $this->contract() ?? abort(404);
                        $before = $this->overview()['prices'][$record->getKey()] ?? null;
                        $after = Cents::fromDollars((string) $data['price']);
                        Outcome::run(
                            fn () => app(ContractCatalogueWrites::class)->setPrice($contract, $record, $after, (string) $data['reason']),
                            'Price changed from '.($before === null ? 'none' : Cents::format($before)).' to '.Cents::format($after),
                        );
                        $this->overviewCache = null;
                    }),
            ]);
    }

    public function contract(): ?Contract
    {
        return $this->contractId === null ? null : StaffContracts::query()->where('status', '!=', ContractStatus::Archived->value)->find($this->contractId);
    }

    private function productOf(ProductVariant $variant): Product
    {
        $product = $variant->product;
        abort_unless($product instanceof Product, 404);

        return $product;
    }

    private function isSold(ProductVariant $variant): bool
    {
        return array_key_exists((int) $variant->getKey(), $this->overview()['variants']);
    }

    /** @return array{products: list<int>, variants: array<int, int>, prices: array<int, int>} */
    private function overview(): array
    {
        return $this->overviewCache ??= app(ContractCatalogueWrites::class)->overview($this->contract() ?? abort(404));
    }
}
