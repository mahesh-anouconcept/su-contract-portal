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
 * R3a: ten contract pages (overview, versions, delivery and people's addresses, branding, accounts,
 * allowance set-up and people, emails, contract access) left the sidebar and are reached through the
 * contract hub. The fixture no longer lists them; ContractHubTest proves each is still reachable.
 */
it('lists the sidebar items (the ten Figma items plus the Contracts heading\'s pages) and keeps every other staff page one click away under Settings', function () {
    signedIn(superAdmin());

    $now = collect(sidebar())->flatten()->sort()->values()->all();
    $before = json_decode(file_get_contents(__DIR__.'/fixtures/staff-nav-routes.json'), true);
    $moved = ['/admin/allowances/requests', '/admin/business-details', '/admin/contract-catalogue', '/admin/dispatch', '/admin/integrations', '/admin/people-directory', '/admin/recycle-bin', '/admin/roles', '/admin/sizes-and-options', '/admin/staff'];
    $cards = collect(SettingsCards::visible())->map(fn (array $card): string => parse_url($card['url'], PHP_URL_PATH))->sort()->values()->all();

    expect($now)->toBe($before)
        ->and($cards)->toBe($moved);
});

it('shows only the four headings, in order, with the dashboard above them', function () {
    signedIn(superAdmin());

    $groups = sidebar();

    expect(array_keys($groups))->toBe(['', ...ShellTheme::STAFF_GROUPS])
        ->and($groups[''])->toBe(['/admin/dashboard']);
});

it('puts the work screens under Work, the contract pages under a Contracts heading, products under Manage, and settings under Admin', function () {
    signedIn(superAdmin());

    $groups = sidebar();

    expect($groups['Work'])->toBe(['/admin/order-desk', '/admin/order-approvals', '/admin/returns-desk', '/admin/invoices'])
        ->and($groups['Contracts'])->toBe(['/admin/contracts', '/admin/contracts/templates', '/admin/contracts/field-groups', '/admin/contracts/relationships'])
        ->and($groups['Manage'])->toBe(['/admin/catalogue-products', '/admin/reports'])
        ->and($groups['Admin'])->toBe(['/admin/activity', '/admin/settings']);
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
