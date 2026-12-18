<?php

use App\Auth\ClientAccess;
use App\Auth\ClientAccessRefused;
use App\Auth\ClientMembership;
use App\Auth\ClientPermissions as P;
use App\Auth\Recipients;
use App\ContractEngine\PersonAddresses;
use App\Filament\Client\Resources\People\Pages\ManagePeople;
use App\Models\OrderApproval;
use App\Notifications\AddressReminder;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

/*
 * Recipients (people who never sign in) are memberships. Their safety is stated in each place
 * that could treat them as a real person, not left to "never activated". Decided by Fable for
 * the owner, 10/12/2026.
 */

beforeEach(function () {
    Notification::fake();
    usePanel('portal');
    $this->w = orderWorld(approvals: ['mode' => 'client_admin'], allowance: 6, legacy: true);
    giveAddress($this->w['east'], subAgent: true);
    grantClientPermissions($this->w['branchAdminRole'], [P::ORDER_FOR_OTHERS]);
    actAs($this->w['eastAdmin']);
    $this->recipient = app(Recipients::class)->add('Pat Customer', $this->w['east']->id, $this->w['eastAdmin']);
    // Worst case: the recipient looks fully active and holds an approver role.
    $this->recipient->user->forceFill(['activated_at' => now(), 'app_authentication_secret' => 'JBSWY3DPEHPK3PXP'])->save();
    $this->recipient->forceFill(['client_role_id' => $this->w['branchAdminRole']->id])->save();
});

it('never gives a recipient a portal, even when they look activated', function () {
    expect(ClientMembership::openContractOf($this->recipient->user))->toBeNull();

    // A real person in the same state does get in, so the flag is what stops the recipient.
    $this->recipient->forceFill(['is_recipient' => false])->save();
    expect(ClientMembership::openContractOf($this->recipient->user->fresh()))->not->toBeNull();
});

it('never waits for a recipient to approve', function () {
    foreach (['eastAdmin', 'owner'] as $who) {
        $this->w[$who]->forceFill(['deactivated_at' => now()])->save();
    }

    $id = submitOrder($this->w['eastUser'], $this->w['eastUser'], [plannedLine($this->w['product'], 1, group: $this->w['tops']->id)]);

    expect(stepsOf($id))->toBe(['1:su:pending']);
});

it('does not count an approver who has not activated, or has no app code', function () {
    $this->recipient->forceFill(['is_recipient' => false, 'deactivated_at' => now()])->save();
    $this->w['eastAdmin']->forceFill(['deactivated_at' => now()])->save(); // a branch admin is no approver anyway: only the main admin decides the step

    $this->w['owner']->user->forceFill(['activated_at' => null])->save(); // invited, not yet activated
    $first = submitOrder($this->w['eastUser'], $this->w['eastUser'], [plannedLine($this->w['product'], 1, group: $this->w['tops']->id)]);

    $this->w['owner']->user->forceFill(['activated_at' => now(), 'app_authentication_secret' => null])->save(); // no MFA
    $second = submitOrder($this->w['eastUser'], $this->w['eastUser'], [plannedLine($this->w['product'], 1, group: $this->w['tops']->id)]);

    expect(stepsOf($first))->toBe(['1:su:pending'])->and(stepsOf($second))->toBe(['1:su:pending']);

    $this->w['owner']->user->forceFill(['app_authentication_secret' => 'JBSWY3DPEHPK3PXP'])->save();
    $third = submitOrder($this->w['eastUser'], $this->w['eastUser'], [plannedLine($this->w['product'], 1, group: $this->w['tops']->id)]);
    expect(stepsOf($third))->toBe(['1:client_admin:pending']);
});

it('refuses to change a recipient’s role', function () {
    actAs($this->w['owner']);

    expect(fn () => app(ClientAccess::class)->assignRole($this->recipient, $this->w['userRole']->id, $this->w['owner']))->toThrow(ClientAccessRefused::class);
    expect($this->recipient->fresh()->client_role_id)->toBe($this->w['branchAdminRole']->id);
});

it('sends no address reminder to a recipient', function () {
    $this->w['branchAdminRole']->forceFill(['permissions' => [...$this->w['branchAdminRole']->permissions, P::MANAGE_ADDRESSES]])->save();
    $this->w['owner']->forceFill(['is_main_admin' => true])->save();
    $this->recipient->forceFill(['client_role_id' => $this->w['userRole']->id])->save();
    $actor = actAs($this->w['owner']);

    app(PersonAddresses::class)->sendReminders($actor);

    Notification::assertNotSentTo($this->recipient->user, AddressReminder::class);
});

it('shows a recipient as having no login on the People screen', function () {
    grantClientPermissions($this->w['branchAdminRole'], [P::MANAGE_ADDRESSES]);
    $this->recipient->forceFill(['client_role_id' => $this->w['userRole']->id])->save();
    actAs($this->w['eastAdmin']);

    Livewire::test(ManagePeople::class)
        ->assertCanSeeTableRecords([$this->recipient])
        ->assertSee('Recipient (no login)')
        ->assertDontSee('recipients.invalid')
        ->assertTableActionHidden('resend', $this->recipient)
        ->assertTableActionVisible('address', $this->recipient)
        ->assertTableActionVisible('deactivate', $this->recipient);
});

function stepsOf(int $orderId): array
{
    return OrderApproval::query()->where('order_id', $orderId)->orderBy('round')->orderBy('step')->get()
        ->map(fn (OrderApproval $a): string => "{$a->step}:{$a->kind}:{$a->decision}")->all();
}

it('keeps a recipient’s placeholder email out of People search and copy', function () {
    grantClientPermissions($this->w['branchAdminRole'], [P::VIEW_PEOPLE]);
    $this->recipient->forceFill(['client_role_id' => $this->w['userRole']->id])->save(); // below the admin, so the list shows them
    $search = fn (string $term) => Livewire::test(ManagePeople::class)->searchTable($term);

    $search('recipients.invalid')->assertCanNotSeeTableRecords([$this->recipient]);
    $search('Pat')->assertCanSeeTableRecords([$this->recipient]);

    $component = Livewire::test(ManagePeople::class);
    $column = $component->instance()->getTable()->getColumn('user.email');
    $column->record($this->recipient);
    expect($column->isCopyable('x'))->toBeFalse();
});
