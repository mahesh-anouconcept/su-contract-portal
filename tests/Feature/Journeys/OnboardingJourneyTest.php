<?php

use App\Auth\ClientPermissions as P;
use App\Auth\Notifications\ClientInvited;
use App\ContractEngine\ContractParts;
use App\ContractEngine\ContractPublisher;
use App\Enums\AllowanceMode;
use App\Enums\ContractPartName;
use App\Enums\ContractStatus;
use App\Filament\Client\Pages\AcceptTerms;
use App\Filament\Client\Resources\People\Pages\ManagePeople;
use App\Filament\Client\Resources\Roles\Pages\ManageClientRoles;
use App\Filament\Staff\Pages\AccountsPage;
use App\Filament\Staff\Pages\ContractList;
use App\Http\Middleware\ClientPanelAccess;
use App\Models\Account;
use App\Models\ClientRole;
use App\Models\Contract;
use App\Models\Membership;
use App\Models\User;
use App\Support\ContractContext;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

/**
 * The first day of a new client, start to finish, through the real screens and services only:
 * staff create a contract (which makes its head office), set it up and publish it through
 * ContractPublisher, invite the main admin, who accepts and builds a role and invites an
 * employee, who accepts. Nothing here seeds a membership, a role or a version by a helper.
 */
it('takes a new client from a staff-created contract to a signed-up employee', function () {
    Notification::fake();
    fakeBreachCheck();
    $password = 'a long and fresh passphrase';

    // 1. Staff create the contract on the contracts list.
    Filament::setCurrentPanel(Filament::getPanel('lunar'));
    $staff = signedIn(staffWith(['ViewAny:Contract', 'Create:Contract', 'Update:Contract', 'Publish:Contract', 'ViewAny:ContractVersion', 'ViewAny:Account', 'Create:Membership']));

    Livewire::test(ContractList::class)->callAction('create', ['name' => 'Harbour Hotels 2027'])->assertHasNoActionErrors();
    $contract = Contract::query()->where('name', 'Harbour Hotels 2027')->firstOrFail();
    expect($contract->status)->toBe(ContractStatus::Draft);
    $head = inContract($contract, fn () => Account::query()->whereNull('parent_id')->sole());

    // 2. Staff fill in every part with ContractParts::save and publish with ContractPublisher.
    $ceiling = ['client_access' => [['type' => 'access_ceiling', 'data' => ['permissions' => P::all()]]]];
    $version = inContract($contract, function () use ($ceiling, $staff) {
        foreach (builderBlocks($ceiling) as $part => $blocks) {
            $name = ContractPartName::from($part);
            app(ContractParts::class)->save($name, $blocks, $staff, app(ContractParts::class)->token($name));
        }

        return app(ContractPublisher::class)->publish(now('Australia/Sydney')->toDateString(), AllowanceMode::NextReset, $staff, app(ContractParts::class)->stateToken());
    });
    expect($version->contract_id)->toBe($contract->id)->and($contract->fresh()->status)->toBe(ContractStatus::Live);

    // 3. Staff invite the main admin into the head office.
    Livewire::withQueryParams(['contract' => $contract->id])->test(AccountsPage::class)
        ->callAction('inviteMainAdmin', ['name' => 'Mia Manager', 'email' => 'mia@harbour.test', 'account_id' => $head->id])
        ->assertNotified('Invitation sent');

    $adminUser = User::query()->where('email', 'mia@harbour.test')->firstOrFail();
    $adminLink = null;
    Notification::assertSentTo($adminUser, ClientInvited::class, function (ClientInvited $mail) use (&$adminLink) {
        $adminLink = $mail->url;

        return true;
    });

    // 4. The admin opens the link as a guest and sets a password.
    auth('web')->logout();
    auth('staff')->logout();
    app(ContractContext::class)->clear();
    $this->get($adminLink)->assertOk();
    $this->post($adminLink, ['password' => $password, 'password_confirmation' => $password])->assertRedirect('/login');
    expect($adminUser->fresh()->activated_at)->not->toBeNull()->and(Hash::check($password, $adminUser->fresh()->password))->toBeTrue();

    // 5. The admin, signed in to the client portal, builds a role and invites an employee.
    usePanel('portal');
    $admin = inContract($contract, fn () => Membership::query()->where('user_id', $adminUser->id)->sole());
    expect($admin->is_main_admin)->toBeTrue()->and($admin->account_id)->toBe($head->id);
    actAs($admin);
    app(ContractContext::class)->clear();
    $this->get('/')->assertRedirect('/terms'); // a first sign-in starts with the terms; the portal's middleware puts the request in the admin's contract
    // Livewire::test() skips the route middleware that real Livewire requests run, so the context is set here.
    app(ContractContext::class)->set($contract);
    Livewire::test(AcceptTerms::class)->call('accept');
    app(ContractContext::class)->clear();
    // The portal then asks for authenticator-app MFA. The enrolment is saved through the panel's own provider, as its set-up page does.
    $this->get('/')->assertRedirect('/multi-factor-authentication/set-up');
    Filament::getPanel('portal')->getMultiFactorAuthenticationProviders()['app']->saveSecret($adminUser->fresh(), 'JBSWY3DPEHPK3PXP');
    // Enrolling advances the session version, so the admin's session is renewed, as a fresh sign-in would.
    actAs($admin);
    $this->withSession([ClientPanelAccess::SESSION_VERSION => (int) $adminUser->fresh()->session_version]);
    $this->get('/')->assertOk();
    app(ContractContext::class)->set($contract);

    Livewire::test(ManageClientRoles::class)
        ->callAction('create', ['name' => 'Team member', 'level' => 10, 'permissions' => [P::ORDER_OWN]])
        ->assertHasNoActionErrors();
    $role = inContract($contract, fn () => ClientRole::query()->where('name', 'Team member')->sole());

    Livewire::test(ManagePeople::class)
        ->callAction('invite', ['name' => 'Eli Employee', 'email' => 'eli@harbour.test', 'account_id' => $head->id, 'role_id' => $role->id])
        ->assertHasNoActionErrors();

    $employeeUser = User::query()->where('email', 'eli@harbour.test')->firstOrFail();
    $employeeLink = null;
    Notification::assertSentTo($employeeUser, ClientInvited::class, function (ClientInvited $mail) use (&$employeeLink) {
        $employeeLink = $mail->url;

        return true;
    });

    // 6. The employee accepts.
    auth('web')->logout();
    app(ContractContext::class)->clear();
    $this->post($employeeLink, ['password' => $password, 'password_confirmation' => $password])->assertRedirect('/login');

    $employee = inContract($contract, fn () => Membership::query()->where('user_id', $employeeUser->id)->sole());
    expect($employeeUser->fresh()->activated_at)->not->toBeNull()
        ->and($employee->isActive())->toBeTrue()
        ->and($employee->is_main_admin)->toBeFalse()
        ->and($employee->client_role_id)->toBe($role->id);
});
