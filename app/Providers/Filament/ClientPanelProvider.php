<?php

namespace App\Providers\Filament;

use App\Auth\ClientAccess;
use App\Auth\PanelAccess;
use App\Branding\ContractBrand;
use App\Branding\SignInBrand;
use App\ContractEngine\ContractSnapshot;
use App\ContractEngine\ContractVersions;
use App\ContractEngine\PersonAddresses;
use App\Filament\Auth\AuditedAppAuthentication;
use App\Filament\Auth\Login;
use App\Filament\Auth\RequestPasswordReset;
use App\Filament\Auth\ResetPassword;
use App\Filament\Client\Pages\AcceptTerms;
use App\Filament\Client\Pages\BulkOrder;
use App\Filament\Client\Pages\CartPage;
use App\Filament\Client\Pages\CheckoutPage;
use App\Filament\Client\Pages\EmailSettingsPage;
use App\Filament\Client\Pages\MyAllowance;
use App\Filament\Client\Pages\MyDetails;
use App\Filament\Client\Pages\MyOrders;
use App\Filament\Client\Pages\OrderApprovalsInbox;
use App\Filament\Client\Pages\OrderConfirmationPage;
use App\Filament\Client\Pages\PrivacyNotice;
use App\Filament\Client\Pages\ProductPage;
use App\Filament\Client\Pages\RecycleBinPage;
use App\Filament\Client\Pages\Shop;
use App\Filament\Client\Pages\SpendSummary;
use App\Filament\Client\Pages\TeamAllowances;
use App\Filament\Client\Pages\TeamOrders;
use App\Filament\Client\Resources\People\PeopleResource;
use App\Filament\Client\Resources\Roles\ClientRoleResource;
use App\Http\Controllers\ShopMediaController;
use App\Http\Middleware\ClientPanelAccess;
use App\Http\Middleware\RequireTermsAccepted;
use App\Http\Middleware\UsePanelGuard;
use App\Support\ContractContext;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Panel;
use Filament\PanelProvider;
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

    public function panel(Panel $panel): Panel
    {
        return $panel
            ->id(PanelAccess::CLIENT_PANEL)
            ->path('') // the site root: /login, /password-reset/...
            ->authGuard('web')
            ->authPasswordBroker('users')
            ->brandName(fn (): string => $this->brand()->name)
            ->brandLogo(fn (): string => $this->logoUrl())
            ->brandLogoHeight('3rem')
            ->favicon(fn (): string => asset('images/brand/icon.png'))
            ->colors(['primary' => '#242256'])
            ->login(Login::class)
            ->pages([Shop::class, ProductPage::class, CartPage::class, CheckoutPage::class, OrderConfirmationPage::class, AcceptTerms::class, PrivacyNotice::class, MyAllowance::class, MyOrders::class, BulkOrder::class, TeamOrders::class, TeamAllowances::class, SpendSummary::class, OrderApprovalsInbox::class, MyDetails::class, EmailSettingsPage::class, RecycleBinPage::class])
            ->authenticatedRoutes(function (): void {
                Route::get('/shop/media/{productId}/{mediaId}/{size?}', ShopMediaController::class)
                    ->whereNumber(['productId', 'mediaId'])->whereIn('size', ['small', 'medium', 'original'])->name('shop-media');
            })
            ->renderHook(PanelsRenderHook::HEAD_END, fn (): string => '<link rel="stylesheet" href="'.e(asset('css/storefront.css')).'?v=1">')
            ->renderHook(PanelsRenderHook::FOOTER, function (): string {
                if (! app(ContractContext::class)->has()) {
                    return ''; // sign-in and password pages have no contract
                }

                $version = app(ContractVersions::class)->live();

                // The contract's own brand help (task 7) is shown by the brand footer; the version's help block is the fallback.
                return view('filament.client.help-footer', [
                    'help' => $version === null ? null : ContractSnapshot::helpContact($version->snapshot),
                    'brandHasHelp' => $this->brand()->hasHelp(),
                    'termsUrl' => AcceptTerms::getUrl(),
                    'privacyUrl' => PrivacyNotice::getUrl(),
                ])->render();
            })
            ->renderHook(PanelsRenderHook::CONTENT_START, function (): string {
                $me = app(ClientAccess::class)->current();

                return $me !== null && app(PersonAddresses::class)->needsAddress($me)
                    ? view('filament.client.address-banner', ['url' => MyDetails::getUrl()])->render()
                    : '';
            })
            ->renderHook(PanelsRenderHook::FOOTER, fn (): string => view('filament.client.brand-footer', ['brand' => $this->brand()])->render())
            ->resources([PeopleResource::class, ClientRoleResource::class])
            ->databaseNotifications()
            ->passwordReset(RequestPasswordReset::class, ResetPassword::class)
            ->multiFactorAuthentication(AuditedAppAuthentication::make()->recoverable(), isRequired: true)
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
