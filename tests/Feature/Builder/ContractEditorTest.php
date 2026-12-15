<?php

use App\Auth\StaffRoles;
use App\Enums\ContractGroup;
use App\Enums\ContractStatus;
use App\Filament\Staff\Pages\ContractEditor;
use App\Filament\Staff\Pages\ContractList;
use App\Models\Audit;
use App\Models\Contract;
use App\Models\ContractPart;
use App\Models\StaffContractAccess;
use App\Support\ContractContext;
use Filament\Facades\Filament;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * CB1 C4 and C5: the contract editor shell and group 1, Details. Access first (both directions),
 * then autosave, then what each refusal leaves behind.
 */

beforeEach(function () {
    app(StaffRoles::class)->seedRoles();
    Filament::setCurrentPanel(Filament::getPanel('lunar'));
    $this->a = Contract::factory()->create(['name' => 'Bayside Schools · 2027 uniforms', 'client_name' => 'Bayside Schools', 'status' => ContractStatus::Draft]);
    $this->b = Contract::factory()->create(['name' => 'Harbour Council', 'status' => ContractStatus::Draft]);
});

function editorFor(Contract $contract, array $query = []): Testable
{
    return Livewire::withQueryParams($query)->test(ContractEditor::class, ['contract' => $contract->slug]);
}

describe('who can open it', function () {
    it('opens for staff who can see contracts and shows the nine groups', function () {
        signedIn(staffWith(['ViewAny:Contract']));

        $this->get("/admin/contracts/{$this->a->slug}/edit?group=client")->assertOk()
            ->assertSee('Bayside Schools')->assertSee('Internal label: Bayside Schools · 2027 uniforms')
            ->assertSee('Contract groups')->assertSee('Accounts and access')->assertSee('Catalogue and pricing')->assertSee('Invoicing')->assertSee('Review and publish')
            ->assertSee('GROUP 1 OF 9', false)->assertSee('Client details')->assertSee('Contract dates')->assertSee('Help contact');
    });

    it('answers 403 with the plain page, and no contract name, to staff without the permission', function () {
        signedIn(staffWith(['ViewAny:Staff', 'Update:Contract', 'Publish:Contract']));

        $this->get("/admin/contracts/{$this->a->slug}/edit")->assertForbidden()
            ->assertSee('Your role doesn’t include contracts. Ask a super admin to add it.', false)->assertSee('Go to the dashboard')
            ->assertDontSee('Bayside')->assertDontSee($this->a->slug);
    });

    it('answers 404 for a contract outside the staff member\'s grants, the same as for a missing one', function () {
        $limited = staffWith(['ViewAny:Contract']);
        $limited->forceFill(['contracts_limited' => true])->save();
        StaffContractAccess::query()->create(['staff_id' => $limited->id, 'contract_id' => $this->a->id]);
        signedIn($limited);

        $this->get("/admin/contracts/{$this->a->slug}/edit")->assertOk();
        $this->get("/admin/contracts/{$this->b->slug}/edit")->assertNotFound()->assertDontSee('Harbour');
        $this->get('/admin/contracts/no-such-contract/edit')->assertNotFound();
    });

    it('sends a client person to the staff sign-in with the same answer whether or not the contract exists', function () {
        $world = clientWorld();
        actAs($world['owner']);

        $real = $this->get("/admin/contracts/{$world['contract']->slug}/edit");
        $missing = $this->get('/admin/contracts/no-such-contract/edit');

        $real->assertRedirect('/admin');
        $missing->assertRedirect('/admin');
    });

    it('sends guests to sign in and staff without MFA to set it up', function () {
        $this->get("/admin/contracts/{$this->a->slug}/edit")->assertRedirect('/admin');

        signedIn(staffMember(mfa: false, roles: ['super_admin']));
        $this->get("/admin/contracts/{$this->a->slug}/edit")->assertRedirect('/admin/multi-factor-authentication/set-up');
    });
});

describe('the shell', function () {
    beforeEach(function () {
        $this->by = signedIn(builderStaff());
    });

    it('opens at the group in the address, falls back from a bad one and remembers the last group', function () {
        editorFor($this->a, ['group' => 'returns'])->assertSet('group', 'returns')->assertSee('Window and reasons');
        session()->forget("contract-editor.group.{$this->a->id}");
        editorFor($this->a, ['group' => 'nonsense'])->assertSet('group', 'client');

        $page = editorFor($this->a)->call('goTo', 'delivery')->assertSet('group', 'delivery');
        expect(session("contract-editor.group.{$this->a->id}"))->toBe('delivery');

        editorFor($this->a)->assertSet('group', 'delivery');
        editorFor($this->b)->assertSet('group', 'client');
        $page->call('goTo', 'bogus')->assertSet('group', 'client');
    });

    it('steps with Back and Next and ends at Review and publish', function () {
        editorFor($this->a)->assertSee('Next: Accounts and access')->call('goTo', 'invoicing')->assertSee('Next: Review and publish')->call('goTo', 'review')
            ->assertSee('Checklist')->assertSee('Go to Client');
    });

    it('shows each group\'s status from the draft: needs work lists the missing fields', function () {
        app(ContractContext::class)->set($this->a);
        saveBuilderBlock('basic_info', null, 'client_details', ['client_name' => 'Bayside Schools'], $this->by);

        editorFor($this->a)->assertSee('3 required items')->assertSeeHtml('data-state="needs_work"');
        editorFor($this->a, ['group' => 'review'])->assertSee('Add the client’s ABN.')->assertSee('Add the main contact’s name.')->assertSee('Add the main contact’s email.');

        app(ContractContext::class)->set($this->a);
        $saved = ContractPart::query()->sole()->blocks[0];
        saveBuilderBlock('basic_info', $saved['key'], 'client_details', clientDetails('Bayside Schools'), $this->by);

        editorFor($this->a)->assertSeeHtml('data-state="done"');
    });

    it('edits every group inside the editor: no group is left as a summary with a link to the current editor', function () {
        foreach (ContractGroup::cases() as $group) {
            editorFor($this->a, ['group' => $group->value])->assertSet('group', $group->value)->assertSee('On publish')->assertDontSee('Open the current editor')->assertDontSee('This group moves into this page in the next step');
        }
    });
});

describe('autosave on the Details tab', function () {
    beforeEach(function () {
        $this->by = signedIn(builderStaff());
    });

    it('saves a block when a field changes, audits it and marks it saved', function () {
        $page = editorFor($this->a)->set('data.client_details.client_name', 'Bayside Schools Ltd')->assertSet('status.client_details.state', 'saved')->assertSeeHtml('data-test="badge-saved"');

        $part = ContractPart::query()->sole();
        expect($part->blocks[0]['data']['client_name'])->toBe('Bayside Schools Ltd')
            ->and($this->a->fresh()->client_name)->toBe('Bayside Schools Ltd')
            ->and(Audit::query()->where('auditable_type', $part->getMorphClass())->where('event', 'created')->count())->toBe(1);

        $page->set('data.client_details.contact_email', 'k.lowe@baysideschools.edu.au');
        expect(ContractPart::query()->sole()->blocks[0]['data']['contact_email'])->toBe('k.lowe@baysideschools.edu.au');
    });

    it('shows Not saved for an invalid value, keeps the other blocks, and clears it when fixed', function () {
        $page = editorFor($this->a)
            ->set('data.help_contact.note', 'Sizing questions? Ask your campus office first.')->assertSet('status.help_contact.state', 'saved')
            ->set('data.client_details.contact_email', 'not-an-email')
            ->assertSet('status.client_details.state', 'not_saved')->assertSee('This block is not saved until it is fixed. Your other blocks are saved.')->assertSee('1 block not saved');

        expect(ContractPart::query()->sole()->blocks)->toHaveCount(1);

        $page->set('data.client_details.contact_email', 'ok@baysideschools.edu.au')->assertSet('status.client_details.state', 'saved')->assertDontSee('1 block not saved');
    });

    it('writes no audit row for a save that changes nothing', function () {
        $page = editorFor($this->a)->set('data.client_details.contact_name', 'Karen Lowe');
        $count = Audit::query()->count();
        $page->call('autosave', 'client_details');

        expect(Audit::query()->count())->toBe($count);
    });

    it('shows the help fields only when Southern Uniforms details are off, and refuses off with nothing to show', function () {
        editorFor($this->a)->assertDontSee('Help email')
            ->set('data.help_contact.use_business_details', false)
            ->assertSet('status.help_contact.state', 'not_saved')->assertSee('Help email')
            ->set('data.help_contact.email', 'help@baysideschools.edu.au')->assertSet('status.help_contact.state', 'saved');
    });

    it('saves the end date and nothing else on the dates block', function () {
        editorFor($this->a)->set('data.contract_dates.ends_on', '2028-06-30')->assertSet('status.contract_dates.state', 'saved');

        expect(collect(ContractPart::query()->sole()->blocks)->firstWhere('type', 'contract_dates')['data'])->toBe(['ends_on' => '2028-06-30']);
    });

    it('refuses a second editor of the same block, shows their value, and reloads on request', function () {
        $page = editorFor($this->a)->set('data.client_details.contact_name', 'Karen Lowe');
        $other = builderStaff();
        $stored = ContractPart::query()->sole()->blocks[0];
        saveBuilderBlock('basic_info', $stored['key'], 'client_details', [...$stored['data'], 'contact_name' => 'Pat Other'], $other);

        $page->set('data.client_details.contact_name', 'Karen Lowe 2')
            ->assertSet('status.client_details.state', 'conflict')->assertSee('Pat Other')->assertSee('Nothing of yours was saved.')->assertSee('Reload this block');
        expect(ContractPart::query()->sole()->blocks[0]['data']['contact_name'])->toBe('Pat Other');

        $page->call('reloadBlock', 'client_details')->assertSet('data.client_details.contact_name', 'Pat Other')->assertDontSee('Nothing of yours was saved.');
    });
});

describe('refusals', function () {
    it('lets view-only staff look, disables the fields and refuses every save', function () {
        signedIn(staffWith(['ViewAny:Contract']));
        $page = editorFor($this->a)->assertSee('Client details');

        $page->call('autosave', 'client_details')->assertForbidden();
        expect(ContractPart::query()->count())->toBe(0);
    });

    it('refuses a block that does not belong to the open group, an unknown block and a group that is not editable yet', function () {
        signedIn(builderStaff());

        editorFor($this->a)->call('autosave', 'who_pays')->assertNotFound();
        editorFor($this->a)->call('autosave', 'invoice_schedule')->assertNotFound();
        editorFor($this->a)->call('autosave', 'nonsense')->assertNotFound();
        editorFor($this->a, ['group' => 'delivery'])->call('autosave', 'who_pays')->assertNotFound();
        expect(ContractPart::query()->count())->toBe(0);
    });

    it('refuses the next save after the permission is taken away mid-session', function () {
        $by = signedIn(builderStaff());
        $page = editorFor($this->a)->set('data.client_details.contact_name', 'Karen Lowe');

        $role = $by->roles()->firstOrFail();
        $admin = superAdmin();
        asStaff($admin, fn () => app(StaffRoles::class)->saveRole($role, $role->name, null, ['ViewAny:Contract'], $admin));

        $page->set('data.client_details.contact_name', 'Changed after')->assertForbidden();
        expect(ContractPart::query()->sole()->blocks[0]['data']['contact_name'])->toBe('Karen Lowe');
    });

    it('refuses the next call after the contract grant is taken away mid-session', function () {
        $limited = builderStaff();
        $limited->forceFill(['contracts_limited' => true])->save();
        $access = StaffContractAccess::query()->create(['staff_id' => $limited->id, 'contract_id' => $this->a->id]);
        signedIn($limited);
        $page = editorFor($this->a);

        $access->delete();

        $page->set('data.client_details.contact_name', 'Changed after')->assertNotFound();
        expect(ContractPart::query()->count())->toBe(0);
    });

    it('refuses a changed contract id or token from the browser', function () {
        signedIn(builderStaff());
        $page = editorFor($this->a);

        expect(fn () => $page->set('contractId', $this->b->id))->toThrow(CannotUpdateLockedPropertyException::class)
            ->and(fn () => $page->set('tokens.client_details', 'forged'))->toThrow(CannotUpdateLockedPropertyException::class)
            ->and(fn () => $page->set('keys.client_details', '01JFORGED0000000000000000'))->toThrow(CannotUpdateLockedPropertyException::class);
    });

    it('never lets a save in contract A reach contract B', function () {
        signedIn(builderStaff());
        editorFor($this->a)->set('data.client_details.contact_name', 'Karen Lowe');

        app(ContractContext::class)->set($this->b);
        expect(ContractPart::query()->count())->toBe(0);
        editorFor($this->b)->assertSet('data.client_details.contact_name', null)->assertDontSee('Karen Lowe');
    });

    it('lets an archived contract be read but not changed', function () {
        signedIn(builderStaff());
        $page = editorFor($this->a);
        $this->a->forceFill(['status' => ContractStatus::Archived])->save();

        $page->set('data.client_details.contact_name', 'Karen Lowe')->assertSet('status.client_details.state', 'not_saved')->assertSee('archived');
        expect(ContractPart::query()->count())->toBe(0);
    });
});

describe('the internal label', function () {
    beforeEach(function () {
        $this->by = signedIn(builderStaff());
    });

    it('is not saved until Save label, which appears only when the value changed', function () {
        $page = editorFor($this->a)->assertDontSeeHtml('data-test="save-label"')->set('data.internal_label', 'Bayside Schools 2028');

        $page->assertSeeHtml('data-test="save-label"');
        expect($this->a->fresh()->name)->toBe('Bayside Schools · 2027 uniforms');

        $page->call('saveLabel')->assertDontSeeHtml('data-test="save-label"');
        expect($this->a->fresh()->name)->toBe('Bayside Schools 2028')->and($this->a->fresh()->slug)->toBe($this->a->slug);
    });

    it('shows the refusal for a taken label without naming the other contract, and saves nothing', function () {
        $page = editorFor($this->a)->set('data.internal_label', ' HARBOUR   council ')->call('saveLabel');

        $page->assertSee('Another contract already uses this label. Choose a different one.');
        expect($this->a->fresh()->name)->toBe('Bayside Schools · 2027 uniforms');
    });

    it('refuses view-only staff', function () {
        signedIn(staffWith(['ViewAny:Contract']));

        editorFor($this->a)->set('data.internal_label', 'Something else')->call('saveLabel')->assertForbidden();
        expect($this->a->fresh()->name)->toBe('Bayside Schools · 2027 uniforms');
    });
});

it('has no contract tab bar and no second breadcrumb, and collapses the secondary cards', function () {
    signedIn(builderStaff());

    editorFor($this->a)->assertDontSeeHtml('data-test="area-tabs"')->assertDontSeeHtml('data-test="area-breadcrumb"')
        ->assertSee('Legal name')->assertSee('11 digits')->assertSee('Required. The default invoice recipient.')
        ->assertSee('Starts on publish · no end date (default)')->assertSee('Uses Southern Uniforms’ help details from Business details');
});

it('shows Contracts then the client name in the top bar trail', function () {
    signedIn(builderStaff());
    $this->a->forceFill(['client_name' => 'Alpha Schools Ltd'])->save();

    expect(ContractEditor::trail($this->a->slug))->toBe(['label' => 'Contracts', 'url' => ContractList::getUrl(), 'current' => 'Alpha Schools Ltd'])
        ->and(ContractEditor::trail('nope'))->toBeNull();
});
