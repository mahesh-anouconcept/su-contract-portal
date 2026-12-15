<?php

use App\Auth\StaffRoles;
use App\Filament\Staff\Navigation\SettingsCards;
use App\Filament\Staff\Search\StaffSearchProvider;
use App\Support\ShellTheme;
use Filament\Enums\DatabaseNotificationsPosition;
use Filament\Facades\Filament;

beforeEach(function () {
    app(StaffRoles::class)->seedRoles();
    Filament::setCurrentPanel(Filament::getPanel('lunar'));
});

/** @return array<string, list<string>> sidebar heading (or '' for none) => item paths, for the signed-in person */
function sidebar(): array
{
    $groups = [];

    foreach (Filament::getNavigation() as $group) {
        foreach ($group->getItems() as $item) {
            $groups[(string) $group->getLabel()][] = parse_url($item->getUrl(), PHP_URL_PATH);
        }
    }

    return $groups;
}

/*
 * C10: anything about one contract lives inside the contract area (its tabs), anything about products inside Products.
 * The sidebar keeps Contracts, Products, the Work queues, Reports and Admin.
 */
it('lists the sidebar items, and keeps the Settings cards for the pages Settings still reaches', function () {
    signedIn(superAdmin());

    $now = collect(sidebar())->flatten()->sort()->values()->all();
    $expected = ['/admin/activity', '/admin/allowances/requests', '/admin/business-details', '/admin/catalogue-products', '/admin/contracts', '/admin/dashboard', '/admin/dispatch',
        '/admin/integrations', '/admin/invoices', '/admin/order-approvals', '/admin/order-desk', '/admin/people-directory', '/admin/recycle-bin', '/admin/reports', '/admin/returns-desk', '/admin/roles', '/admin/staff'];
    $cards = collect(SettingsCards::visible())->map(fn (array $card): string => parse_url($card['url'], PHP_URL_PATH))->sort()->values()->all();

    expect($now)->toBe($expected)
        ->and($cards)->toBe(['/admin/allowances/requests', '/admin/business-details', '/admin/dispatch', '/admin/integrations', '/admin/people-directory', '/admin/products/sizes-and-options', '/admin/recycle-bin', '/admin/roles', '/admin/staff']);
});

it('shows the Work and Admin headings, in order, with Home, Contracts, Products and Reports outside them', function () {
    signedIn(superAdmin());

    $groups = sidebar();

    expect(array_keys($groups))->toBe(['', ...ShellTheme::STAFF_GROUPS])
        ->and($groups[''])->toBe(['/admin/dashboard', '/admin/contracts', '/admin/catalogue-products', '/admin/reports']);
});

it('puts the cross-contract queues under Work and the admin pages under Admin, with no contract page loose', function () {
    signedIn(superAdmin());

    $groups = sidebar();

    expect($groups['Work'])->toBe(['/admin/order-desk', '/admin/order-approvals', '/admin/allowances/requests', '/admin/returns-desk', '/admin/invoices', '/admin/dispatch', '/admin/people-directory'])
        ->and($groups['Admin'])->toBe(['/admin/business-details', '/admin/integrations', '/admin/staff', '/admin/roles', '/admin/activity', '/admin/recycle-bin']);

    foreach (collect($groups)->flatten() as $path) {
        expect($path)->not->toContain('contract-catalogue')->not->toContain('/accounts')->not->toContain('allowances/setup')->not->toContain('sizes-and-options');
    }
});

it('hides what a role may not use and keeps no empty heading', function () {
    signedIn(staffWith(['ViewAny:Product']));

    $groups = sidebar();

    expect(collect($groups)->flatten()->all())->toContain('/admin/catalogue-products')
        ->not->toContain('/admin/staff', '/admin/integrations', '/admin/order-desk')
        ->and(array_keys($groups))->not->toContain('Admin');
});

it('puts a notification bell in the staff top bar and loads the theme on both panels', function () {
    signedIn(superAdmin());

    $this->get('/admin/dashboard')->assertOk()
        ->assertSee('filament.livewire.database-notifications', false)
        ->assertSee('/build/assets/theme-', false);

    expect(Filament::getPanel('lunar')->hasDatabaseNotifications())->toBeTrue()
        ->and(Filament::getPanel('lunar')->getViteTheme())->toBe(ShellTheme::STAFF_THEME)
        ->and(Filament::getPanel('portal')->getViteTheme())->toBe(ShellTheme::PORTAL_THEME)
        ->and(Filament::getPanel('lunar')->getGlobalSearchProvider())->toBeInstanceOf(StaffSearchProvider::class);
});

it('puts the breadcrumb, bell and profile in the staff top bar, with Southern Uniforms navy as the primary colour', function () {
    signedIn(superAdmin());

    $this->get('/admin/order-desk')->assertOk()
        ->assertSee('class="su-breadcrumb"', false)
        ->assertSeeInOrder(['Home', 'Work', 'Orders']);

    $panel = Filament::getPanel('lunar');

    expect($panel->hasTopbar())->toBeTrue()
        ->and($panel->getDatabaseNotificationsPosition())->toBe(DatabaseNotificationsPosition::Topbar)
        ->and(ShellTheme::PRIMARY[600])->toBe(ShellTheme::NAVY);
});
