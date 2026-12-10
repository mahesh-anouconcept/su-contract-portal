<?php

namespace App\Filament\Client\Pages;

use App\Auth\ClientAccess;
use App\ContractEngine\PersonAddresses;
use App\Filament\AddressFields;
use App\Filament\Outcome;
use App\Models\Membership;
use App\Models\PersonAddress;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;

/**
 * "My details": the signed-in person's own delivery addresses. Every change goes through
 * App\ContractEngine\PersonAddresses, which checks the person and the address again.
 */
class MyDetails extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $slug = 'my-details';

    protected static ?string $title = 'My details';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-user-circle';

    protected static ?int $navigationSort = 90;

    public static function canAccess(): bool
    {
        return self::me()?->isActive() === true;
    }

    public function getSubheading(): ?string
    {
        return 'Where your orders can be sent when your contract delivers to people.';
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('add')
                ->label('Add address')
                ->icon('heroicon-m-plus')
                ->modalWidth(Width::Large)
                ->fillForm(['label' => 'Home'])
                ->schema(self::formSchema())
                ->action(fn (array $data) => self::save(null, $data)),
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn () => PersonAddress::query()->where('membership_id', self::me()->id ?? 0))
            ->defaultSort('id')
            ->paginated(false)
            ->columns([
                TextColumn::make('label')->label('Label')->weight('bold'),
                TextColumn::make('summary')->label('Address')->state(fn (PersonAddress $record): string => $record->summary())->wrap(),
                TextColumn::make('recipient')->label('Recipient'),
                IconColumn::make('is_default')->label('Default')->boolean(),
            ])
            ->emptyStateIcon('heroicon-o-map-pin')
            ->emptyStateHeading('No address yet')
            ->emptyStateDescription('Add your delivery address so your orders can be sent to you.')
            ->recordActions([
                Action::make('edit')
                    ->label('Edit')
                    ->icon('heroicon-m-pencil-square')
                    ->modalWidth(Width::Large)
                    ->fillForm(fn (PersonAddress $record): array => [
                        ...$record->only([...PersonAddress::FIELDS, 'is_default', 'gnaf_pid']),
                        'state' => $record->state->value,
                    ])
                    ->schema(self::formSchema())
                    ->action(fn (PersonAddress $record, array $data) => self::save($record, $data)),
                Action::make('makeDefault')
                    ->label('Make default')
                    ->icon('heroicon-m-star')
                    ->visible(fn (PersonAddress $record): bool => ! $record->is_default)
                    ->action(fn (PersonAddress $record) => self::run(fn (Membership $me) => app(PersonAddresses::class)->makeDefault($record, $me), 'Default address changed')),
                Action::make('delete')
                    ->label('Delete')
                    ->icon('heroicon-m-trash')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalDescription('Orders already placed keep the address they were sent to.')
                    ->action(fn (PersonAddress $record) => self::run(fn (Membership $me) => app(PersonAddresses::class)->delete($record, $me), 'Address deleted')),
            ]);
    }

    /** @return list<mixed> */
    public static function formSchema(bool $withDefault = true): array
    {
        return [
            AddressFields::finder(['line_one' => 'line_one', 'suburb' => 'suburb', 'state' => 'state', 'postcode' => 'postcode', 'gnaf_pid' => 'gnaf_pid']),
            TextInput::make('label')->label('Label')->helperText('For example Home or Work.')->maxLength(30),
            TextInput::make('recipient')->label('Recipient')->helperText('Who receives the parcel.')->maxLength(100),
            ...AddressFields::fields(),
            TextInput::make('phone')->label('Phone')->tel()->maxLength(20),
            TextInput::make('instructions')->label('Delivery instructions')->helperText('For the courier, for example “Leave at the front door”.')->maxLength(200),
            ...($withDefault ? [Toggle::make('is_default')->label('Use this as my default address')] : []),
        ];
    }

    /** @param  array<mixed>  $data */
    private static function save(?PersonAddress $record, array $data): void
    {
        self::run(function (Membership $me) use ($record, $data): void {
            app(PersonAddresses::class)->save($me, $record, $data, $me);
        }, 'Address saved');
    }

    /** @param  callable(Membership): mixed  $change */
    private static function run(callable $change, string $success): void
    {
        $me = self::me();

        if ($me !== null) {
            Outcome::run(fn () => $change($me), $success);
        }
    }

    private static function me(): ?Membership
    {
        return app(ClientAccess::class)->current();
    }
}
