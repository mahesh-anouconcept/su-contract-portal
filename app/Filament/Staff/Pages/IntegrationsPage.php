<?php

namespace App\Filament\Staff\Pages;

use App\Auth\PanelAccess;
use App\Filament\Outcome;
use App\Settings\Integrations;
use App\Settings\ManageIntegrations;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Illuminate\Auth\Access\AuthorizationException;
use Lunar\Admin\Models\Staff;
use Override;
use SensitiveParameter;
use UnitEnum;

/**
 * Where the super admin sets Stripe and ShipStation credentials. A secret is write-only: the page
 * shows "set, ends …1234" and a field to replace it, and never sends the stored value to the
 * browser. Saving or clearing needs a fresh one-time code. All checks live in ManageIntegrations.
 */
class IntegrationsPage extends Page
{
    protected static ?string $slug = 'integrations';

    protected static ?string $title = 'Integrations';

    protected static string|UnitEnum|null $navigationGroup = 'Settings';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-key';

    protected static ?int $navigationSort = 90;

    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return PanelAccess::isActiveSuperAdmin($user);
    }

    #[Override]
    public function content(Schema $schema): Schema
    {
        $integrations = app(Integrations::class);

        return $schema->components([
            Section::make('Stripe')
                ->description('Card payments. A key saved here wins over the server file. Only test keys work outside the production site.')
                ->schema([
                    Text::make('Mode: '.$integrations->stripeMode()),
                    Text::make('Publishable key: '.($integrations->get('stripe.publishable_key') ?? 'not set').$this->source($integrations, 'stripe.publishable_key')),
                    Text::make('Secret key: '.$this->hint($integrations, 'stripe.secret_key')),
                    Text::make('Webhook signing secret: '.$this->hint($integrations, 'stripe.webhook_secret')),
                ]),
            Section::make('ShipStation')
                ->description('Shipping. Use a ShipStation test store only: ShipStation has no sandbox. Orders wait until the key, secret and store id are saved.')
                ->schema([
                    Text::make('API key: '.$this->hint($integrations, 'shipstation.api_key')),
                    Text::make('API secret: '.$this->hint($integrations, 'shipstation.api_secret')),
                    Text::make('Store id: '.($integrations->get('shipstation.store_id') ?? 'not set')),
                    Text::make('Webhook address: '.($integrations->has('shipstation.webhook_token') ? 'made, token ends …'.$integrations->endsWith('shipstation.webhook_token') : 'not made yet')),
                ]),
        ]);
    }

    /** @return list<Action> */
    protected function getHeaderActions(): array
    {
        return [
            $this->stripeAction(),
            $this->testAction(),
            $this->shipStationAction(),
            $this->shipStationTokenAction(),
            $this->clearAction('stripe', 'Clear Stripe'),
            $this->clearAction('shipstation', 'Clear ShipStation'),
        ];
    }

    private function stripeAction(): Action
    {
        return Action::make('stripe')->label('Stripe settings')->icon('heroicon-m-credit-card')
            ->modalWidth(Width::Large)
            ->fillForm(fn (): array => [
                'mode' => app(Integrations::class)->stripeMode(),
                'publishable_key' => app(Integrations::class)->get('stripe.publishable_key'),
            ])
            ->schema([
                Select::make('mode')->label('Mode')->required()->options(['test' => 'Test', 'live' => 'Live (production site only)']),
                TextInput::make('publishable_key')->label('Publishable key')->helperText('Starts with pk_test_ or pk_live_. This key is public.')->maxLength(255),
                $this->secretField('secret_key', 'Replace secret key', 'stripe.secret_key'),
                $this->secretField('webhook_secret', 'Replace webhook signing secret', 'stripe.webhook_secret'),
                Outcome::codeField(fn (): bool => true),
            ])
            ->action(fn (#[SensitiveParameter] array $data) => Outcome::run(
                fn () => app(ManageIntegrations::class)->save('stripe', $data, $data['code'] ?? null, self::actor()),
                'Stripe settings saved',
            ));
    }

    private function shipStationAction(): Action
    {
        return Action::make('shipstation')->label('ShipStation settings')->icon('heroicon-m-truck')
            ->modalWidth(Width::Large)
            ->schema([
                $this->secretField('api_key', 'Replace API key', 'shipstation.api_key'),
                $this->secretField('api_secret', 'Replace API secret', 'shipstation.api_secret'),
                TextInput::make('store_id')->label('Store id (a test store)')->helperText('The number of the ShipStation store orders go to.')->maxLength(12),
                Outcome::codeField(fn (): bool => true),
            ])
            ->fillForm(fn (): array => ['store_id' => app(Integrations::class)->get('shipstation.store_id')])
            ->action(fn (#[SensitiveParameter] array $data) => Outcome::run(
                fn () => app(ManageIntegrations::class)->save('shipstation', $data, $data['code'] ?? null, self::actor()),
                'ShipStation settings saved',
            ));
    }

    /** Makes a new random webhook token. The address with the token is shown once, here, and never stored in the clear. */
    private function shipStationTokenAction(): Action
    {
        return Action::make('shipstationToken')->label('New ShipStation webhook address')->icon('heroicon-m-link')->color('gray')
            ->modalWidth(Width::Large)
            ->modalDescription('Makes a new secret address for ShipStation to call. The old address stops working at once. You see the new address once.')
            ->schema([Outcome::codeField(fn (): bool => true)])
            ->action(function (#[SensitiveParameter] array $data): void {
                $token = null;

                Outcome::run(function () use (&$token, $data): void {
                    $token = app(ManageIntegrations::class)->regenerateShipStationToken($data['code'] ?? null, self::actor());
                }, 'New webhook address made');

                if ($token !== null) {
                    Notification::make()->warning()->persistent()->title('Register this address in ShipStation now')
                        ->body(route('shipstation.webhook', ['token' => $token]).' (shown once; keep it secret)')->send();
                }
            });
    }

    private function testAction(): Action
    {
        return Action::make('testStripe')->label('Test Stripe connection')->icon('heroicon-m-signal')->color('gray')
            ->action(function (): void {
                $ok = false;
                $mode = '';

                Outcome::run(function () use (&$ok, &$mode): void {
                    $mode = app(ManageIntegrations::class)->testStripe(self::actor());
                    $ok = true;
                }, 'Connected');

                if ($ok) {
                    Notification::make()->success()->title('Stripe answered')->body("The key works and belongs to a {$mode} account.")->send();
                }
            });
    }

    private function clearAction(string $group, string $label): Action
    {
        return Action::make("clear_{$group}")->label($label)->icon('heroicon-m-trash')->color('danger')
            ->modalWidth(Width::Large)
            ->modalDescription('This removes the values saved here. The server file values, if any, apply again.')
            ->schema([Outcome::codeField(fn (): bool => true)])
            ->action(fn (#[SensitiveParameter] array $data) => Outcome::run(
                fn () => app(ManageIntegrations::class)->clear($group, $data['code'] ?? null, self::actor()),
                'Saved values cleared',
            ));
    }

    /** A write-only field. It starts empty; the hint says whether a value is set. */
    private function secretField(string $name, string $label, string $key): TextInput
    {
        return TextInput::make($name)->label($label)->password()->revealable(false)->autocomplete('off')->maxLength(255)
            ->helperText(fn (): string => $this->hint(app(Integrations::class), $key).'. Leave empty to keep it.');
    }

    private function hint(Integrations $integrations, string $key): string
    {
        $ends = $integrations->endsWith($key);

        return $ends === null ? 'not set' : "set, ends …{$ends}".$this->source($integrations, $key);
    }

    private function source(Integrations $integrations, string $key): string
    {
        return $integrations->source($key) === 'server' ? ' (from the server file)' : '';
    }

    private static function actor(): Staff
    {
        $staff = Filament::auth()->user();

        return $staff instanceof Staff ? $staff : throw new AuthorizationException('You don’t have permission to do that.');
    }
}
