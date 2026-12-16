<?php

namespace App\Filament\Staff\Pages;

use App\Auth\PanelAccess;
use App\Auth\StaffContracts;
use App\Enums\ContractStatus;
use App\Filament\Outcome;
use App\Filament\Staff\Pages\Concerns\ShowsContractArea;
use App\Lunar\Models\Media;
use App\Lunar\Models\Product;
use App\Lunar\Models\ProductVariant;
use App\Lunar\Staff\Cents;
use App\Lunar\Staff\ContractCatalogueWrites;
use App\Lunar\Staff\ContractPriceCsv;
use App\Lunar\Staff\ContractPriceGridInput;
use App\Models\Contract;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ViewField;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ViewColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Grouping\Group;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Symfony\Component\HttpFoundation\StreamedResponse;
use UnitEnum;

/** @property-read Schema $form */
class ContractCatalogue extends Page implements HasTable
{
    use InteractsWithTable;
    use ShowsContractArea;

    protected static ?string $slug = 'contract-catalogue';

    protected static string|UnitEnum|null $navigationGroup = 'Manage';

    protected static ?string $navigationLabel = 'Contract catalogue';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-currency-dollar';

    protected static ?int $navigationSort = 4;

    protected static ?string $title = 'Contract catalogue';

    protected string $view = 'filament.staff.pages.contract-catalogue';

    /** @var array<string, mixed> */
    public array $data = [];

    /** The contract shown (set from the address on open, then by the picker). */
    public ?int $contractId = null;

    /** The address holds the contract's slug (`?contract=`). It only mirrors the contract chosen: only `contractId` is acted on. */
    public ?string $contractSlug = null;

    #[Locked]
    public ?int $pendingContractId = null;

    /** @var array<int, array{wasSold: bool, before: ?int, sell: bool, price: ?int}> */
    #[Locked]
    public array $pendingRows = [];

    /** @var array{products: list<int>, variants: array<int, int>, prices: array<int, int>}|null */
    private ?array $overviewCache = null;

    private ?Contract $contractCache = null;

    public static function canAccess(): bool
    {
        $staff = StaffContracts::signedIn();

        return PanelAccess::isActiveStaffWithMfa($staff) && $staff->can('ViewAny:ContractCatalogue');
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
        $asked = request()->route('contract') ?? request()->query('contract');
        $this->contractSlug = is_string($asked) ? $asked : $this->contractSlug;
        // A slug that names no contract this person may use leaves the page empty (id 0), never another contract.
        $this->contractId = $this->contractSlug === null
            ? $this->contractQuery()->orderBy('name')->orderBy('id')->value('id')
            : ($this->contractQuery()->where('slug', $this->contractSlug)->value('id') ?? 0);
        $this->contractSlug = $this->contract()?->slug;
        $this->form->fill(['contractId' => $this->contract()?->id]);
    }

    public function updatedContractId(): void
    {
        abort_unless(static::canAccess(), 403);
        // A contract this person may not use (another contract, archived, or a rewritten
        // id) leaves the page empty, as on the other contract pages: nothing of it loads.
        if ($this->contractId !== null && $this->contract() === null) {
            $this->contractId = null;
        }

        if ($this->pendingRows !== []) {
            Notification::make()->warning()->title('Unsaved catalogue changes discarded')->send();
        }

        $this->contractSlug = $this->contract()?->slug;
        $this->showContractInAddress($this->contract());
        $this->clearPreview();
        $this->form->fill(['contractId' => $this->contractId]);
        $this->resetTable();
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->components([
            Select::make('contractId')->label('Contract')->searchable()->live()
                ->placeholder('Choose a contract')
                ->getSearchResultsUsing(function (string $search): array {
                    abort_unless(static::canAccess(), 403);

                    return $this->contractQuery()
                        ->whereLike('name', '%'.addcslashes($search, '%_\\').'%')->orderBy('name')->limit(50)->pluck('name', 'id')->all();
                })
                ->getOptionLabelUsing(function (mixed $value): ?string {
                    abort_unless(static::canAccess(), 403);

                    return $this->contractQuery()->whereKey($value)->value('name');
                })
                ->afterStateUpdated(function (mixed $state): void {
                    $this->contractId = is_numeric($state) ? (int) $state : null;
                    $this->updatedContractId();
                }),
        ]);
    }

    /** @return array<Action> */
    protected function getHeaderActions(): array
    {
        return [
            $this->addProductsAction(),
            Action::make('exportCsv')->label('Export CSV')->color('gray')->icon('heroicon-o-arrow-down-tray')
                ->visible(fn (): bool => $this->contract() !== null)
                ->action(fn (): StreamedResponse => $this->exportCsv()),
            Action::make('importCsv')->label('Import CSV')->color('gray')->icon('heroicon-o-arrow-up-tray')
                ->visible(fn (): bool => $this->contract() !== null && $this->can('Update:ContractPrice'))
                ->modalHeading('Preview CSV prices')
                ->modalDescription('Use the exported CSV, keep the contract ID and SKU, and edit the contract price in AUD. A blank price leaves the saved price as it is.')
                ->modalSubmitActionLabel('Preview prices')
                ->schema([
                    ViewField::make('csv')->label('Price CSV')->required()
                        ->view('filament.staff.pages.contract-catalogue-csv'),
                ])
                ->action(fn (array $data) => $this->previewCsv($data['csv'] ?? null)),
            Action::make('discardChanges')->label('Discard changes')->color('gray')
                ->visible(fn (): bool => $this->previewRows() !== [])
                ->requiresConfirmation()
                ->action(function (): void {
                    $this->selectedContract();
                    $this->clearPreview();
                    $this->resetTable();
                }),
            Action::make('saveChanges')->label('Save')->icon('heroicon-o-check')
                ->visible(fn (): bool => $this->contract() !== null && ($this->can('Update:ContractPrice') || $this->can('Update:ContractProduct')))
                ->disabled(fn (): bool => $this->previewRows() === [] || $this->getErrorBag()->has('price.*'))
                ->modalHeading('Save catalogue changes')
                ->modalDescription(fn (): string => trans_choice('Apply the pending change to :count variant.|Apply the pending changes to :count variants.', count($this->previewRows())))
                ->modalSubmitActionLabel('Save changes')
                ->schema([TextInput::make('reason')->label('Reason')->required()->rule('string')->minLength(3)->maxLength(200)])
                ->action(function (array $data): void {
                    $contract = $this->selectedContract();
                    abort_unless($this->can('Update:ContractPrice') || $this->can('Update:ContractProduct'), 403);
                    Outcome::saving(function () use ($contract, $data): void {
                        if ($this->getErrorBag()->has('price.*')) {
                            throw ValidationException::withMessages(['price' => 'Correct the highlighted prices before saving.']);
                        }
                        app(ContractCatalogueWrites::class)->saveGrid($contract, $this->previewRows(), (string) $data['reason']);
                    }, 'Catalogue changes could not be saved');
                    $this->clearPreview();
                    $this->resetTable();
                    Notification::make()->success()->title('Catalogue changes saved')->send();
                }),
        ];
    }

    private function addProductsAction(): Action
    {
        return Action::make('addProducts')->label('Add products')->icon('heroicon-o-plus')->color('gray')
            ->visible(fn (): bool => $this->contract() !== null && $this->can('Update:ContractProduct'))
            ->modalDescription('Select products to add their catalogue variants to the grid. Set contract prices as needed, then save.')
            ->modalSubmitActionLabel('Add to grid')
            ->schema([
                Select::make('products')->label('Products')->multiple()->searchable()->required()
                    ->getSearchResultsUsing(function (string $search): array {
                        $this->selectedContract('Update:ContractProduct');

                        $pattern = '%'.addcslashes($search, '%_\\').'%';

                        return Product::query()->where(fn (Builder $query): Builder => $query
                            ->whereLike('attribute_data->name->value->'.app()->getLocale(), $pattern)
                            ->orWhereHas('variants', fn (Builder $variants): Builder => $variants->whereLike('sku', $pattern)))
                            ->orderBy('id')->limit(50)->get()->mapWithKeys(fn (Product $product): array => [$product->id => $this->productName($product, $product->id)])->all();
                    })
                    ->getOptionLabelsUsing(function (array $values): array {
                        $this->selectedContract('Update:ContractProduct');

                        return Product::query()->whereKey($values)->get()->mapWithKeys(fn (Product $product): array => [$product->id => $this->productName($product, $product->id)])->all();
                    }),
            ])
            ->action(function (array $data): void {
                $this->selectedContract('Update:ContractProduct');
                Outcome::saving(function () use ($data): void {
                    $valid = Validator::make($data, [
                        'products' => ['required', 'array', 'max:50'],
                        'products.*' => ['required', 'integer', 'min:1', 'distinct'],
                    ])->validate();
                    $ids = array_map('intval', (array) $valid['products']);
                    $variants = ProductVariant::query()->whereIn('product_id', $ids)->whereHas('product')->get();
                    if ($variants->pluck('product_id')->unique()->count() !== count($ids)) {
                        throw ValidationException::withMessages(['products' => 'Each selected product must still exist and have at least one catalogue variant.']);
                    }

                    $changes = [];
                    foreach ($variants as $variant) {
                        $row = $this->row($variant->id);
                        if (! $row['sell']) {
                            $row['sell'] = true;
                            $row['price'] = $row['before'];
                            $changes[$variant->id] = $row;
                        }
                    }
                    $this->stage($changes);
                    $this->resetPage();
                }, 'Products could not be added');
            });
    }

    public function table(Table $table): Table
    {
        $productTitles = [];

        return $table
            ->query(fn (): Builder => $this->variants(array_keys($this->overview()['variants'] + $this->previewRows()))->with(['product.media', 'values']))
            ->defaultGroup(Group::make('product_id')->label('Product')->titlePrefixedWithLabel(false)
                ->getTitleFromRecordUsing(function (ProductVariant $record) use (&$productTitles): HtmlString {
                    if (isset($productTitles[$record->product_id])) {
                        return $productTitles[$record->product_id];
                    }

                    $product = $record->product instanceof Product ? $record->product : null;
                    $image = $product?->getFirstMedia((string) config('lunar.media.collection'),
                        fn (Media $media): bool => str_starts_with((string) $media->mime_type, 'image/'));

                    return $productTitles[$record->product_id] = new HtmlString(view('filament.staff.pages.contract-catalogue-product', [
                        'productId' => $record->product_id,
                        'name' => $this->productName($product, $record->product_id),
                        'imageUrl' => $image instanceof Media ? $this->productImageUrl($image) : null,
                    ])->render());
                }))
            ->groupingSettingsHidden()
            ->paginated([25, 50, 100])->defaultPaginationPageOption(25)
            ->columns([
                TextColumn::make('sku')->label('Variant / SKU')->searchable()->placeholder('No SKU')
                    ->description(fn (ProductVariant $record): string => $record->getOption()),
                TextColumn::make('base_price')->label('Base price')
                    ->state(fn (ProductVariant $record): ?string => $this->priceLabel($record->basePriceCents()))
                    ->placeholder('—'),
                ViewColumn::make('contract_price')->label('Contract price (AUD)')
                    ->view('filament.staff.pages.contract-catalogue-price'),
                TextColumn::make('change')->label('Changes')->badge()->color('warning')
                    ->state(function (ProductVariant $record): ?string {
                        $row = $this->previewRows()[$record->id] ?? null;

                        return match (true) {
                            $row === null => null,
                            ! $row['wasSold'] => 'Pending addition',
                            ! $row['sell'] => 'Pending removal',
                            default => 'Pending price',
                        };
                    }),
            ])
            ->filters([Filter::make('pending')->label('Pending changes only')
                ->query(fn (Builder $query): Builder => $query->whereKey(array_keys($this->previewRows())))])
            ->emptyStateHeading('No variants to show')
            ->emptyStateDescription('Use Add products to choose variants from the catalogue.')
            ->checkIfRecordIsSelectableUsing(fn (ProductVariant $record): bool => $this->canEditPrice($record->id))
            ->toolbarActions([
                BulkAction::make('adjustPrices')->label('Adjust selected prices')
                    ->visible(fn (): bool => $this->can('Update:ContractPrice'))
                    ->modalDescription('Enter a positive amount to increase prices or a negative amount to decrease them. The grid previews the changes before you save.')
                    ->modalSubmitActionLabel('Preview prices')
                    ->schema([
                        Select::make('unit')->label('Adjust by')->options(['percent' => 'Percentage (%)', 'dollars' => 'Dollars (AUD)'])->required(),
                        TextInput::make('amount')->label('Amount')->required()->inputMode('decimal')->placeholder('-5.50')
                            ->regex(ContractPriceGridInput::ADJUSTMENT_PATTERN),
                    ])
                    ->action(fn (Collection $records, array $data) => $this->previewBulk($records, $data))
                    ->deselectRecordsAfterCompletion(),
            ])
            ->recordActions([
                Action::make('stopSelling')->label('Stop selling')->color('danger')->icon('heroicon-o-minus-circle')
                    ->visible(fn (ProductVariant $record): bool => $this->can('Update:ContractProduct') && $this->row($record->id)['sell'])
                    ->requiresConfirmation()->modalDescription('Save to remove this variant and its price from the contract.')
                    ->modalSubmitActionLabel('Mark to stop selling')
                    ->action(function (ProductVariant $record): void {
                        $this->selectedContract('Update:ContractProduct');
                        $row = $this->row($record->id);
                        $row['sell'] = false;
                        $row['price'] = null;
                        $this->resetValidation('price.'.$record->id);
                        $this->stage([$record->id => $row]);
                    }),
                Action::make('undoChange')->label('Undo')->color('gray')
                    ->visible(fn (ProductVariant $record): bool => isset($this->previewRows()[$record->id]))
                    ->action(function (ProductVariant $record): void {
                        $this->selectedContract();
                        unset($this->pendingRows[$record->id]);
                        $this->resetValidation('price.'.$record->id);
                    }),
            ]);
    }

    public function stagePrice(int $variantId, mixed $price): void
    {
        $this->selectedContract('Update:ContractPrice');
        abort_unless($this->row($variantId)['sell'] && $this->variants([$variantId])->exists(), 404);
        $field = 'price.'.$variantId;
        $this->resetValidation($field);
        $row = $this->row($variantId);
        try {
            $row['price'] = ContractPriceGridInput::price($price);
        } catch (ValidationException $invalid) {
            $this->addError($field, $invalid->getMessage());

            return;
        }

        $this->stage([$variantId => $row]);
    }

    public function exportCsv(): StreamedResponse
    {
        $contract = $this->selectedContract();
        $overview = $this->overview();

        return app(ContractPriceCsv::class)->download($contract, $this->variants(array_keys($overview['variants']))
            ->reorder('id')->cursor(), $overview['prices']);
    }

    public function contract(): ?Contract
    {
        abort_unless(static::canAccess(), 403);

        if ($this->contractId === null) {
            return null;
        }

        if ($this->contractCache?->id !== $this->contractId) {
            $this->contractCache = $this->contractQuery()->find($this->contractId);
        }

        return $this->contractCache;
    }

    /** @return Builder<Contract> */
    private function contractQuery(): Builder
    {
        return StaffContracts::query()->where('status', '!=', ContractStatus::Archived->value);
    }

    public function canEditPrice(int $variantId): bool
    {
        return $this->can('Update:ContractPrice') && $this->row($variantId)['sell'];
    }

    /** @return array{wasSold: bool, before: ?int, sell: bool, price: ?int} */
    public function row(int $variantId): array
    {
        $overview = $this->overview();
        $sold = isset($overview['variants'][$variantId]);
        $price = $sold ? ($overview['prices'][$variantId] ?? null) : null;

        return $this->previewRows()[$variantId] ?? ['wasSold' => $sold, 'before' => $price, 'sell' => $sold, 'price' => $price];
    }

    /** @return array<int, array{wasSold: bool, before: ?int, sell: bool, price: ?int}> */
    public function previewRows(): array
    {
        return $this->contract() !== null && $this->pendingContractId === $this->contractId ? $this->pendingRows : [];
    }

    /** @param Collection<int, ProductVariant> $records
     * @param  array<string, mixed>  $data
     */
    private function previewBulk(Collection $records, array $data): void
    {
        $this->selectedContract('Update:ContractPrice');
        Outcome::saving(function () use ($records, $data): void {
            $adjustment = ContractPriceGridInput::adjustment($data);
            $changes = [];
            foreach ($records as $record) {
                $row = $this->row($record->id);
                abort_unless($row['sell'], 404);
                $row['price'] = ContractPriceGridInput::adjustedPrice($row['price'], $adjustment);
                $changes[$record->id] = $row;
            }
            $this->stage($changes);
        }, 'Prices could not be previewed');
    }

    private function previewCsv(mixed $csv): void
    {
        $contract = $this->selectedContract('Update:ContractPrice');
        Outcome::saving(function () use ($contract, $csv): void {
            $rows = app(ContractPriceCsv::class)->read($contract, $csv);
            $variants = $this->variants(array_keys($this->overview()['variants']))
                ->whereIn('sku', array_column($rows, 'sku'))->get()->groupBy('sku', preserveKeys: true);

            $changes = [];
            foreach ($rows as $line => $entry) {
                $matches = $variants->get($entry['sku']);
                if ($matches === null || $matches->count() !== 1) {
                    throw ValidationException::withMessages(['file' => "CSV row {$line} must identify one SKU sold by the selected contract."]);
                }

                $variant = $matches->firstOrFail();
                $row = $this->row($variant->id);
                if (! $row['sell']) {
                    throw ValidationException::withMessages(['file' => "CSV row {$line} is pending removal. Undo the removal before importing a price."]);
                }
                if ($entry['price'] !== null) {
                    $row['price'] = $entry['price'];
                    $changes[$variant->id] = $row;
                }
            }
            $this->stage($changes);
            $this->resetPage();
            Notification::make()->success()->title('CSV preview ready')->body('Review pending prices in the grid before saving.')->send();
        }, 'CSV could not be previewed');
    }

    /** @param array<int, array{wasSold: bool, before: ?int, sell: bool, price: ?int}> $changes */
    private function stage(array $changes): void
    {
        foreach (array_keys($changes) as $variantId) {
            $this->resetValidation('price.'.$variantId);
        }

        $this->pendingRows = array_filter(array_replace($this->previewRows(), $changes),
            fn (array $row): bool => $row['wasSold'] !== $row['sell'] || $row['before'] !== $row['price']);
        $this->pendingContractId = $this->contractId;
    }

    private function clearPreview(): void
    {
        $this->pendingRows = [];
        $this->pendingContractId = null;
        $this->overviewCache = null;
        $this->resetValidation();
    }

    /** @param list<int> $ids
     * @return Builder<ProductVariant>
     */
    private function variants(array $ids): Builder
    {
        return ProductVariant::query()->whereHas('product')->whereKey($ids);
    }

    private function selectedContract(?string $permission = null): Contract
    {
        abort_unless(static::canAccess() && ($permission === null || $this->can($permission)), 403);

        return $this->contract() ?? abort(404);
    }

    private function can(string $permission): bool
    {
        $staff = StaffContracts::signedIn();

        return $staff !== null && static::canAccess() && Gate::forUser($staff)->allows($permission);
    }

    /** @return array{products: list<int>, variants: array<int, int>, prices: array<int, int>} */
    private function overview(): array
    {
        $contract = $this->contract();

        return $this->overviewCache ??= $contract === null
            ? ['products' => [], 'variants' => [], 'prices' => []]
            : app(ContractCatalogueWrites::class)->overview($contract);
    }

    private function priceLabel(?int $cents): ?string
    {
        return $cents === null ? null : Cents::format($cents);
    }

    private function productImageUrl(Media $image): ?string
    {
        $conversion = $image->hasGeneratedConversion('small') ? 'small' : '';
        $disk = $conversion === '' ? $image->disk : $image->conversions_disk;

        if ($disk === 'public') {
            return $image->getUrl($conversion);
        }

        return Storage::disk($disk)->providesTemporaryUrls() ? $image->getTemporaryUrl(now()->addMinutes(10), $conversion) : null;
    }

    private function productName(?Product $product, int $id): string
    {
        return (string) ($product?->translateAttribute('name') ?? "Product {$id}");
    }

    public static function getRoutePath(Panel $panel): string
    {
        return '/contracts/{contract}/products';
    }

    protected function areaSection(): string
    {
        return 'products';
    }

    protected function areaContract(): ?Contract
    {
        return $this->contractId === null ? null : StaffContracts::query()->find($this->contractId);
    }
}
