<?php

namespace App\Lunar;

use App\Auth\PanelAccess;
use App\Auth\RestoreGrants;
use App\Auth\StaffRoles;
use App\Auth\SuperAdminFloor;
use App\Filament\Auth\AuditedAppAuthentication;
use App\Filament\Auth\Login;
use App\Filament\Auth\RequestPasswordReset;
use App\Filament\Auth\ResetPassword;
use App\Filament\Auth\SetUpAuthenticator;
use App\Filament\Staff\Navigation\StaffNavigation;
use App\Filament\Staff\Pages\ActingSessionRecord;
use App\Filament\Staff\Pages\ContractHub;
use App\Filament\Staff\Pages\InvoiceRecord;
use App\Filament\Staff\Pages\OrderBatchRecord;
use App\Filament\Staff\Pages\OrderDeskRecord;
use App\Filament\Staff\Pages\OrderPackingSlip;
use App\Filament\Staff\Pages\PersonRecord;
use App\Filament\Staff\Pages\ProductOptionsPage;
use App\Filament\Staff\Pages\ReturnRecord;
use App\Filament\Staff\Search\StaffSearchProvider;
use App\Filament\Staff\Support\ContractArea;
use App\Http\Controllers\OldSignInAddressController;
use App\Http\Controllers\SignedOutController;
use App\Http\Middleware\RedirectOldContractIds;
use App\Http\Middleware\UsePanelGuard;
use App\Lunar\Console\MakePanelUser;
use App\Lunar\Http\StaffPanelAccess;
use App\Lunar\Models\Media;
use App\Lunar\Models\Product;
use App\Lunar\Models\ProductVariant;
use App\Lunar\Staff\OptionWrites;
use App\Models\Permission;
use App\Models\Role;
use App\Policies\ClosedLunarResourcePolicy;
use App\Policies\MediaPolicy;
use App\Policies\ProductPolicy;
use App\Policies\ProductVariantPolicy;
use App\Policies\RolePolicy;
use App\Policies\StaffPolicy;
use App\Support\FeatureManifests;
use App\Support\ShellTheme;
use BezhanSalleh\FilamentShield\Commands\GenerateCommand;
use BezhanSalleh\FilamentShield\Commands\InstallCommand;
use BezhanSalleh\FilamentShield\Commands\PublishCommand;
use BezhanSalleh\FilamentShield\Commands\SetupCommand;
use BezhanSalleh\FilamentShield\Commands\SuperAdminCommand;
use BezhanSalleh\FilamentShield\FilamentShieldPlugin;
use Filament\Commands\MakeUserCommand;
use Filament\Enums\ThemeMode;
use Filament\FontProviders\LocalFontProvider;
use Filament\Navigation\NavigationBuilder;
use Filament\Panel;
use Filament\View\PanelsRenderHook;
use Illuminate\Auth\Events\Login as SignedIn;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Http\Kernel;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use LogicException;
use Lunar\Admin\Filament\Pages\Dashboard;
use Lunar\Admin\LunarPanelProvider;
use Lunar\Admin\Models\Staff;
use Lunar\Admin\Support\Facades\LunarPanel;
use Spatie\Permission\Events\PermissionAttached;
use Spatie\Permission\Events\PermissionDetached;
use Spatie\Permission\Events\RoleAttached;
use Spatie\Permission\Events\RoleDetached;
use Spatie\Permission\Models\Permission as SpatiePermission;
use Spatie\Permission\Models\Role as SpatieRole;

final class LunarPanelServiceProvider extends LunarPanelProvider
{
    /**
     * Lunar's own permission names (its resources' canAccess() checks), mapped to Shield's scheme.
     * Each is allowed only when the person holds every listed Shield permission. None of those
     * exist until a later task audits and opens the resource, so every Lunar resource stays hidden.
     */
    public const LUNAR_PERMISSION_MAP = [
        'settings' => ['ViewAny:Activity', 'ViewAny:ProductOption', 'ViewAny:Tag'],
        'settings:core' => ['ViewAny:Channel', 'ViewAny:Currency', 'ViewAny:CustomerGroup', 'ViewAny:Language', 'ViewAny:TaxClass', 'ViewAny:TaxRate', 'ViewAny:TaxZone'],
        'settings:manage-staff' => ['ViewAny:Staff', 'Update:Staff'],
        'settings:manage-attributes' => ['ViewAny:AttributeGroup'],
        'catalog:manage-products' => ['ViewAny:Product', 'ViewAny:Brand', 'ViewAny:ProductType', 'ViewAny:ProductVariant'],
        'catalog:manage-collections' => ['ViewAny:Collection', 'ViewAny:CollectionGroup'],
        'sales:manage-orders' => ['ViewAny:Order'],
        'sales:manage-customers' => ['ViewAny:Customer'],
        'sales:manage-discounts' => ['ViewAny:Discount'],
    ];

    /** Abilities that a stored permission must never grant (Spatie's Gate::before would honour one). */
    public const RESERVED_ABILITIES = [
        'access-lunar-staff-panel',
        'write-lunar-catalogue',
        'restore.any',
        'settings',
        'settings:core',
        'settings:manage-staff',
        'settings:manage-attributes',
        'catalog:manage-products',
        'catalog:manage-collections',
        'sales:manage-orders',
        'sales:manage-customers',
        'sales:manage-discounts',
    ];

    public function register(): void
    {
        // A record's id in a contract address is a whole number, so `/people/addresses` is never read as a person.
        foreach (['orderId', 'batchId', 'invoiceId', 'returnId', 'personId', 'sessionId'] as $record) {
            Route::pattern($record, '[0-9]+');
        }

        parent::register();

        // Lunar's panel without its own staff screens: staff and roles are ours, audited.
        $this->app->scoped('lunar-panel', fn (): PanelManager => new PanelManager);

        $this->app->bind(MakeUserCommand::class, MakePanelUser::class);

        LunarPanel::extensions([Dashboard::class => LockedDashboard::class, StaffDashboard::class => LockedDashboard::class]);

        LunarPanel::panel(fn (Panel $panel): Panel => $panel
            ->path('admin') // readable URLs; the panel id and route names stay `lunar`
            ->brandName('Southern Uniforms')
            ->brandLogo(fn (): string => asset('images/brand/logo.png'))
            ->darkModeBrandLogo(null)
            ->brandLogoHeight('3rem')
            ->favicon(fn (): string => asset('images/brand/icon.png'))
            ->colors(ShellTheme::colors())
            ->font(ShellTheme::FONT, provider: LocalFontProvider::class)
            ->viteTheme(ShellTheme::STAFF_THEME)
            // Figma staff shell (13:2): a 248 px sidebar with the brand block on top and fixed group headings.
            ->sidebarWidth('15.5rem')
            ->sidebarCollapsibleOnDesktop(false)
            ->collapsibleNavigationGroups(false)
            // Figma 26:8: the brand sits above the one-card pages (sign-in, password reset, authenticator), and sign-in names the next step.
            ->renderHook(PanelsRenderHook::SIMPLE_LAYOUT_START, fn (): string => view('filament.staff.auth-brand')->render())
            ->renderHook(PanelsRenderHook::AUTH_LOGIN_FORM_AFTER, fn (): string => view('filament.staff.auth-next-step')->render())
            ->renderHook(PanelsRenderHook::AUTH_PASSWORD_RESET_REQUEST_FORM_AFTER, fn (): string => view('filament.auth.reset-note')->render())
            ->renderHook(PanelsRenderHook::PAGE_START, fn (): string => view('filament.staff.products-tabs')->render())
            ->renderHook(PanelsRenderHook::PAGE_START, fn (): string => ContractArea::recordHeader('orders'), scopes: [OrderDeskRecord::class, OrderBatchRecord::class, OrderPackingSlip::class, ReturnRecord::class])
            ->renderHook(PanelsRenderHook::PAGE_START, fn (): string => ContractArea::recordHeader('invoices'), scopes: [InvoiceRecord::class])
            ->renderHook(PanelsRenderHook::PAGE_START, fn (): string => ContractArea::recordHeader('people'), scopes: [PersonRecord::class, ActingSessionRecord::class])
            ->renderHook(PanelsRenderHook::SIDEBAR_START, fn (): string => view('filament.staff.sidebar-brand')->render())
            ->renderHook(PanelsRenderHook::SIDEBAR_NAV_END, fn (): string => view('filament.staff.sidebar-pins')->render())
            ->renderHook(PanelsRenderHook::SIDEBAR_FOOTER, fn (): string => view('filament.staff.sidebar-preview')->render())
            ->defaultAvatarProvider(InitialsAvatarProvider::class)
            // Lunar turns the top bar off; the Figma shell has one (breadcrumb, bell and profile) beside the sidebar.
            ->topbar()
            ->renderHook(PanelsRenderHook::GLOBAL_SEARCH_AFTER, fn (): string => view('filament.staff.topbar-help')->render())
            ->renderHook(PanelsRenderHook::TOPBAR_LOGO_AFTER, fn (): string => view('filament.staff.breadcrumb')->render())
            ->defaultThemeMode(ThemeMode::Light)
            // The sidebar headings, in order (Figma 21:2). The dashboard sits above them.
            ->navigationGroups(ShellTheme::STAFF_GROUPS)
            // The sidebar itself is built in one place, to the Figma list (App\Filament\Staff\Navigation).
            ->navigation(fn (NavigationBuilder $builder): NavigationBuilder => StaffNavigation::build($builder))
            // The bell. Notices come through the cron-run queue, so a short poll is enough.
            ->databaseNotifications()
            ->databaseNotificationsPolling('30s')
            // The top bar search (Figma "Search orders, people, products…", ⌘K). It reads through the staff readers,
            // never a resource's own query, so results stay inside the person's contracts and permissions.
            ->globalSearch(StaffSearchProvider::class)
            ->globalSearchKeyBindings(['command+k', 'ctrl+k'])
            ->globalSearchFieldSuffix(fn (): string => '⌘K')
            ->globalSearchDebounce('400ms')
            // Sign-in is Filament's login page at the panel root, /admin; the dashboard is /admin/dashboard.
            // /admin/login (the old address) permanently redirects to /admin.
            ->login(Login::class)
            ->loginRouteSlug('/')
            ->routes(function (): void {
                Route::get('/login', OldSignInAddressController::class)->name('auth.login-old');
                Route::get('/signed-out', SignedOutController::class)->name('auth.signed-out');
            })
            ->homeUrl(fn (): string => route('filament.'.PanelAccess::STAFF_PANEL.'.pages.dashboard'))
            ->authenticatedRoutes(function (): void {
                ContractHub::registerOldAddress();
                ContractArea::registerOldAddresses();
                Route::get('/contracts/{contract}/orders/batches/{batchId}/packing-slip', OrderPackingSlip::class)->name('pages.order-packing-slip-batch');
                Route::get('/sizes-and-options', ProductOptionsPage::class)->name('pages.old.sizes-and-options');
            })
            ->passwordReset(RequestPasswordReset::class, ResetPassword::class)
            ->authPasswordBroker('staff')
            ->registration(null)
            ->profile(null)
            ->multiFactorAuthentication(AuditedAppAuthentication::make()->recoverable(), SetUpAuthenticator::class, isRequired: true)
            // A resource or page whose model has no policy is denied, never allowed by default.
            ->strictAuthorization()
            // Each feature declares its own pages and resources in app/Features.
            ->resources(array_keys($this->app->make(FeatureManifests::class)->staffResources()))
            ->pages(array_keys($this->app->make(FeatureManifests::class)->staffPages()))
            ->plugin(FilamentShieldPlugin::make()
                ->navigationGroup('Admin')
                ->navigationLabel('Roles')
                ->navigationIcon('heroicon-o-shield-check')
                ->navigationSort(6)
                ->modelLabel('role')
                ->pluralModelLabel('roles')
                ->globallySearchable(false))
            ->middleware([UsePanelGuard::class], isPersistent: true)
            ->authMiddleware([StaffPanelAccess::class, 'can:access-lunar-staff-panel', RedirectOldContractIds::class], isPersistent: true))
            ->register();
    }

    public function boot(): void
    {
        parent::boot();

        $this->callAfterResolving(HttpKernel::class, function (Kernel $kernel): void {
            $kernel->prependToMiddlewarePriority(UsePanelGuard::class);
        });

        // Lunar logs every changed Staff attribute to its activity log; credentials must never be logged.
        Staff::addActivitylogExcept(['password', 'remember_token', 'app_authentication_secret', 'app_authentication_recovery_codes']);

        Gate::policy(Staff::class, StaffPolicy::class);
        Gate::policy(Role::class, RolePolicy::class);

        foreach (PanelManager::getResources() as $resource) {
            Gate::policy($resource::getModel(), ClosedLunarResourcePolicy::class);
        }

        // The reopened catalogue screens (task 18) have their own policies; every other Lunar model stays closed.
        Gate::policy(Product::class, ProductPolicy::class);
        Gate::policy(ProductVariant::class, ProductVariantPolicy::class);
        Gate::policy(Media::class, MediaPolicy::class);

        $this->guardRoleWrites();
        $this->guardSuperAdminFloor();

        // The session remembers the person's session version; deactivation advances it (StaffPanelAccess).
        Event::listen(SignedIn::class, static function (SignedIn $login): void {
            if ($login->guard === StaffRoles::GUARD) {
                session()->put(StaffPanelAccess::SESSION_VERSION, (int) $login->user->getAttribute('session_version'));
            }
        });
        self::prohibitShieldCommands($this->app->runningUnitTests(), $this->app->isProduction());
    }

    /** @param array<class-string> $commands */
    public function commands($commands): void
    {
        // The vendor provider only registers lunar:create-admin.
    }

    /**
     * Shield commands that would create a gate-bypassing super admin, reset roles outside our
     * audited action or regenerate the committed policies. shield:super-admin and shield:setup are
     * refused outside tests, the generators in production. (shield:seeder has no off switch, so
     * App\Console\Commands\RefuseShieldSeeder replaces it everywhere.)
     */
    public static function prohibitShieldCommands(bool $runningTests, bool $production): void
    {
        SuperAdminCommand::prohibit(! $runningTests);
        SetupCommand::prohibit(! $runningTests);
        GenerateCommand::prohibit($production);
        InstallCommand::prohibit($production);
        PublishCommand::prohibit($production);
    }

    protected function registerPermissionManifest(): void
    {
        // Replaces Lunar's Gate::after, which let the `admin` column or any stored Lunar name through.
        Gate::define('access-lunar-staff-panel', static fn (mixed $user): bool => PanelAccess::isActiveStaff($user));
        // Global option writes (sizes, colours): active staff with MFA holding the action-only permission.
        // The ability stays reserved, so no stored permission can carry the name. The record is the
        // option or value being written; the permission does not depend on it.
        Gate::define('write-lunar-catalogue', static fn (mixed $user, mixed $record = null): bool => PanelAccess::isActiveStaffWithMfa($user)
            && $user->can(OptionWrites::VALUES_PERMISSION));
        Gate::define('restore.any', static fn (mixed $user): bool => RestoreGrants::allows($user));

        foreach (self::LUNAR_PERMISSION_MAP as $lunarName => $required) {
            Gate::define($lunarName, static fn (mixed $user): bool => PanelAccess::isActiveStaffWithMfa($user)
                && collect($required)->every(fn (string $permission): bool => $user->can($permission)));
        }
    }

    protected function registerStateListeners(): void
    {
        // Lunar seeds its own `admin` and `staff` roles and permissions on every migrate. Staff roles
        // are seeded by `php artisan staff:seed-roles`, through the audited StaffRoles action.
    }

    /** Role and permission pivots change only inside StaffRoles, which audits them. */
    private function guardRoleWrites(): void
    {
        // Spatie's base classes are not audited: only our subclasses may write roles and permissions.
        foreach ([SpatieRole::class => Role::class, SpatiePermission::class => Permission::class] as $base => $ours) {
            foreach (['saving', 'deleting'] as $event) {
                Event::listen("eloquent.{$event}: {$base}", static function (object $model) use ($ours): void {
                    if (! $model instanceof $ours) {
                        throw new LogicException('Write '.$model::class.' records through '.$ours.' so they are audited.');
                    }
                });
            }
        }

        Event::listen([RoleAttached::class, RoleDetached::class, PermissionAttached::class, PermissionDetached::class], static function (): void {
            if (! StaffRoles::isWriting()) {
                throw new LogicException('Roles and permissions change only through App\Auth\StaffRoles, which audits them.');
            }
        });
    }

    /** Every write that can make a super admin stop counting checks the two-super-admin floor first. */
    private function guardSuperAdminFloor(): void
    {
        // A readable refusal first; the database trigger enforces the floor under its lock.
        Staff::updating(static fn (Staff $staff) => SuperAdminFloor::precheck($staff, deleting: false));
        Staff::deleting(static fn (Staff $staff) => SuperAdminFloor::precheck($staff, deleting: true));
    }
}
