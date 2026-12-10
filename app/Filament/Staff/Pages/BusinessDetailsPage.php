<?php

namespace App\Filament\Staff\Pages;

use App\Allowances\StaffActor;
use App\Filament\Outcome;
use App\Invoicing\BusinessDetailsStore;
use App\Models\BusinessDetails;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Pages\Page;
use Filament\Support\Enums\Width;
use Illuminate\Auth\Access\AuthorizationException;
use Lunar\Admin\Models\Staff;
use UnitEnum;

/**
 * Southern Uniforms' own details, printed on every tax invoice: legal name, ABN, address, email,
 * phone and how to pay. The super admin, or a person holding `Update:BusinessDetails`, may change
 * them. An invoice already sent keeps the copy it was sent with. All checks live in BusinessDetailsStore.
 */
class BusinessDetailsPage extends Page
{
    use ChecksDeskAccess;

    protected static ?string $slug = 'business-details';

    protected static ?string $title = 'Business details';

    protected static string|UnitEnum|null $navigationGroup = 'Settings';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-building-office-2';

    protected static ?int $navigationSort = 85;

    protected string $view = 'filament.staff.pages.business-details';

    public static function canAccess(): bool
    {
        return StaffActor::allows(Filament::auth()->user(), BusinessDetailsStore::PERMISSION);
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        return ['details' => BusinessDetails::query()->first()];
    }

    /** @return list<Action> */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('edit')->label('Change business details')->icon('heroicon-m-pencil-square')->modalWidth(Width::Large)
                ->fillForm(fn (): array => BusinessDetails::query()->first()?->only(['legal_name', 'abn', 'address', 'email', 'phone', 'payment_details']) ?? [])
                ->schema([
                    TextInput::make('legal_name')->label('Legal name')->required()->maxLength(150),
                    TextInput::make('abn')->label('ABN')->required()->helperText('11 digits.')->maxLength(14),
                    Textarea::make('address')->label('Address')->required()->maxLength(300),
                    TextInput::make('email')->label('Email')->email()->required()->maxLength(150),
                    TextInput::make('phone')->label('Phone')->tel()->maxLength(30),
                    Textarea::make('payment_details')->label('How to pay (printed on invoices)')->maxLength(500),
                ])
                ->action(fn (array $data) => Outcome::run(fn () => app(BusinessDetailsStore::class)->save($data, self::actor()), 'Business details saved')),
        ];
    }

    private static function actor(): Staff
    {
        $staff = Filament::auth()->user();

        return $staff instanceof Staff ? $staff : throw new AuthorizationException('You don’t have permission to do that.');
    }
}
