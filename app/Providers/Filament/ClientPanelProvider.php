<?php

namespace App\Providers\Filament;

use App\Auth\ActingOnBehalf;
use App\Auth\ClientAccess;
use App\Auth\PanelAccess;
use App\Branding\ContractBrand;
use App\Branding\SignInBrand;
use App\ContractEngine\ClientIdentity;
use App\ContractEngine\PersonAddresses;
use App\Filament\Auth\AuditedAppAuthentication;
use App\Filament\Auth\Login;
use App\Filament\Auth\RequestPasswordReset;
use App\Filament\Auth\ResetPassword;
use App\Filament\Auth\SetUpAuthenticator;
use App\Filament\Auth\SignedOutResponse;
use App\Filament\Client\Pages\AcceptTerms;
use App\Filament\Client\Pages\MyDetails;
use App\Filament\Client\Pages\PrivacyNotice;
use App\Filament\Client\Shell\PortalTopbar;
use App\Http\Controllers\ActingStopController;
use App\Http\Controllers\ShopMediaController;
use App\Http\Controllers\SignedOutController;
use App\Http\Middleware\ClientPanelAccess;
use App\Http\Middleware\RequireTermsAccepted;
use App\Http\Middleware\UsePanelGuard;
use App\Orders\OrderingWindow;
use App\Support\ContractContext;
use App\Support\FeatureManifests;
use App\Support\ShellTheme;
use Filament\Auth\Http\Responses\Contracts\LogoutResponse;
use Filament\FontProviders\LocalFontProvider;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\MenuItem;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Enums\Width;
use Filament\View\PanelsRenderHook;
use Illuminate\Auth\Events\Login as SignedIn;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

/**
 * The client portal: client admins and users on the `web` guard. Open to people with an active
 * membership in a live or ending contract (task 4B); ClientPanelAccess sets the contract context.
 */
class ClientPanelProvider extends PanelProvider
{
    public function boot(): void
    {
        // Both panels end sign-out on the "You were signed out" page (Figma 27:175).
        $this->app->bind(LogoutResponse::class, SignedOutResponse::class);

        // The session version at sign-in, so deactivation ends every session signed in before it.
        Event::listen(SignedIn::class, static function (SignedIn $login): void {
            if ($login->guard === 'web') {
                session()->put(ClientPanelAccess::SESSION_VERSION, (int) $login->user->getAttribute('session_version'));
            }
        });
    }

    /** The signed-in person's contract brand; the Southern Uniforms brand on pages before sign-in. */
    private function brand(): ContractBrand
    {
        return app(ContractContext::class)->has() ? ContractBrand::for(app(ContractContext::class)->contract()) : app(SignInBrand::class)->brand();
    }

    /** The logo address: the signed-in person's own, a signed keyed one on the branded sign-in page, or ours. */
    private function logoUrl(): string
    {
        $brand = $this->brand();

        if ($brand->logoPath === null) {
            return asset('images/brand/logo.png');
        }

        if (app(ContractContext::class)->has()) {
            return route('brand.logo', ['v' => substr(sha1($brand->logoPath), 0, 10)]);
        }

        $contract = app(SignInBrand::class)->contract();

        return ($contract === null ? null : app(SignInBrand::class)->logoUrl($contract)) ?? asset('images/brand/logo.png');
    }

    /** The contract's brand colours as CSS custom properties (every value is a checked #rrggbb), after sign-in only. */
    private function brandTokens(): string
    {
        if (! app(ContractContext::class)->has()) {
            return '';
        }

        $css = collect($this->brand()->tokens())->map(fn (string $value, string $name): string => "{$name}:{$value}")->implode(';');

        return '<style>:root{'.$css.'}</style>';
    }

    /** The help email people see in the account menu: the live version's help contact (the contract's own, or Southern Uniforms'). */
    private function helpEmail(): ?string
    {
        if (! app(ContractContext::class)->has()) {
            return null;
        }

        $email = app(ClientIdentity::class)->helpContact(app(ContractContext::class)->contract())['email'];

        return is_string($email) && filter_var($email, FILTER_VALIDATE_EMAIL) !== false ? $email : null;
    }

    /**
     * The rest of the help contact for the account menu: the phone, the hours and the note. Plain text; the menu escapes it.
     *
     * @return array{name: null, phone: string|null, hours: string|null, note: string|null}
     */
    private function helpDetails(): array
    {
        if (! app(ContractContext::class)->has()) {
            return ['name' => null, 'phone' => null, 'hours' => null, 'note' => null];
        }

        $help = app(ClientIdentity::class)->helpContact(app(ContractContext::class)->contract());

        return ['name' => null, 'phone' => $help['phone'], 'hours' => $help['hours'], 'note' => $help['note']];
    }

    /** The acting-as banner, or nothing when the person is signed in on their own. */
    private function actingBanner(): string
    {
        $banner = app(ActingOnBehalf::class)->banner();

        return $banner === null ? '' : view('filament.client.acting-banner', [
            ...$banner,
            'startedAt' => $banner['started'],
            'endsAt' => $banner['ends'],
            'warnMinutes' => ActingOnBehalf::WARN_MINUTES,
            'stopUrl' => route('filament.portal.acting-stop'),
        ])->render();
    }

    public function panel(Panel $panel): Panel
    {
        $features = $this->app->make(FeatureManifests::class);

        return $panel
            ->id(PanelAccess::CLIENT_PANEL)
            ->path('') // the site root: /login, /password-reset/...
            ->authGuard('web')
            // A page or resource whose model has no policy is denied, never allowed by default (ASVS 4.1.5).
            ->strictAuthorization()
            ->authPasswordBroker('users')
            ->brandName(fn (): string => $this->brand()->name)
            ->brandLogo(fn (): string => $this->logoUrl())
            ->brandLogoHeight('3rem')
            ->favicon(fn (): string => asset('images/brand/icon.png'))
            ->colors(ShellTheme::colors())
            ->font(ShellTheme::FONT, provider: LocalFontProvider::class)
            ->viteTheme(ShellTheme::PORTAL_THEME)
            // The portal has a top bar and no sidebar (Figma 26:7); PortalTopbar draws it.
            ->topNavigation()
            ->topbarLivewireComponent(PortalTopbar::class)
            ->maxContentWidth(Width::Full)
            ->login(Login::class)
            ->routes(fn () => Route::get('/signed-out', SignedOutController::class)->name('auth.signed-out'))
            // Each feature declares its own pages and resources in app/Features.
            ->pages(array_keys($features->clientPages()))
            ->authenticatedRoutes(function (): void {
                Route::get('/shop/media/{productId}/{mediaId}/{size?}', ShopMediaController::class)
                    ->whereNumber(['productId', 'mediaId'])->whereIn('size', ['small', 'medium', 'original'])->name('shop-media');
                Route::post('/acting/stop', ActingStopController::class)->name('acting-stop');
            })
            // Every client page, the terms and privacy pages included: it cannot be dismissed (R7).
            ->renderHook(PanelsRenderHook::BODY_START, fn (): string => $this->actingBanner())
            ->renderHook(PanelsRenderHook::HEAD_END, fn (): string => '<link rel="stylesheet" href="'.e(asset('css/storefront.css')).'?v=1">'.$this->brandTokens())
            ->renderHook(PanelsRenderHook::CONTENT_START, function (): string {
                $me = app(ClientAccess::class)->current();
                $notice = app(OrderingWindow::class)->banner();

                return ($notice === null ? '' : view('filament.client.contract-banner', $notice)->render())
                    .($me !== null && app(PersonAddresses::class)->needsAddress($me)
                        ? view('filament.client.address-banner', ['url' => MyDetails::getUrl()])->render()
                        : '');
            })
            // The brand panel and sign-in notes of Figma 27:205 and 27:258, for people who are not signed in.
            ->renderHook(PanelsRenderHook::SIMPLE_LAYOUT_START, fn (): string => filament()->auth()->check() ? '' : view('filament.auth.brand-panel', [
                'brand' => $this->brand(),
                'logoUrl' => $this->brand()->logoPath === null ? null : $this->logoUrl(),
            ])->render())
            ->renderHook(PanelsRenderHook::AUTH_LOGIN_FORM_AFTER, fn (): string => view('filament.auth.client-signin-note')->render())
            ->renderHook(PanelsRenderHook::AUTH_PASSWORD_RESET_REQUEST_FORM_AFTER, fn (): string => view('filament.auth.reset-note')->render())
            // Figma has no page footer: the terms, privacy notice and the contract's help contact live in the account menu.
            ->userMenuItems([
                'terms' => MenuItem::make()->label('Terms of use')->icon('heroicon-o-document-text')->url(fn (): string => AcceptTerms::getUrl()),
                'privacy' => MenuItem::make()->label('Privacy notice')->icon('heroicon-o-lock-closed')->url(fn (): string => PrivacyNotice::getUrl()),
                'help' => MenuItem::make()->label(fn (): string => 'Help: '.($this->helpEmail() ?? ''))->icon('heroicon-o-lifebuoy')
                    ->url(fn (): string => 'mailto:'.str_replace('%40', '@', rawurlencode((string) $this->helpEmail())))->visible(fn (): bool => $this->helpEmail() !== null),
                'helpPhone' => MenuItem::make()->label(fn (): string => 'Phone '.($this->helpDetails()['phone'] ?? ''))->icon('heroicon-o-phone')
                    ->url(fn (): string => 'tel:'.preg_replace('/[^0-9+]/', '', (string) $this->helpDetails()['phone']))->visible(fn (): bool => $this->helpDetails()['phone'] !== null),
                'helpNote' => MenuItem::make('helpNote')->label(fn (): string => (string) ($this->helpDetails()['note'] ?? 'Help note'))->icon('heroicon-o-chat-bubble-left-ellipsis')->visible(fn (): bool => $this->helpDetails()['note'] !== null),
                'helpFallback' => MenuItem::make('helpFallback')->label(ClientIdentity::FALLBACK_HELP)->icon('heroicon-o-lifebuoy')->visible(fn (): bool => app(ContractContext::class)->has() && $this->helpEmail() === null && $this->helpDetails()['phone'] === null),
                'helpHours' => MenuItem::make('helpHours')->label(fn (): string => 'Hours: '.($this->helpDetails()['hours'] ?? ''))->icon('heroicon-o-clock')->visible(fn (): bool => $this->helpDetails()['hours'] !== null),
            ])
            ->resources(array_keys($features->clientResources()))
            ->databaseNotifications()
            ->passwordReset(RequestPasswordReset::class, ResetPassword::class)
            ->multiFactorAuthentication(AuditedAppAuthentication::make()->recoverable(), SetUpAuthenticator::class, isRequired: true)
            ->middleware([UsePanelGuard::class], isPersistent: true)
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                VerifyCsrfToken::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                Authenticate::class,
                ClientPanelAccess::class,
                RequireTermsAccepted::class,
            ], isPersistent: true);
    }
}
