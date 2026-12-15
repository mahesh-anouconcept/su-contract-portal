<?php

use App\Auth\StaffPins;
use App\Filament\Staff\Navigation\SettingsCards;
use App\Filament\Staff\Navigation\SidebarExtras;
use App\Filament\Staff\Pages\ContractHub;
use App\Filament\Staff\Pages\SettingsHub;
use App\Filament\Staff\Search\StaffSearchProvider;
use App\Models\Contract;
use App\Models\StaffContractAccess;
use App\Models\StaffContractPin;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * Redesign R2b: the staff shell. Pinned contracts, the Settings hub, the top bar search and the sidebar counts all
 * read through the same contract limit and page permissions as the lists they open, in both directions, and for a
 * person limited to contract A, never contract B.
 */

beforeEach(function () {
    Cache::flush();
    $this->w = deskWorlds();
    $this->a = $this->w['a']['contract'];
    $this->b = $this->w['b']['contract'];
    usePanel('lunar');
    Filament::setCurrentPanel(Filament::getPanel('lunar'));
});

function sidebarLabels(): array
{
    return collect(Filament::getNavigation())->flatMap(fn ($group) => collect($group->getItems())->map(fn ($item): string => (string) $item->getLabel()))->all();
}

describe('pinned contracts', function () {
    it('lets staff pin and unpin a contract they may see, and audits both', function () {
        $staff = limitedStaff([], [$this->a]);
        signedIn($staff);

        app(StaffPins::class)->pin($staff, $this->a);
        app(StaffPins::class)->pin($staff, $this->a);

        expect(StaffContractPin::query()->count())->toBe(1)
            ->and(app(StaffPins::class)->contracts($staff)->pluck('id')->all())->toBe([$this->a->id])
            ->and(DB::table('audits')->where('auditable_type', (new StaffContractPin)->getMorphClass())->where('event', 'created')->count())->toBe(1);

        app(StaffPins::class)->unpin($staff, $this->a);

        expect(StaffContractPin::query()->count())->toBe(0)
            ->and(DB::table('audits')->where('auditable_type', (new StaffContractPin)->getMorphClass())->where('event', 'deleted')->count())->toBe(1);
    });

    it('refuses a pin on a contract the person may not see (two clients)', function () {
        $staff = limitedStaff([], [$this->a]);

        expect(fn () => app(StaffPins::class)->pin($staff, $this->b))->toThrow(AuthorizationException::class)
            ->and(StaffContractPin::query()->count())->toBe(0);
    });

    it('lists only pins the person still may see, and keeps pins private to each person', function () {
        $limited = limitedStaff([], [$this->a, $this->b]);
        $other = limitedStaff([], [$this->a, $this->b]);
        app(StaffPins::class)->pin($limited, $this->a);
        app(StaffPins::class)->pin($limited, $this->b);
        app(StaffPins::class)->pin($other, $this->b);

        expect(app(StaffPins::class)->contracts($limited)->pluck('id')->sort()->values()->all())->toBe(collect([$this->a->id, $this->b->id])->sort()->values()->all());

        // Contract B is taken away from the first person: its pin stays in the table but leaves the sidebar.
        StaffContractAccess::query()->where('staff_id', $limited->id)->where('contract_id', $this->b->id)->get()->each->delete();

        expect(app(StaffPins::class)->contracts($limited)->pluck('id')->all())->toBe([$this->a->id])
            ->and(app(StaffPins::class)->contracts($other)->pluck('id')->all())->toBe([$this->b->id]);

        signedIn($limited);
        expect(collect(SidebarExtras::pins())->pluck('name')->all())->not->toContain($this->b->name);
    });

    it('stops at the pin limit', function () {
        $staff = superAdmin();

        collect(range(1, StaffPins::LIMIT))->each(fn () => app(StaffPins::class)->pin($staff, Contract::factory()->create()));

        expect(fn () => app(StaffPins::class)->pin($staff, Contract::factory()->create()))->toThrow(AuthorizationException::class);
    });

    it('shows a star on the hub header that pins the open contract', function () {
        signedIn(superAdmin());

        $this->get(ContractHub::getUrl(['contract' => $this->a->slug]))->assertOk()->assertSee('Pin');
    });
});

describe('the Settings hub', function () {
    it('shows each card only to someone who may open that page (both directions)', function () {
        signedIn(staffWith(['Update:BusinessDetails']));
        expect(collect(SettingsCards::visible())->pluck('title')->all())->toBe(['Business details'])
            ->and(SettingsHub::canAccess())->toBeTrue();
        $this->get('/admin/settings')->assertOk()->assertSee('Business details')->assertDontSee('Integrations')->assertDontSee('Recycle bin');

        $this->flushSession();
        signedIn(superAdmin());
        expect(collect(SettingsCards::visible())->pluck('title')->all())->toContain('Dispatch', 'People directory', 'Allowance requests', 'Sizes and options', 'Recycle bin', 'Business details', 'Integrations', 'Staff', 'Roles');
    });

    it('refuses the hub to someone who may open none of its pages', function () {
        signedIn(staffWith(['ViewAny:OrderDetail']));

        expect(SettingsHub::canAccess())->toBeFalse();
        $this->get('/admin/settings')->assertForbidden();
        expect(sidebarLabels())->not->toContain('Settings');
    });
});

describe('the sidebar', function () {
    it('lists the sidebar items: Contracts and Products, the Work queues, Reports and Admin', function () {
        signedIn(superAdmin());

        expect(sidebarLabels())->toBe(['Home', 'Contracts', 'Products', 'Orders', 'Approvals', 'Allowance requests', 'Returns', 'Invoices', 'Dispatch', 'People', 'Reports', 'Business details', 'Integrations', 'Staff', 'Roles', 'Activity log', 'Recycle bin']);
    });

    it('counts only the approvals the person may see', function () {
        signedIn(limitedStaff(['ViewAny:OrderDetail', 'Approve:Order'], [$this->a]));
        $badge = collect(Filament::getNavigation())->flatMap->getItems()->first(fn ($item) => $item->getLabel() === 'Approvals')->getBadge();
        expect($badge)->toBe('1');

        Cache::flush();
        $this->flushSession();
        signedIn(superAdmin());
        $badge = collect(Filament::getNavigation())->flatMap->getItems()->first(fn ($item) => $item->getLabel() === 'Approvals')->getBadge();
        expect($badge)->toBe('2');
    });

    it('offers the portal preview only for contracts the person may see, as signed sign-in addresses', function () {
        $this->a->forceFill(['entry_key' => Str::random(24)])->save();
        $this->b->forceFill(['entry_key' => Str::random(24)])->save();
        signedIn(limitedStaff(['ViewAny:Contract'], [$this->a]));

        $previews = SidebarExtras::previews();

        expect(collect($previews)->pluck('name')->all())->toBe([$this->a->name])
            ->and($previews[0]['url'])->toContain('signature=');

        $this->flushSession();
        signedIn(staffWith(['ViewAny:OrderDetail']));
        expect(SidebarExtras::previews())->toBe([]);
    });
});

describe('the top bar search', function () {
    it('finds orders only inside the contracts the person may see (two clients)', function () {
        signedIn(limitedStaff(['ViewAny:OrderDetail'], [$this->a]));
        $provider = new StaffSearchProvider;
        $titles = fn (string $term): array => collect($provider->getResults($term)?->getCategories() ?? [])->flatten()->map(fn ($result): string => (string) $result->title)->all();

        expect($titles((string) $this->w['orderA']))->toContain('Order #'.$this->w['orderA'])
            ->and($titles((string) $this->w['orderB']))->not->toContain('Order #'.$this->w['orderB']);
    });

    it('searches only the kinds of record the person may open', function () {
        signedIn(staffWith(['ViewAny:Product']));
        $found = (new StaffSearchProvider)->getResults((string) $this->w['orderA']);

        expect(collect($found?->getCategories() ?? [])->keys()->all())->not->toContain('Orders')->not->toContain('People');
    });

    it('finds nothing for a term shorter than two characters, and is on the staff panel', function () {
        signedIn(superAdmin());

        expect((new StaffSearchProvider)->getResults('a'))->toBeNull()
            ->and(Filament::getPanel('lunar')->getGlobalSearchProvider())->toBeInstanceOf(StaffSearchProvider::class);
    });
});
