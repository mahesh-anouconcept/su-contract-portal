<?php

namespace App\Filament\Staff\Pages;

use App\Auth\StaffContracts;
use App\Branding\ContractBrand;
use App\Branding\ContractBranding;
use App\Branding\SignInBrand;
use App\Filament\Outcome;
use App\Filament\Staff\Pages\Concerns\ShowsContractArea;
use App\Models\Contract;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\ColorPicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Illuminate\Http\UploadedFile;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Lunar\Admin\Models\Staff;
use UnitEnum;

/**
 * A contract's brand: display name, logo, colours and the help contact shown in its client
 * panel. Staff with "Change a contract's logo, colours, name and help contact" edit it;
 * App\Branding\ContractBranding checks the permission, colours, contrast and logo again.
 */
class ContractBrandPage extends Page
{
    use ShowsContractArea;
    use WorksInOneContract;

    protected static ?string $slug = 'contract-branding';

    protected static ?string $title = 'Contract branding';

    protected static string|UnitEnum|null $navigationGroup = 'Manage';

    /** Reached from the contract hub. */
    protected static bool $shouldRegisterNavigation = false;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-paint-brush';

    protected static ?int $navigationSort = 10;

    public static function canAccess(): bool
    {
        return self::permits(ContractBranding::VIEW_PERMISSION);
    }

    public function getSubheading(): ?string
    {
        return $this->contractId === null ? null : $this->contractName().': the logo, colours and help contact its people see.';
    }

    public function content(Schema $schema): Schema
    {
        $contract = $this->contractId === null ? null : Contract::query()->find($this->contractId);

        return $schema->components([
            $contract === null
                ? Text::make('No contracts yet. Create a contract first.')
                : View::make('filament.staff.contract-brand')->viewData([
                    'brand' => ContractBrand::for($contract),
                    'contractName' => $contract->name,
                    'logo' => ContractBrand::for($contract)->logoContents(),
                    'signInUrl' => self::permits(ContractBranding::PERMISSION) ? SignInBrand::signInUrl($contract) : null,
                ]),
        ]);
    }

    protected function getHeaderActions(): array
    {
        return [$this->editBrandAction(), $this->rotateKeyAction(), $this->chooseContractAction()];
    }

    private function rotateKeyAction(): Action
    {
        return Action::make('rotateKey')
            ->label('Create or reset sign-in link')
            ->icon('heroicon-m-key')
            ->color('gray')
            ->visible(fn (): bool => $this->contractId !== null)
            ->authorize(fn (): bool => self::permits(ContractBranding::PERMISSION))
            ->requiresConfirmation()
            ->modalDescription('This makes a new branded sign-in link. Every earlier link for this contract stops working.')
            ->action(function (): void {
                $by = Filament::auth()->user();

                if ($by instanceof Staff) {
                    Outcome::run(fn () => app(ContractBranding::class)->rotateEntryKey(Contract::query()->findOrFail($this->contractId), $by), 'Sign-in link created');
                }
            });
    }

    private function editBrandAction(): Action
    {
        return Action::make('editBrand')
            ->label('Edit branding')
            ->icon('heroicon-m-pencil-square')
            ->visible(fn (): bool => $this->contractId !== null)
            ->authorize(fn (): bool => self::permits(ContractBranding::PERMISSION))
            ->modalWidth(Width::Large)
            ->fillForm(function (): array {
                $contract = Contract::query()->findOrFail($this->contractId);

                return [
                    'brand_primary' => $contract->brand_primary, 'brand_accent' => $contract->brand_accent,
                    'brand_welcome_heading' => $contract->brand_welcome_heading, 'brand_welcome_message' => $contract->brand_welcome_message,
                ];
            })
            ->schema([
                ColorPicker::make('brand_primary')->label('Primary colour')->helperText('Buttons and links. White text on it must be easy to read.')->regex(ContractBrand::HEX),
                ColorPicker::make('brand_accent')->label('Accent colour (optional)')->regex(ContractBrand::HEX),
                FileUpload::make('logo')->label('Logo')->helperText('PNG, JPG or WebP. 400 pixels wide or more looks best. SVG is not accepted.')
                    ->image()->acceptedFileTypes(['image/png', 'image/jpeg', 'image/webp'])->maxSize(ContractBranding::MAX_KILOBYTES)
                    ->storeFiles(false),
                Toggle::make('remove_logo')->label('Remove the current logo'),
                TextInput::make('brand_welcome_heading')->label('Sign-in heading')->maxLength(80),
                TextInput::make('brand_welcome_message')->label('Sign-in message')->maxLength(200),
            ])
            ->action(function (array $data): void {
                $by = Filament::auth()->user();
                $logo = $data['logo'] ?? null;
                $logo = is_array($logo) ? (array_values($logo)[0] ?? null) : $logo;

                if ($by instanceof Staff) {
                    Outcome::run(fn () => app(ContractBranding::class)->save(
                        Contract::query()->findOrFail($this->contractId),
                        $data,
                        $logo instanceof TemporaryUploadedFile || $logo instanceof UploadedFile ? $logo : null,
                        $by,
                    ), 'Branding saved');
                }
            });
    }

    public static function getRoutePath(Panel $panel): string
    {
        return '/contracts/{contract}/branding';
    }

    protected function areaSection(): string
    {
        return 'edit';
    }

    protected function areaContract(): ?Contract
    {
        return $this->contractId === null ? null : StaffContracts::query()->find($this->contractId);
    }
}
