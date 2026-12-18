<?php

use App\Filament\Staff\Search\StaffSearchProvider;
use App\Lunar\Http\StaffPanelAccess;
use App\Lunar\LockedDashboard;
use App\Lunar\LunarPanelServiceProvider;
use App\Lunar\StaffDashboard;
use App\Models\Permission;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Livewire\Mechanisms\HandleComponents\ComponentContext;
use Lunar\Admin\Filament\Pages\Dashboard;
use Lunar\Admin\Filament\Resources\ProductResource\Pages\ListProducts;
use Lunar\Admin\Models\Staff;
use Lunar\Models\Customer;

/** Posts a Livewire update for a component first rendered on the given panel page. */
function lunarLivewireUpdate(string $component, string $path): TestResponse
{
    $original = request();
    $panelRequest = Request::create(url($path));
    $route = Route::getRoutes()->match($panelRequest);
    $panelRequest->setRouteResolver(fn () => $route);
    app()->instance('request', $panelRequest);
    Filament::setCurrentPanel(Filament::getPanel('lunar'));

    try {
        $instance = Livewire::new($component);
        $context = new ComponentContext($instance);
        \Livewire\trigger('dehydrate', $instance, $context);
        $snapshot = Livewire::snapshot($instance, $context);
    } finally {
        app()->instance('request', $original);
        Filament::setCurrentPanel(null);
    }

    return test()->postJson(Livewire::getUpdateUri(), ['components' => [[
        'snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR),
        'updates' => [],
        'calls' => [],
    ]]], ['X-Livewire' => 'true']);
}

it('registers the staff panel with sign-in, password reset and required MFA, but no registration, profile, provisioning or PDF routes', function () {
    $panel = Filament::getPanel('lunar');

    expect($panel->getAuthGuard())->toBe('staff')
        ->and($panel->hasLogin())->toBeTrue()
        ->and($panel->hasPasswordReset())->toBeTrue()
        ->and($panel->getAuthPasswordBroker())->toBe('staff')
        ->and($panel->hasRegistration())->toBeFalse()
        ->and($panel->hasProfile())->toBeFalse()
        ->and($panel->isMultiFactorAuthenticationRequired())->toBeTrue()
        ->and(Route::has('lunar.pdf.download'))->toBeFalse()
        ->and(Artisan::all())->not->toHaveKey('lunar:create-admin')
        ->and(Artisan::all())->not->toHaveKey('lunar:install')
        ->and(Livewire::getPersistentMiddleware())->toContain(StaffPanelAccess::class);

    // No registration route exists; a signed-out visitor to the unknown address is sent to sign-in, like any real page (OWASP WSTG-INFO-04).
    expect(collect(Route::getRoutes()->getRoutes())->contains(fn ($route) => str_contains($route->uri(), 'register')))->toBeFalse();
    $this->get('/admin/register')->assertRedirect('/admin');
    $this->get('/admin/pdf/download')->assertRedirect('/admin');
});

it('sends guests and client users to the staff sign-in, and refuses their Livewire updates', function (string $identity) {
    if ($identity === 'client') {
        $this->actingAs(User::factory()->create(), 'web');
    }

    // The sign-in form is shown at /admin itself, never the dashboard.
    $this->get('/admin')->assertOk()->assertSee('Use your Southern Uniforms work account.');
    $this->get('/admin/products')->assertRedirect('/admin');
    $this->get('/admin/products/100/edit')->assertRedirect('/admin');
    lunarLivewireUpdate(ListProducts::class, '/admin/products')->assertUnauthorized();
})->with(['guest', 'client']);

it('refuses staff who are not active or hold no role, even a super admin', function (array $attributes, array $roles) {
    $staff = staffMember($attributes, roles: $roles);
    $this->actingAs($staff, 'staff');

    $this->get('/admin/dashboard')->assertForbidden();
    $this->get('/admin/products')->assertForbidden();
    $this->get('/admin/multi-factor-authentication/set-up')->assertForbidden();
    lunarLivewireUpdate(ListProducts::class, '/admin/products')->assertForbidden();
})->with([
    'no role' => [[], []],
    'pending super admin' => [['activated_at' => null], ['super_admin']],
    'deactivated super admin' => [['deactivated_at' => now()], ['super_admin']],
]);

it('sends an admin without MFA to set it up before anything else', function () {
    $this->actingAs(staffMember(mfa: false), 'staff');

    $this->get('/admin/dashboard')->assertRedirect('/admin/multi-factor-authentication/set-up');
    $this->get('/admin/products')->assertRedirect('/admin/multi-factor-authentication/set-up');
    $this->get('/admin/multi-factor-authentication/set-up')->assertOk();
    lunarLivewireUpdate(ListProducts::class, '/admin/products')->assertForbidden();
    lunarLivewireUpdate(StaffDashboard::class, '/admin/dashboard')->assertForbidden();
});

it('keeps every Lunar resource route locked and hidden, even for a super admin holding every permission', function () {
    $staff = staffMember(roles: ['super_admin']);
    $this->actingAs($staff, 'staff');

    $html = $this->get('/admin/dashboard')->assertOk()->getContent();
    expect($html)->not->toContain('/admin/products')->not->toContain('/admin/orders');
    $this->get('/admin/products')->assertForbidden();
    $this->get('/admin/products/100/edit')->assertForbidden();
    $this->get('/admin/orders')->assertForbidden();
    $this->get('/admin/activities')->assertForbidden();
    lunarLivewireUpdate(ListProducts::class, '/admin/products')->assertForbidden();

    // Task 11B: the only widget is our own home tiles, which read through the staff contract limit.
    expect((new Dashboard)->getWidgets())->toBe((new LockedDashboard)->getWidgets([]));
});

it('denies the panel gate to anyone but active staff holding a role', function () {
    expect(Gate::forUser(staffMember(roles: []))->allows('access-lunar-staff-panel'))->toBeFalse()
        ->and(Gate::forUser(staffMember(['activated_at' => null]))->allows('access-lunar-staff-panel'))->toBeFalse()
        ->and(Gate::forUser(staffMember(['deactivated_at' => now()]))->allows('access-lunar-staff-panel'))->toBeFalse()
        ->and(Gate::forUser(tap(staffMember())->delete())->allows('access-lunar-staff-panel'))->toBeFalse()
        ->and(Gate::forUser(User::factory()->create())->allows('access-lunar-staff-panel'))->toBeFalse()
        ->and(Gate::forUser(staffMember())->allows('access-lunar-staff-panel'))->toBeTrue();
});

it('refuses generic Filament staff provisioning', function () {
    expect(fn () => Artisan::call('make:filament-user', ['--panel' => 'lunar', '--no-interaction' => true]))
        ->toThrow(AuthorizationException::class);
    expect(Staff::count())->toBe(0);
});

it('refuses to store a permission that would open the locked panel through the gate', function (string $name) {
    expect(fn () => Permission::query()->create(['name' => $name, 'guard_name' => 'staff']))
        ->toThrow(LogicException::class, 'reserved');
})->with(LunarPanelServiceProvider::RESERVED_ABILITIES);

it('offers only the staff-scoped search, and only the signed-in person\'s own notification bell, that could read records from an allowed page', function () {
    $staff = staffMember(roles: ['super_admin']);
    Customer::factory()->create(['first_name' => 'Zebedee', 'last_name' => 'Zebedee']);
    $this->actingAs($staff, 'staff');

    $panel = Filament::getPanel('lunar');
    expect($panel->getGlobalSearchProvider())->toBeInstanceOf(StaffSearchProvider::class) // reads through the staff readers, never a resource query
        ->and($panel->hasDatabaseNotifications())->toBeTrue(); // the bell reads only the signed-in person's own notices

    foreach (['/admin/dashboard' => $staff, '/admin/multi-factor-authentication/set-up' => staffMember(mfa: false)] as $path => $viewer) {
        $this->flushSession();
        $this->actingAs($viewer, 'staff');
        $html = $this->get($path)->assertOk()->assertDontSee('Zebedee')->getContent();

        preg_match_all('/wire:snapshot="([^"]+)"/', (string) $html, $matches);
        $components = array_map(fn (string $snapshot): string => json_decode(html_entity_decode($snapshot), true)['memo']['name'], $matches[1]);

        // Flash notifications, the sidebar (menu labels only), the user menu (sign-out) and the page itself; nothing that searches records.
        expect(array_diff($components, ['filament.livewire.notifications', 'filament.livewire.database-notifications', 'filament.livewire.topbar', 'filament.livewire.sidebar', 'filament.livewire.simple-user-menu', 'lunar.admin.filament.pages.dashboard', 'app.lunar.staff-dashboard', 'app.filament.staff.widgets.staff-dashboard-header', 'app.filament.staff.widgets.kpi-cards', 'app.filament.staff.widgets.needs-attention', 'app.filament.staff.widgets.sales-by-contract-chart', 'app.filament.staff.widgets.contract-health', 'app.filament.staff.widgets.orders-by-contract', 'filament.livewire.global-search', 'app.filament.staff.widgets.who-paid', 'app.filament.staff.widgets.top-products', 'app.filament.staff.widgets.recent-activity', 'app.filament.auth.set-up-required-multi-factor-authentication', 'app.filament.auth.set-up-authenticator', 'filament.auth.multi-factor.pages.set-up-required-multi-factor-authentication']))->toBe([]);
    }
});
