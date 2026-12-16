<?php

use App\Allowances\AllowanceRequests;
use App\Allowances\Allowances;
use App\Auth\StaffRoles;
use App\Enums\ContractStatus;
use App\Filament\Client\Pages\TeamAllowances;
use App\Filament\Staff\Pages\AllowanceRequestsPage;
use App\Filament\Staff\Pages\AllowanceSetup;
use App\Filament\Staff\Pages\PeopleAllowances;
use App\Models\AllowanceAdjustmentRequest;
use App\Models\AllowanceEntry;
use App\Models\AllowanceGroup;
use App\Models\AllowanceRule;
use App\Models\Membership;
use App\Support\ContractContext;
use Illuminate\Support\Facades\Notification;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

beforeEach(function () {
    Notification::fake();
    $this->w = clientWorld();
    $this->tops = allowanceGroup('Tops');
    foreach (['eastUser', 'westUser', 'eastAdmin'] as $who) {
        app(Allowances::class)->start($this->w[$who]);
    }
    $this->admin = allowanceAdmin($this->w);
});

/** Signs a client person in for HTTP requests (the panel middleware sets their contract). */
function browseAllowancesAs(Membership $membership): void
{
    actAs($membership);
    app(ContractContext::class)->clear();
}

describe('client screens', function () {
    beforeEach(fn () => usePanel('portal'));

    it('shows each person their own allowance only', function () {
        app(Allowances::class)->adjust($this->w['westUser'], $this->tops->id, 4, 'Extra', 'HR', null, signedIn(staffWith(['Adjust:Allowance'])));
        browseAllowancesAs($this->w['eastUser']);

        $this->get('/my-allowance')->assertOk()->assertSee('Tops')->assertSee('3 left until')->assertDontSee('7 left until');
    });

    it('shows a client admin their team below them, and refuses people without “See their team’s allowances”', function () {
        browseAllowancesAs($this->admin);
        $this->get('/team-allowances')->assertOk()->assertSee($this->w['eastUser']->user->name)
            ->assertDontSee($this->w['westUser']->user->name)->assertDontSee($this->w['eastAdmin']->user->name);

        foreach (['eastAdmin', 'eastUser'] as $who) {
            browseAllowancesAs($this->w[$who]);
            $this->get('/team-allowances')->assertForbidden();
        }
    });

    it('sends a request for someone in the team', function () {
        actAs($this->admin);

        Livewire::test(TeamAllowances::class)
            ->callTableAction('requestAdjustment', $this->w['eastUser'], data: ['group_id' => $this->tops->id, 'quantity' => 2, 'reason' => 'Night shifts'])
            ->assertHasNoTableActionErrors();

        expect(AllowanceAdjustmentRequest::query()->sole()->only(['membership_id', 'quantity', 'status']))
            ->toBe(['membership_id' => $this->w['eastUser']->id, 'quantity' => 2, 'status' => 'pending'])
            ->and(figures($this->w['eastUser'], $this->tops))->toBe([3, 0, 0]);
    });

    it('refuses a crafted request for someone outside the team', function () {
        actAs($this->admin);

        assertTableActionRefused(TeamAllowances::class, 'requestAdjustment', $this->w['westUser'], ['group_id' => $this->tops->id, 'quantity' => 2, 'reason' => 'Sneaky']);
        expect(AllowanceAdjustmentRequest::query()->count())->toBe(0);
    });
});

describe('staff screens', function () {
    beforeEach(function () {
        app(StaffRoles::class)->seedRoles();
        usePanel('lunar');
        $this->contract = $this->w['contract'];
    });

    it('opens each allowance screen only with its permission', function (string $path, string $permission, string $other) {
        signedIn(staffWith([$permission]));
        $url = str_contains($path, '{slug}') ? str_replace('{slug}', $this->contract->slug, $path) : "{$path}?contract={$this->contract->slug}";
        $this->get($url)->assertOk();

        $this->flushSession();
        signedIn(staffWith([$other]));
        $this->get($url)->assertForbidden();
    })->with([
        'set-up' => ['/admin/contracts/{slug}/allowances', 'Update:Contract', 'Adjust:Allowance'],
        'people' => ['/admin/contracts/{slug}/allowances/people', 'Adjust:Allowance', 'Update:Contract'],
        'requests' => ['/admin/allowances/requests', 'Adjust:Allowance', 'Update:Contract'],
    ]);

    it('sends the old address to the first contract, and refuses an archived one', function () {
        signedIn(staffWith(['Adjust:Allowance']));
        $this->get('/admin/allowances/people')->assertRedirect("/admin/contracts/{$this->contract->slug}/allowances/people");

        $this->contract->forceFill(['status' => ContractStatus::Archived])->save();
        $this->get("/admin/contracts/{$this->contract->slug}/allowances/people")->assertOk()->assertSee('Choose a contract to start.')
            ->assertDontSee($this->w['eastUser']->user->name);
    });

    it('sets up a group and publishes its rules, and refuses an ambiguous set', function () {
        signedIn(staffWith(['Update:Contract']));
        $page = Livewire::withQueryParams(['contract' => $this->contract->slug])->test(AllowanceSetup::class)
            ->callAction('newGroup', data: ['name' => 'Pants', 'products' => []]);
        $pants = AllowanceGroup::query()->where('name', 'Pants')->sole();

        $page->callTableAction('rules', $pants, data: ['rules' => [['kind' => 'replacement', 'quantity' => 2], ['kind' => 'starter', 'quantity' => 4, 'department' => 'Nursing']]]);
        expect(AllowanceRule::query()->where('allowance_group_id', $pants->id)->count())->toBe(2);

        $page->callTableAction('rules', $pants, data: ['rules' => [
            ['kind' => 'replacement', 'quantity' => 2, 'department' => 'Nursing'],
            ['kind' => 'replacement', 'quantity' => 3, 'job_role' => 'Nurse'],
        ]])->assertNotified('Not changed');
        expect(AllowanceRule::query()->where('allowance_group_id', $pants->id)->count())->toBe(2);
    });

    it('can’t be switched to another contract mid-page', function () {
        signedIn(staffWith(['Update:Contract']));
        $other = clientWorld()['contract'];

        expect(fn () => Livewire::withQueryParams(['contract' => $this->contract->slug])->test(AllowanceSetup::class)->set('contractId', $other->id))
            ->toThrow(CannotUpdateLockedPropertyException::class);
    });

    it('adjusts a person’s allowance from the people screen', function () {
        $staff = signedIn(staffWith(['Adjust:Allowance']));

        Livewire::withQueryParams(['contract' => $this->contract->slug])->test(PeopleAllowances::class)
            ->assertSee($this->w['eastUser']->user->name)
            ->callTableAction('adjust', $this->w['eastUser'], data: ['group_id' => $this->tops->id, 'quantity' => 2, 'reason' => 'Extra shifts', 'requested_by' => 'Site manager'])
            ->assertNotified('Allowance adjusted');

        expect(AllowanceEntry::query()->where('type', 'adjust')->sole()->actor_staff_id)->toBe($staff->id)
            ->and(figures($this->w['eastUser'], $this->tops))->toBe([5, 0, 0]);
    });

    it('approves a client request', function () {
        actAs($this->admin);
        $request = app(AllowanceRequests::class)->request($this->w['eastUser'], $this->tops->id, 1, 'Night shifts', null, $this->admin);
        auth('web')->logout();
        signedIn(staffWith(['Adjust:Allowance']));

        Livewire::test(AllowanceRequestsPage::class)
            ->callTableAction('approve', $request, data: ['note' => 'OK'])
            ->assertNotified('Approved');

        expect($request->fresh()->status)->toBe('approved')->and(figures($this->w['eastUser'], $this->tops))->toBe([4, 0, 0]);
    });
});
