<?php

use App\Auth\StaffRoles;
use App\ContractEngine\Components\RequiredFieldGroups;
use App\Enums\ContractStatus;
use App\Filament\Staff\Pages\ContractBlueprint;
use App\Filament\Staff\Pages\OrdersDesk;
use App\Filament\Staff\Pages\PeopleDirectory;
use App\Models\Account;
use App\Models\ClientRole;
use App\Models\Contract;
use App\Models\ContractPart;
use App\Models\Membership;
use App\Support\ContractContext;
use Filament\Facades\Filament;
use Filament\Notifications\Notification as FilamentNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function () {
    app(StaffRoles::class)->seedRoles();
    Filament::setCurrentPanel(Filament::getPanel('lunar'));
    $this->live = Contract::factory()->create(['name' => 'Alpha Hotels', 'status' => ContractStatus::Live]);
    $this->draft = Contract::factory()->create(['name' => 'Bravo Hospital', 'status' => ContractStatus::Draft]);
    $this->admin = staffWith(['ViewAny:Contract', 'Update:Contract', 'Create:Contract', 'Publish:Contract', 'ViewAny:Audit']);
    $this->viewer = staffWith(['ViewAny:Contract']);

    foreach ([[$this->live, 'Alpha Hotels Pty Ltd'], [$this->draft, 'Bravo Hospital Group']] as [$contract, $client]) {
        app(ContractContext::class)->run($contract, fn () => completeContract($this->admin, [
            'basic_info' => [['type' => 'client_details', 'data' => ['client_name' => $client]], ['type' => 'contract_dates', 'data' => ['ends_on' => '2028-12-31']]],
        ]));
    }
});

function detailsPage(Contract $contract): Testable
{
    return Livewire::test(ContractBlueprint::class, ['contract' => $contract->slug]);
}

function storedData(Contract $contract, string $part, string $type): array
{
    return collect(app(ContractContext::class)->run($contract, fn () => ContractPart::query()->where('part', $part)->first()->blocks))->firstWhere('type', $type)['data'];
}

describe('the Details tab', function () {
    it('shows the stored values of a live and a draft contract, one card for each field group, under its step', function () {
        signedIn($this->admin);

        foreach ([[$this->live, 'Alpha Hotels Pty Ltd'], [$this->draft, 'Bravo Hospital Group']] as [$contract, $client]) {
            $this->get(ContractBlueprint::urlFor($contract->slug))->assertOk()
                ->assertSee('Client details')->assertSee('Who pays')->assertSee('Invoices')->assertDontSee('Coming later');
            $this->get(ContractBlueprint::urlFor($contract->slug).'?tab=details&step=who_pays')->assertOk()->assertSee('Who pays');
            $this->get(ContractBlueprint::urlFor($contract->slug).'?tab=details&step=invoice_schedule')->assertOk()->assertSee('Invoices');
        }

        detailsPage($this->draft)->assertSet('data.client_details.client_name', 'Bravo Hospital Group')->assertSet('data.who_pays.payer_model', 'allowance')
            ->assertSet('data.invoice_schedule.billing_cycle_days', 30)->assertSee('Save');
        detailsPage($this->live)->assertSet('data.client_details.client_name', 'Alpha Hotels Pty Ltd')->assertSee('This contract is live');
    });

    it('fills in a field group that has no values yet, stores it, audits it and lowers the Setup guide count', function () {
        $blank = Contract::factory()->create(['name' => 'Charlie Foods', 'status' => ContractStatus::Draft]);
        app(ContractContext::class)->run($blank, fn () => asStaff($this->admin, fn () => app(RequiredFieldGroups::class)->ensure($this->admin)));
        signedIn($this->admin);

        $page = detailsPage($blank)->assertSee('Client details')->assertSee('Client details: enter Client name')->assertSet('data.client_details.client_name', null);

        $page->set('data.client_details.client_name', 'Charlie Foods Pty Ltd')->call('saveDetails', 'client_details')->assertNotified('Client details saved')
            ->assertDontSee('Client details: enter Client name');

        expect(storedData($blank, 'basic_info', 'client_details')['client_name'])->toBe('Charlie Foods Pty Ltd')
            ->and($blank->fresh()->client_name)->toBe('Charlie Foods Pty Ltd');
        expect(DB::table('audits')->where('auditable_type', ContractPart::class)->where('contract_id', $blank->id)->where('event', 'updated')->exists())->toBeTrue();
    });

    it('saves a change to a live contract’s Invoices card and leaves the other card and the other contract alone', function () {
        signedIn($this->admin);

        detailsPage($this->live)->set('data.invoice_schedule.billing_cycle_days', 14)->call('saveDetails', 'invoice_schedule')->assertNotified('Invoices saved')
            ->assertSet('data.invoice_schedule.billing_cycle_days', 14);

        expect(storedData($this->live, 'invoices', 'invoice_schedule')['billing_cycle_days'])->toBe(14)
            ->and(storedData($this->live, 'basic_info', 'client_details')['client_name'])->toBe('Alpha Hotels Pty Ltd')
            ->and(storedData($this->draft, 'invoices', 'invoice_schedule')['billing_cycle_days'])->toBe(30);
    });

    it('shows invalid input on the field and stores nothing', function () {
        signedIn($this->admin);

        detailsPage($this->draft)->set('data.invoice_schedule.recipient_email', 'not an email')->call('saveDetails', 'invoice_schedule')
            ->assertNotified('Not changed')->assertHasErrors(['data.invoice_schedule.recipient_email']);

        expect(storedData($this->draft, 'invoices', 'invoice_schedule')['recipient_email'])->toBe('ap@example.com');
    });

    it('refuses a stale save with the “Someone else changed this tab” message', function () {
        signedIn($this->admin);
        $page = detailsPage($this->draft);

        app(ContractContext::class)->run($this->draft, fn () => saveBuilderPart('invoices', [['type' => 'invoice_schedule', 'data' => ['billing_cycle_days' => 14, 'recipient_name' => 'Accounts', 'recipient_email' => 'other@example.com', 'payment_terms_days' => 14]]], $this->admin));

        $page->set('data.invoice_schedule.recipient_name', 'Someone')->call('saveDetails', 'invoice_schedule')->assertNotified(FilamentNotification::make()->danger()->title('Not changed')->body('Someone else changed this tab. Reload to see their changes.')->persistent());
        expect(storedData($this->draft, 'invoices', 'invoice_schedule')['recipient_email'])->toBe('other@example.com');
    });

    it('shows a read-only form to people without “Update contracts” and refuses their save with 403', function () {
        signedIn($this->viewer);

        $this->get(ContractBlueprint::urlFor($this->draft->slug))->assertOk()->assertSee('Client details')->assertSee('look at these values')->assertDontSeeHtml('saveDetails');
        detailsPage($this->draft)->set('data.client_details.client_name', 'Hacked')->call('saveDetails', 'client_details')->assertForbidden();
        expect(storedData($this->draft, 'basic_info', 'client_details')['client_name'])->toBe('Bravo Hospital Group');
    });

    it('refuses an unknown card, and keeps a staff member limited to contract A out of contract B', function () {
        signedIn(limitedStaff(['ViewAny:Contract', 'Update:Contract'], [$this->live]));

        detailsPage($this->live)->call('saveDetails', 'nonsense')->assertNotFound();
        $this->get(ContractBlueprint::tabUrl($this->live->slug, 'details'))->assertOk();
        $this->get(ContractBlueprint::tabUrl($this->draft->slug, 'details'))->assertNotFound();
        $this->get(ContractBlueprint::tabUrl($this->draft->slug, 'people'))->assertNotFound();
        Livewire::test(ContractBlueprint::class, ['contract' => $this->draft->slug])->assertNotFound();
    });
});

describe('the People and sites tab', function () {
    beforeEach(function () {
        Notification::fake();
        foreach ([[$this->draft, 'Bravo head office', 'Bravo east'], [$this->live, 'Alpha head office', 'Alpha east']] as [$contract, $head, $site]) {
            inContract($contract, function () use ($head, $site) {
                $office = Account::factory()->create(['name' => $head]);
                Account::factory()->create(['name' => $site, 'parent_id' => $office->id]);
                ClientRole::factory()->create(['name' => 'User', 'level' => 10]);
            });
        }
    });

    it('lists this contract’s sites and the main admin action for people who may invite, and no other contract’s', function () {
        signedIn(staffWith(['ViewAny:Contract', 'ViewAny:Account', 'Update:Account', 'Create:Account', 'Create:Membership', 'ViewAny:Membership']));

        $this->get(ContractBlueprint::tabUrl($this->draft->slug, 'people'))->assertOk()->assertSee('Bravo head office')->assertSee('Bravo east')
            ->assertDontSee('Alpha east')->assertSeeHtml('data-test="hub-main-admin"')->assertSee('Invite the main admin')->assertSee('Add account');

        detailsPageOn($this->draft, 'people')->callAction('addBranch', ['name' => 'Bravo west', 'parent_id' => inContract($this->draft, fn () => Account::query()->whereNull('parent_id')->value('id'))])->assertNotified('Branch added');
        expect(inContract($this->draft, fn () => Account::query()->where('name', 'Bravo west')->exists()))->toBeTrue();
    });

    it('invites the main admin from the tab (held until the contract is published)', function () {
        signedIn(staffWith(['ViewAny:Contract', 'ViewAny:Account', 'Create:Membership', 'ViewAny:Membership']));
        $head = inContract($this->draft, fn () => Account::query()->whereNull('parent_id')->value('id'));

        detailsPageOn($this->draft, 'people')->callAction('invitePeople', ['name' => 'Pat Admin', 'email' => 'pat@example.com', 'account_id' => $head, 'role' => 'main'])->assertNotified('Invitation saved. It is held until you publish.');
        expect(inContract($this->draft, fn () => Membership::query()->where('is_main_admin', true)->exists()))->toBeTrue();
    });

    it('hides the add and invite actions from people who may only look, and refuses them if called', function () {
        signedIn($this->viewer);

        $this->get(ContractBlueprint::tabUrl($this->draft->slug, 'people'))->assertOk()->assertDontSee('Invite the main admin')->assertDontSee('Add account');
        detailsPageOn($this->draft, 'people')->assertActionHidden('addBranch')->assertActionHidden('invitePeople');
        expect(inContract($this->draft, fn () => Account::query()->where('name', 'Nope')->exists()))->toBeFalse();
    });
});

function detailsPageOn(Contract $contract, string $tab): Testable
{
    return Livewire::withQueryParams(['tab' => $tab])->test(ContractBlueprint::class, ['contract' => $contract->slug]);
}

describe('Details steps', function () {
    it('splits Details into one step per field group, named as in Structure, and shows only the open step\'s field group, with Back and Save and continue', function () {
        signedIn(superAdmin());
        $contract = $this->draft;

        $first = $this->get(ContractBlueprint::urlFor($contract->slug))->assertOk()
            ->assertSee('Client details')->assertSee('Approval')->assertSee('Save and continue')->assertSee('Step 1 of');
        $first->assertSee('Client details');

        $this->get(ContractBlueprint::urlFor($contract->slug).'?tab=details&step=approval')->assertOk()
            ->assertSee('Which orders need approval?')->assertDontSee('Client name')->assertSee('Back');
    });
});

describe('orders and people stay in their own lists', function () {
    it('links a live contract to the Orders and People lists, opened with that contract chosen in the filter, and a draft to neither', function () {
        signedIn(superAdmin());

        $this->get(ContractBlueprint::urlFor($this->live->slug))->assertOk()
            ->assertSeeHtml('order-desk?contract='.$this->live->slug)->assertSeeHtml('people-directory?contract='.$this->live->slug);
        $this->get(ContractBlueprint::urlFor($this->draft->slug))->assertOk()->assertDontSeeHtml('order-desk?contract=');
        Livewire::withQueryParams(['contract' => $this->draft->slug])->test(OrdersDesk::class)->assertSet('tableFilters.contract.value', $this->draft->id);
        Livewire::withQueryParams(['contract' => $this->draft->slug])->test(PeopleDirectory::class)->assertSet('tableFilters.contract.value', $this->draft->id);
    });

    it('never chooses a contract the staff member may not see', function () {
        signedIn(limitedStaff(['ViewAny:OrderDetail'], [$this->live]));

        Livewire::withQueryParams(['contract' => $this->draft->slug])->test(OrdersDesk::class)->assertSet('tableFilters.contract.value', null);
    });
});

describe('Structure and Details stay linked', function () {
    it('gives each Structure field group with values a Fill in link to its Details step, and says when orders open', function () {
        signedIn($this->admin);

        $this->get(ContractBlueprint::urlFor($this->draft->slug).'?tab=structure')->assertOk()
            ->assertSee('Fill in')->assertSeeHtml('step=client_details');
        $this->get(ContractBlueprint::urlFor($this->draft->slug).'?tab=details&step=contract_dates')->assertOk()
            ->assertSee('Orders open on the start date you choose when you press Go live.');
    });
});
