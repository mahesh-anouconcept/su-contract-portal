<?php

namespace App\Filament\Staff\Pages;

use App\Auth\PanelAccess;
use App\Filament\Outcome;
use App\Lunar\Staff\OptionWrites;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\RedirectResponse;
use Lunar\Models\ProductOption;
use Lunar\Models\ProductOptionValue;
use UnitEnum;

/**
 * The options every product can use (Size, Colour) and their values (S, M, L, XL). Staff add
 * options and add or rename values; App\Lunar\Staff\OptionWrites checks the permission and the
 * `write-lunar-catalogue` gate, and audits each change. Lunar's own option screen stays closed.
 */
class ProductOptionsPage extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $slug = 'sizes-and-options';

    protected static ?string $title = 'Sizes and options';

    protected static string|UnitEnum|null $navigationGroup = 'Manage';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-adjustments-horizontal';

    protected static ?int $navigationSort = 5;

    public static function getRoutePath(Panel $panel): string
    {
        return '/products/sizes-and-options';
    }

    /** The old `/sizes-and-options` answers with a 302 to the Products area. */
    public function mount(): void
    {
        if (request()->routeIs('*pages.old.sizes-and-options')) {
            abort_unless(static::canAccess(), 403);

            throw new HttpResponseException(new RedirectResponse(static::getUrl(), 302));
        }
    }

    public static function canAccess(): bool
    {
        return PanelAccess::staffCan(OptionWrites::VALUES_PERMISSION);
    }

    public function getSubheading(): ?string
    {
        return 'The sizes and colours products can be given. New values appear on the variant form straight away.';
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('addOption')
                ->label('Add an option')
                ->icon('heroicon-m-plus')
                ->visible(fn (): bool => PanelAccess::staffCan(OptionWrites::CREATE_OPTION_PERMISSION))
                ->schema([
                    TextInput::make('name')->label('Name')->helperText('For example “Size”.')->required()->maxLength(60),
                    TextInput::make('handle')->label('Short code')->helperText('Lower-case letters, numbers and dashes, for example “size”.')->required()->maxLength(60),
                ])
                ->action(fn (array $data) => Outcome::run(fn () => app(OptionWrites::class)->addOption((string) $data['name'], (string) $data['handle']), 'Option added')),
            Action::make('addValue')
                ->label('Add a value')
                ->icon('heroicon-m-plus')
                ->schema([
                    Select::make('option_id')->label('Option')->options(fn (): array => $this->optionNames())->required(),
                    TextInput::make('name')->label('Value')->helperText('For example “XL”.')->required()->maxLength(60),
                ])
                ->action(fn (array $data) => Outcome::run(fn () => app(OptionWrites::class)->addValue((int) $data['option_id'], (string) $data['name']), 'Value added')),
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => ProductOptionValue::query()->orderBy('product_option_id')->orderBy('position'))
            ->paginated([25, 50, 100])
            ->columns([
                TextColumn::make('option')->label('Option')->state(fn (ProductOptionValue $record): string => $this->optionNames()[(int) $record->product_option_id] ?? ''),
                TextColumn::make('name')->label('Value')->state(fn (ProductOptionValue $record): string => (string) $record->translate('name'))->weight('medium'),
            ])
            ->emptyStateHeading('No options yet')
            ->emptyStateDescription('Add an option such as Size, then add its values.')
            ->recordActions([
                Action::make('rename')
                    ->label('Rename')->icon('heroicon-m-pencil-square')
                    ->fillForm(fn (ProductOptionValue $record): array => ['name' => (string) $record->translate('name')])
                    ->schema([TextInput::make('name')->label('Value')->required()->maxLength(60)])
                    ->action(fn (ProductOptionValue $record, array $data) => Outcome::run(fn () => app(OptionWrites::class)->renameValue($record->getKey(), (string) $data['name']), 'Value renamed')),
            ]);
    }

    /** @var array<int, string>|null */
    private ?array $optionNames = null;

    /** @return array<int, string> */
    private function optionNames(): array
    {
        return $this->optionNames ??= ProductOption::query()->orderBy('handle')->get()->mapWithKeys(fn (ProductOption $option): array => [(int) $option->getKey() => (string) $option->translate('name')])->all();
    }
}
