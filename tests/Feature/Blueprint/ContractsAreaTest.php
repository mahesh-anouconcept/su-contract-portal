<?php

use App\Auth\StaffRoles;
use App\ContractEngine\Components\ContractBoards;
use App\ContractEngine\Components\FieldGroupUsage;
use App\ContractEngine\Components\Relationships;
use App\Enums\ContractPartName;
use App\Enums\ContractStatus;
use App\Filament\Staff\Pages\ContractBlueprint;
use App\Filament\Staff\Pages\ContractList;
use App\Filament\Staff\Pages\NewContractAssistant;
use App\Filament\Staff\Pages\RelationshipList;
use App\Models\Contract;
use App\Models\ContractPart;
use App\Support\ContractContext;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

beforeEach(function () {
    app(StaffRoles::class)->seedRoles();
    Filament::setCurrentPanel(Filament::getPanel('lunar'));
    $this->a = Contract::factory()->create(['name' => 'Alpha Hotels', 'status' => ContractStatus::Live]);
    $this->b = Contract::factory()->create(['name' => 'Bravo Hospital', 'status' => ContractStatus::Draft]);
    $this->c = Contract::factory()->create(['name' => 'Charlie Foods', 'status' => ContractStatus::Draft]);
    $this->viewer = staffWith(['ViewAny:Contract']);
    $this->admin = staffWith(['ViewAny:Contract', 'Update:Contract', 'Create:Contract', 'Publish:Contract', 'Manage:BlockLibrary', 'Manage:ContractTemplate', 'ViewAny:Audit']);
});

describe('the Contracts list', function () {
    it('lists the contracts with their template, status and last day, for staff who see contracts', function () {
        signedIn($this->viewer);

        $this->get('/admin/contracts')->assertOk()->assertSee('Alpha Hotels')->assertSee('Bravo Hospital')->assertSee('Custom')->assertSee('Last day of ordering')
            ->assertSeeHtml('href="'.ContractBlueprint::urlFor($this->a->slug).'"');
    });

    it('is refused without "See contracts", and sends guests and client people to sign in', function () {
        $this->get('/admin/contracts')->assertRedirect('/admin');
        actAs(clientWorld()['owner']);
        $this->get('/admin/contracts')->assertRedirect('/admin');

        $this->flushSession();
        signedIn(staffMember());
        $this->get('/admin/contracts')->assertForbidden();
    });

    it('shows a limited staff member only their contracts, and refuses the others by address', function () {
        signedIn(limitedStaff(['ViewAny:Contract', 'ViewAny:Audit'], [$this->a]));

        $this->get('/admin/contracts')->assertOk()->assertSee('Alpha Hotels')->assertDontSee('Bravo Hospital');
        $this->get(ContractBlueprint::urlFor($this->a->slug))->assertOk();
        $this->get(ContractBlueprint::urlFor($this->b->slug))->assertNotFound();
        $this->get(ContractBlueprint::tabUrl($this->b->slug, 'history'))->assertNotFound();
    });

    it('sends the old Contract builder address to the list', function () {
        signedIn($this->viewer);
        $this->get('/admin/contract-builder')->assertRedirect('/admin/contracts');
    });

    it('lists Templates, Field groups and Relationships under the Contracts heading only for whoever holds the library permission, with no separate settings page', function () {
        signedIn($this->viewer);
        $this->get('/admin/contracts')->assertDontSee('Contract settings')->assertSee('All contracts')->assertDontSee('Field groups');

        $this->flushSession();
        signedIn($this->admin);
        $this->get('/admin/contracts')->assertDontSee('Contract settings')->assertSee('All contracts')->assertSee('Templates')->assertSee('Field groups')->assertSee('Relationships');
        $this->get('/admin/contract-settings')->assertNotFound();
    });

    it('creates a custom draft from New contract, and only for people who may create', function () {
        signedIn($this->viewer);
        Livewire::test(ContractList::class)->assertActionHidden('create');

        $this->flushSession();
        signedIn($this->admin);
        Livewire::test(ContractList::class)->assertActionVisible('create')->assertActionHasUrl('create', NewContractAssistant::getUrl());
        newBlankContract('Harbour Health')->assertRedirect(ContractBlueprint::tabUrl('harbour-health', ContractBlueprint::STRUCTURE));

        $made = Contract::query()->where('name', 'Harbour Health')->firstOrFail();
        expect($made->status)->toBe(ContractStatus::Draft);
    });
});

describe('the contract settings pages', function () {
    it('open for the library permission and are refused to ordinary staff', function (string $path) {
        $this->get($path)->assertRedirect('/admin');

        signedIn($this->viewer);
        $this->get($path)->assertForbidden();

        $this->flushSession();
        signedIn(staffMember());
        $this->get($path)->assertForbidden();

        $this->flushSession();
        signedIn($this->admin);
        $this->get($path)->assertOk();
    })->with(['/admin/contracts/templates', '/admin/contracts/field-groups', '/admin/contracts/relationships']);

    it('shows Templates as a real list (piece 5), empty until a contract is saved as a template', function () {
        signedIn($this->admin);

        $this->get('/admin/contracts/templates')->assertOk()->assertDontSee('Coming later')->assertSee('No templates yet');
    });

    it('counts the contracts that use a field group, only among the contracts the person may see', function () {
        asStaff($this->admin, function () {
            app(ContractContext::class)->run($this->c, fn () => addComponent('staff_details', $this->admin));
            app(ContractContext::class)->run($this->b, fn () => addComponent('staff_details', $this->admin));
        });

        signedIn($this->admin);
        expect(app(FieldGroupUsage::class)->all()['c:staff_details'])->toHaveCount(2);
        $this->get('/admin/contracts/field-groups/staff-details')->assertOk()->assertSee('Used in (2)')->assertSee('Charlie Foods')->assertSee('Bravo Hospital');

        $this->flushSession();
        $limited = limitedStaff(['ViewAny:Contract', 'Manage:BlockLibrary'], [$this->c]);
        signedIn($limited);
        expect(app(FieldGroupUsage::class)->all()['c:staff_details'])->toHaveCount(1);
        $this->get('/admin/contracts/field-groups/staff-details')->assertSee('Used in (1)')->assertDontSee('Bravo Hospital');
    });
});

describe('the contract page', function () {
    it('shows the five tabs in order and opens on Details, with Structure one tab away', function () {
        signedIn($this->admin);

        $this->get(ContractBlueprint::urlFor($this->b->slug))->assertOk()->assertSeeInOrder(['Details', 'People and sites', 'Structure', 'Preview', 'History'])
            ->assertDontSee('Create field group');
        $this->get(ContractBlueprint::tabUrl($this->b->slug, 'structure'))->assertOk()->assertSee('Create new field group');
        $this->get(ContractBlueprint::tabUrl($this->b->slug, 'details'))->assertOk()->assertDontSee('Create field group');
        $this->get(ContractBlueprint::tabUrl($this->b->slug, 'people'))->assertOk()->assertDontSee('Coming later')->assertSee('Accounts');
        expect(Livewire::test(ContractBlueprint::class, ['contract' => $this->b->slug])->get('tab'))->toBe('details');
    });

    it('lists only this contract’s history, and needs "See activity"', function () {
        foreach ([[$this->a, 'Alpha renamed'], [$this->b, 'Bravo renamed']] as [$contract, $name]) {
            app(ContractContext::class)->run($contract, fn () => $contract->forceFill(['name' => $name])->save());
        }

        signedIn($this->admin);
        $this->get(ContractBlueprint::tabUrl($this->a->slug, 'history'))->assertOk()->assertSee('Contract #'.$this->a->id)->assertDontSee('Contract #'.$this->b->id);

        $this->flushSession();
        signedIn($this->viewer);
        $this->get(ContractBlueprint::tabUrl($this->a->slug, 'history'))->assertOk()->assertDontSee('Contract #'.$this->a->id);

        $this->flushSession();
        signedIn(limitedStaff(['ViewAny:Contract', 'ViewAny:Audit'], [$this->a]));
        $this->get(ContractBlueprint::tabUrl($this->b->slug, 'history'))->assertNotFound();
        $this->get(ContractBlueprint::tabUrl($this->a->slug, 'history'))->assertOk()->assertSee('Contract #'.$this->a->id);
    });

    it('shows Go live in the header on a draft only, never ticks Details, and lists the real reasons when Go live is blocked', function () {
        signedIn($this->admin);

        $this->get(ContractBlueprint::urlFor($this->a->slug))->assertDontSee('tab=golive', false);
        $this->get(ContractBlueprint::urlFor($this->b->slug))->assertSee('class="cb-golive"', false)->assertSee('tab=golive', false)->assertDontSee('wire:click="goLive"', false)->assertDontSee('Actions required');

        $page = Livewire::test(ContractBlueprint::class, ['contract' => $this->b->slug])->call('goLive');
        $page->assertSee('Actions required before Go live')->assertSee('Client details')->assertSee('Main admin');
        expect($page->get('requiredOpen'))->toBeTrue();
        expect(preg_match('/✓\s*Details/u', $page->html()))->toBe(0);
    });

    it('refuses Go live to people who may not publish, and on a live contract', function () {
        signedIn(staffWith(['ViewAny:Contract', 'Update:Contract']));
        Livewire::test(ContractBlueprint::class, ['contract' => $this->b->slug])->call('goLive')->assertForbidden();

        $this->flushSession();
        signedIn($this->admin);
        Livewire::test(ContractBlueprint::class, ['contract' => $this->a->slug])->call('goLive')->assertForbidden();
    });
});

describe('relationships', function () {
    beforeEach(function () {
        app(ContractContext::class)->set($this->c);
        addBlueprintBlock(ContractPartName::PeopleAccounts->value, 'Sites', [bpList('Site name', ['North', 'South'])], $this->admin);
        addBlueprintBlock(ContractPartName::PeopleAccounts->value, 'Staff', [bpField('Site', 'choice', ['choices' => ['x']])], $this->admin);
        $board = app(ContractContext::class)->run($this->c, fn () => app(ContractBoards::class)->board(false));
        $sites = collect($board['cards'])->firstWhere('name', 'Sites');
        $staff = collect($board['cards'])->firstWhere('name', 'Staff');
        $this->ids = ['sitesCard' => $sites['id'], 'siteName' => $sites['fields'][0]['id'], 'staffCard' => $staff['id'], 'site' => $staff['fields'][0]['id']];
    });

    function relationshipsOf(Contract $contract): array
    {
        return collect(asStaff(staffWith(['ViewAny:Contract', 'Manage:BlockLibrary']), fn () => app(Relationships::class)->all()))->firstWhere('slug', $contract->slug)['relationships'];
    }

    it('saves a relationship through the builder path, lists it as a sentence, and audits the change', function () {
        signedIn($this->admin);
        Livewire::test(RelationshipList::class)->call('saveRelationship', $this->c->slug, $this->ids['staffCard'], $this->ids['site'], 'from', $this->ids['sitesCard'], $this->ids['siteName'])
            ->assertReturned(fn (array $r): bool => $r['ok'] === true);

        $listed = relationshipsOf($this->c);
        expect($listed)->toHaveCount(1)->and($listed[0]['this'])->toBe('Staff › Site')->and($listed[0]['sentence'])->toBe('takes its choices from')->and($listed[0]['that'])->toBe('Sites › Site name');
        $this->get('/admin/contracts/relationships')->assertSee('takes its choices from');
        expect(DB::table('audits')->where('auditable_type', ContractPart::class)->where('event', 'updated')->where('contract_id', $this->c->id)->exists())->toBeTrue();
    });

    it('refuses a field that points at its own card, with the builder’s own message', function () {
        signedIn($this->admin);
        Livewire::test(RelationshipList::class)->call('saveRelationship', $this->c->slug, $this->ids['staffCard'], $this->ids['site'], 'from', $this->ids['staffCard'], $this->ids['site'])
            ->assertReturned(fn (array $r): bool => $r['ok'] === false && str_contains($r['message'], 'own component'));
        expect(relationshipsOf($this->c))->toBe([]);
    });

    it('refuses people without the library permission or without "Change how a contract is set up", and a contract they may not see', function () {
        signedIn($this->viewer);
        Livewire::test(RelationshipList::class)->assertForbidden();

        $this->flushSession();
        signedIn(staffWith(['ViewAny:Contract', 'Manage:BlockLibrary']));
        Livewire::test(RelationshipList::class)->call('saveRelationship', $this->c->slug, $this->ids['staffCard'], $this->ids['site'], 'from', $this->ids['sitesCard'], $this->ids['siteName'])->assertForbidden();

        $this->flushSession();
        signedIn(limitedStaff(['ViewAny:Contract', 'Update:Contract', 'Manage:BlockLibrary'], [$this->a]));
        Livewire::test(RelationshipList::class)->call('saveRelationship', $this->c->slug, $this->ids['staffCard'], $this->ids['site'], 'from', $this->ids['sitesCard'], $this->ids['siteName'])->assertNotFound();
        expect(relationshipsOf($this->c))->toBe([]);
    });

    it('refuses a card and field of another contract in a save for this one', function () {
        signedIn($this->admin);
        Livewire::test(RelationshipList::class)->call('saveRelationship', $this->b->slug, $this->ids['staffCard'], $this->ids['site'], 'from', $this->ids['sitesCard'], $this->ids['siteName'])
            ->assertReturned(fn (array $r): bool => $r['ok'] === false);
        expect(relationshipsOf($this->c))->toBe([])->and(relationshipsOf($this->b))->toBe([]);
    });
});
