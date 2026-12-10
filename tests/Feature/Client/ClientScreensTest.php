<?php

use App\Auth\ClientAccess;
use App\Auth\ClientPermissions as P;
use App\Enums\ContractStatus;
use App\Filament\Client\Resources\People\Pages\ManagePeople;
use App\Filament\Client\Resources\Roles\Pages\ManageClientRoles;
use App\Http\Middleware\ClientPanelAccess;
use App\Models\ClientRole;
use App\Models\Membership;
use App\Models\User;
use App\Support\ContractContext;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

beforeEach(function () {
    Notification::fake();
    $this->w = clientWorld();
    usePanel('portal');
});

/** Signs a person in for HTTP requests (the middleware sets the context from their membership). */
function browseAs(Membership $membership): void
{
    actAs($membership);
    app(ContractContext::class)->clear();
}

it('opens the portal to active people of a live contract only', function () {
    $w = $this->w;
    browseAs($w['eastUser']);
    $this->get('/')->assertOk();

    $w['contract']->forceFill(['status' => ContractStatus::Draft])->save();
    browseAs($w['eastUser']);
    $this->get('/')->assertForbidden();
});

it('refuses ended or archived contracts and deactivated people', function (ContractStatus $status) {
    $this->w['contract']->forceFill(['status' => $status])->save();
    browseAs($this->w['owner']);

    $this->get('/')->assertForbidden();
})->with([ContractStatus::Ended, ContractStatus::Archived]);

it('refuses a deactivated person and signs out sessions from before a deactivation', function () {
    $w = $this->w;
    browseAs($w['eastUser']);
    $this->withSession([ClientPanelAccess::SESSION_VERSION => 0])->get('/')->assertOk();

    app(ContractContext::class)->set($w['contract']);
    actAs($w['eastAdmin']);
    app(ClientAccess::class)->setActive($w['eastUser'], false, $w['eastAdmin']);

    browseAs($w['eastUser']->fresh());
    $this->withSession([ClientPanelAccess::SESSION_VERSION => 0])->get('/')->assertForbidden();

    // Reactivated: the old session (version 0) still doesn't come back.
    app(ContractContext::class)->set($w['contract']);
    actAs($w['eastAdmin']);
    app(ClientAccess::class)->setActive($w['eastUser']->fresh(), true, $w['eastAdmin']);
    browseAs($w['eastUser']->fresh());
    $this->withSession([ClientPanelAccess::SESSION_VERSION => 0])->get('/')->assertRedirect('/login');
    $this->assertGuest('web');
});

it('shows People to those who may see people, and Roles to the main admin only', function () {
    $w = $this->w;
    browseAs($w['eastAdmin']);
    $this->get('/people')->assertOk();
    $this->get('/roles')->assertForbidden();

    browseAs($w['eastUser']);
    $this->get('/people')->assertForbidden();
    $this->get('/roles')->assertForbidden();

    browseAs($w['owner']);
    $this->get('/people')->assertOk();
    $this->get('/roles')->assertOk();
});

it('lists only the people below you in your own branch', function () {
    $w = $this->w;
    actAs($w['eastAdmin']);

    Livewire::test(ManagePeople::class)
        ->assertCanSeeTableRecords([$w['eastUser']])
        ->assertCanNotSeeTableRecords([$w['westUser'], $w['westAdmin'], $w['owner'], $w['eastAdmin']]);
});

it('invites, changes a role and deactivates through the screens', function () {
    $w = $this->w;
    actAs($w['eastAdmin']);

    Livewire::test(ManagePeople::class)
        ->callAction('invite', ['name' => 'Ann', 'email' => 'ann@example.test', 'account_id' => $w['east']->id, 'role_id' => $w['userRole']->id])
        ->assertHasNoActionErrors();
    expect(User::query()->where('email', 'ann@example.test')->exists())->toBeTrue();

    Livewire::test(ManagePeople::class)->callTableAction('deactivate', $w['eastUser']);
    expect($w['eastUser']->fresh()->isActive())->toBeFalse();
});

it('refuses screen actions on people you can’t see, and role screens for non-main-admins', function () {
    $w = $this->w;
    actAs($w['eastAdmin']);

    assertTableActionRefused(ManagePeople::class, 'deactivate', $w['westUser']);
    assertTableActionRefused(ManagePeople::class, 'changeRole', $w['westUser'], ['role_id' => $w['userRole']->id]);
    assertTableActionRefused(ManagePeople::class, 'move', $w['eastUser'], ['account_id' => $w['west']->id]);
    expect($w['eastUser']->fresh()->account_id)->toBe($w['east']->id);

    // A person without "Invite people": the button is hidden even where the page opens.
    $w['branchAdminRole']->forceFill(['permissions' => [P::VIEW_PEOPLE]])->save();
    actAs($w['eastAdmin']);
    assertHeaderActionRefused(ManagePeople::class, 'invite', ['name' => 'X', 'email' => 'x@example.test', 'account_id' => $w['east']->id, 'role_id' => $w['userRole']->id]);
    expect(User::query()->where('email', 'x@example.test')->exists())->toBeFalse();

    // A person who may not see people can't open the page at all.
    actAs($w['eastUser']);
    Livewire::test(ManagePeople::class)->assertForbidden();
    actAs($w['eastAdmin']);
    Livewire::test(ManageClientRoles::class)->assertForbidden();
});

it('lets the main admin build roles within the ceiling through the screen', function () {
    $w = $this->w;
    $w['contract']->forceFill(['client_ceiling' => [P::ORDER_OWN, P::VIEW_PEOPLE]])->save();
    actAs($w['owner']);

    Livewire::test(ManageClientRoles::class)
        ->callAction('create', ['name' => 'Team lead', 'level' => 30, 'permissions' => [P::ORDER_OWN, P::VIEW_PEOPLE]])
        ->assertHasNoActionErrors();
    expect(ClientRole::query()->where('name', 'Team lead')->value('permissions'))->toBe([P::ORDER_OWN, P::VIEW_PEOPLE]);

    Livewire::test(ManageClientRoles::class)
        ->callAction('create', ['name' => 'Sneaky', 'level' => 30, 'permissions' => [P::INVITE_PEOPLE]]);
    expect(ClientRole::query()->where('name', 'Sneaky')->exists())->toBeFalse();
});
