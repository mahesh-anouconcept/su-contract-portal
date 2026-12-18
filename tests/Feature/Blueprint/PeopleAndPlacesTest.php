<?php

use App\Auth\ClientAccess;
use App\Auth\ClientAccessRefused;
use App\Auth\ClientPermissions as P;
use App\Auth\PeopleCsvImport;
use App\Auth\Recipients;
use App\Auth\StaffRoles;
use App\ContractEngine\Blocks\AccessCeilingBlock;
use App\ContractEngine\Components\ComponentCatalogue;
use App\ContractEngine\Components\ContractBoards;
use App\ContractEngine\Components\GoLiveChecklist;
use App\ContractEngine\Components\RequiredFieldGroups;
use App\ContractEngine\ContractRulesRefused;
use App\ContractEngine\ContractSnapshot;
use App\ContractEngine\StructureLimits;
use App\Enums\ContractStatus;
use App\Enums\WhoOrders;
use App\Filament\Staff\Pages\ContractBlueprint;
use App\Filament\Staff\Pages\PersonRecord;
use App\Models\Account;
use App\Models\ClientRole;
use App\Models\Contract;
use App\Models\ContractPart;
use App\Models\Membership;
use App\Models\UserInvitation;
use App\Orders\OrderRules;
use App\Orders\WhoMayOrder;
use App\People\PersonFieldValues;
use App\People\StaffDetailLists;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Lunar\Admin\Models\Staff;

/*
 * Piece 2 of the contract builder plan: People and places as one section (organisation shape, sites, and "Who signs in and orders?",
 * asked only there), the Staff details lists that people really pick from, and an import that never drops a column silently.
 */

beforeEach(function () {
    Notification::fake();
    app(StaffRoles::class)->seedRoles();
    usePanel('lunar');
    $this->admin = staffWith(['ViewAny:Contract', 'Update:Contract', 'Create:Contract', 'Publish:Contract', 'ViewAny:Membership', 'Create:Membership', 'ViewAny:Account']);
    $this->viewer = staffWith(['ViewAny:Contract', 'ViewAny:Membership']);
    $this->a = Contract::factory()->create(['name' => 'Alpha', 'status' => ContractStatus::Draft]);
    $this->b = Contract::factory()->create(['name' => 'Bravo', 'status' => ContractStatus::Draft]);
});

/**
 * A contract saved before piece 2: an "Account structure" card without the who-orders question, its limits and a Sites card; and a Who
 * can order card that still holds "Who places orders" as a built-in field, with its answer in the block (written to the table as it
 * was then: today's catalogue no longer lets a card gain that field).
 */
function oldPeopleCards(Contract $contract, Staff $by, ?string $whoOrders = 'people'): void
{
    inContract($contract, function () use ($by, $whoOrders): void {
        $account = ComponentCatalogue::card('account_structure');
        $account['data']['name'] = 'Account structure';
        $account['data']['fields'] = array_values(array_filter($account['data']['fields'], fn (array $field): bool => $field['engine'] !== 'who_orders'));
        $limits = ['type' => 'structure_limits', 'key' => null, 'data' => ['levels' => 3, 'level_names' => [], 'clients_add_branches' => false, 'max_branches' => 4, 'max_users' => null, 'max_users_per_branch' => null]];

        saveBlueprintPart('people_accounts', [$limits, $account, ['type' => 'branches', 'key' => null, 'data' => ['label' => 'Store']], ComponentCatalogue::card('sites')], $by);
        saveBlueprintPart('ordering', [['type' => 'who_can_order', 'key' => null, 'data' => array_filter(['who_orders' => $whoOrders, 'order_edit_hours' => 24])], ComponentCatalogue::card('who_can_order')], $by);

        $part = ContractPart::query()->where('part', 'ordering')->firstOrFail();
        $blocks = $part->blocks;

        foreach ($blocks as $at => $block) {
            if (($block['data']['component'] ?? null) === 'who_can_order') {
                $blocks[$at]['data']['fields'][0] = [...$block['data']['fields'][0], 'label' => 'Who places orders', 'type' => 'choice', 'engine' => 'who_orders', 'choices' => ['People order for themselves', 'Admins order for other people', 'Both']];
            }
        }

        $part->forceFill(['blocks' => $blocks])->save();
    });
}

/** The People and places draft data of the contract in context, as stored. */
function storedLimits(): array
{
    return collect(ContractPart::query()->where('part', 'people_accounts')->first()->blocks)->firstWhere('type', 'structure_limits')['data'];
}

/** Answers "Who signs in and orders?" (people, others or both) on the draft of the contract in context, through the engine's normal save. */
function setWhoSignsIn(string $who, Staff $by): void
{
    $blocks = ContractPart::query()->where('part', 'people_accounts')->first()?->blocks ?? [];
    $found = false;

    foreach ($blocks as $at => $block) {
        if ($block['type'] === 'structure_limits') {
            $blocks[$at]['data']['who_orders'] = $who;
            $found = true;
        }
    }

    $found || $blocks[] = ['type' => 'structure_limits', 'key' => null, 'data' => [...ComponentCatalogue::find('account_structure')['defaults'], 'who_orders' => $who]];
    saveBuilderPart('people_accounts', $blocks, $by);
}

function detailSteps(object $page): array
{
    return (new ReflectionMethod($page->instance(), 'detailSteps'))->invoke($page->instance());
}

describe('one section on Structure and one step on Details', function () {
    it('shows People and places with Sites inside it, and fills both in on one step', function () {
        inContract($this->a, fn () => asStaff($this->admin, fn () => app(RequiredFieldGroups::class)->ensure($this->admin)));
        signedIn($this->admin);

        $page = Livewire::withQueryParams(['tab' => 'details', 'step' => 'structure_limits'])->test(ContractBlueprint::class, ['contract' => $this->a->slug]);
        $cards = $page->instance()->board()['cards'];
        $at = collect($cards)->search(fn (array $card): bool => $card['name'] === 'People and places');

        expect($at)->not->toBeFalse()
            ->and($cards[$at]['locked'])->toBeTrue()
            ->and(array_column($cards[$at]['fields'], 'label'))->toContain('Who signs in and orders')
            ->and($cards[$at + 1]['name'])->toBe('Sites')
            ->and($cards[$at + 1]['within'])->toBe($cards[$at]['id']);

        $step = collect(detailSteps($page))->firstWhere('key', 'structure_limits');
        expect($step['label'])->toBe('People and places')
            ->and(array_column($step['entries'], 'type'))->toBe(['structure_limits', 'branches'])
            ->and(collect(detailSteps($page))->pluck('key')->all())->not->toContain('branches');

        $page->assertSee('Who signs in and orders?')->assertSee('Everyone orders for themselves')->assertSee('Only managers, for their staff')->assertSee('What do they call a branch?');

        // Asked only here: the Who can order step no longer asks who orders.
        Livewire::withQueryParams(['tab' => 'details', 'step' => 'who_can_order'])->test(ContractBlueprint::class, ['contract' => $this->a->slug])
            ->assertDontSee('Who orders?')->assertDontSee('Admins order for other people')->assertSee('Order can be changed for');
    });

    it('keeps Sites, which every contract needs, and offers neither part in Add a field group', function () {
        inContract($this->a, fn () => asStaff($this->admin, fn () => app(RequiredFieldGroups::class)->ensure($this->admin)));
        signedIn($this->admin);
        $page = Livewire::test(ContractBlueprint::class, ['contract' => $this->a->slug]);
        $sites = collect($page->instance()->board()['cards'])->firstWhere('name', 'Sites');

        $result = $page->instance()->removeCard($sites['id']);
        $offered = collect($page->instance()->board()['library'])->where('used', false)->where('required', false)->pluck('name')->all();

        expect($result['ok'])->toBeFalse()->and($result['message'])->toContain('can’t be removed')
            ->and($offered)->not->toContain('Sites', 'People and places');
    });

    it('saves the answer on the draft, and an older block with none is not managers only', function () {
        oldPeopleCards($this->a, $this->admin);

        expect(inContract($this->a, fn () => app(StructureLimits::class)->managersOnly()))->toBeFalse();

        inContract($this->a, fn () => setWhoSignsIn('others', $this->admin));

        expect(inContract($this->a, fn () => app(StructureLimits::class)->managersOnly()))->toBeTrue()
            ->and(inContract($this->b, fn () => app(StructureLimits::class)->managersOnly()))->toBeFalse();

        inContract($this->a, fn () => setWhoSignsIn('both', $this->admin));
        expect(inContract($this->a, fn () => app(StructureLimits::class)->managersOnly()))->toBeFalse();

        expect(fn () => inContract($this->a, fn () => setWhoSignsIn('nobody', $this->admin)))->toThrow(ValidationException::class);
    });
});

describe('older contracts', function () {
    it('maps an Account structure card, its Sites and the Who can order answer onto People and places once, audited, keeping every value', function () {
        oldPeopleCards($this->a, $this->admin);
        oldPeopleCards($this->b, $this->admin);
        $before = inContract($this->a, fn () => storedLimits());
        $sitesKey = inContract($this->a, fn () => collect(ContractPart::query()->where('part', 'people_accounts')->first()->blocks)->firstWhere('data.component', 'sites')['key']);
        $otherAudits = DB::table('audits')->where('contract_id', $this->b->id)->count();

        $names = inContract($this->a, fn () => asStaff($this->admin, fn () => app(RequiredFieldGroups::class)->ensure($this->admin)));
        $blocks = inContract($this->a, fn () => ContractPart::query()->where('part', 'people_accounts')->first()->blocks);
        $card = collect($blocks)->firstWhere('data.component', 'account_structure');
        $ordering = inContract($this->a, fn () => collect(ContractPart::query()->where('part', 'ordering')->first()->blocks)->firstWhere('data.component', 'who_can_order'));
        $audits = DB::table('audits')->where('contract_id', $this->a->id)->count();

        expect($names)->toContain('People and places')
            ->and($card['data']['name'])->toBe('People and places')
            ->and(collect($card['data']['fields'])->firstWhere('engine', 'who_orders')['key'])->toBeString()
            ->and(collect($blocks)->firstWhere('data.component', 'sites')['key'])->toBe($sitesKey)
            ->and(array_column($ordering['data']['fields'], 'engine'))->toBe(['order_edit_hours'])
            ->and(inContract($this->a, fn () => storedLimits()))->toEqual([...$before, 'who_orders' => 'people'])
            ->and(inContract($this->a, fn () => app(StructureLimits::class)->managersOnly()))->toBeFalse()
            ->and(DB::table('audits')->where('contract_id', $this->a->id)->where('user_id', $this->admin->getKey())->where('event', 'updated')->exists())->toBeTrue();

        // Once: a second run changes nothing and writes no audit row. The other contract is untouched.
        expect(inContract($this->a, fn () => asStaff($this->admin, fn () => app(RequiredFieldGroups::class)->ensure($this->admin))))->toBe([])
            ->and(DB::table('audits')->where('contract_id', $this->a->id)->count())->toBe($audits)
            ->and(inContract($this->a, fn () => app(RequiredFieldGroups::class)->outdated()))->toBe([])
            ->and(inContract($this->b, fn () => app(RequiredFieldGroups::class)->outdated()))->toEqualCanonicalizing(['account_structure', 'who_can_order'])
            ->and(DB::table('audits')->where('contract_id', $this->b->id)->count())->toBe($otherAudits);
    });

    it('adds People and places and Sites to a contract that has neither', function () {
        $added = inContract($this->a, fn () => asStaff($this->admin, fn () => app(RequiredFieldGroups::class)->ensure($this->admin)));
        $components = inContract($this->a, fn () => collect(ContractPart::query()->where('part', 'people_accounts')->first()->blocks)->pluck('data.component')->filter()->values()->all());

        // Nothing to carry over, so nothing is guessed: the question waits for an answer, and Go live says so.
        expect($added)->toContain('People and places', 'Sites')->and($components)->toContain('account_structure', 'sites')
            ->and(inContract($this->a, fn () => storedLimits()))->not->toHaveKey('who_orders')
            ->and(inContract($this->a, fn () => app(GoLiveChecklist::class)->items()))->toContain(['group' => 'People and places', 'text' => 'choose who signs in and orders', 'where' => 'details']);
    });

    it('leaves the question unanswered when the old Who can order holds no answer, and lists nothing to map', function () {
        oldPeopleCards($this->a, $this->admin, whoOrders: null);
        inContract($this->a, fn () => asStaff($this->admin, fn () => app(RequiredFieldGroups::class)->ensure($this->admin)));

        expect(inContract($this->a, fn () => storedLimits()))->not->toHaveKey('who_orders')
            ->and(inContract($this->a, fn () => app(RequiredFieldGroups::class)->outdated()))->toBe([]);
    });

    it('puts an added People and places in its natural place, not at the end', function () {
        inContract($this->a, function (): void {
            addComponent('returns', $this->admin);
            addComponent('client_details', $this->admin);
            asStaff($this->admin, fn () => app(RequiredFieldGroups::class)->ensure($this->admin));
        });
        $names = inContract($this->a, fn () => collect(app(ContractBoards::class)->board(false)['cards'])->pluck('name')->all());

        expect(array_search('People and places', $names, true))->toBeLessThan(array_search('Returns', $names, true))
            ->and(array_search('People and places', $names, true))->toBeGreaterThan(array_search('Client details', $names, true));
    });

    it('takes off the interim Who logs in field and carries the Who can order answer', function () {
        oldPeopleCards($this->a, $this->admin, whoOrders: 'both');
        inContract($this->a, function (): void {
            $part = ContractPart::query()->where('part', 'people_accounts')->firstOrFail();
            $blocks = $part->blocks;

            foreach ($blocks as $at => $block) {
                if (($block['data']['component'] ?? null) === 'account_structure') {
                    $blocks[$at]['data']['fields'][] = [...$block['data']['fields'][0], 'key' => null, 'label' => 'Who logs in', 'type' => 'choice', 'engine' => 'who_logs_in', 'choices' => ['Everyone', 'Managers only']];
                }
            }

            $part->forceFill(['blocks' => $blocks])->save();
            asStaff($this->admin, fn () => app(RequiredFieldGroups::class)->ensure($this->admin));
        });
        $card = inContract($this->a, fn () => collect(ContractPart::query()->where('part', 'people_accounts')->first()->blocks)->firstWhere('data.component', 'account_structure'));

        expect(array_column($card['data']['fields'], 'engine'))->not->toContain('who_logs_in')->toContain('who_orders')
            ->and(inContract($this->a, fn () => storedLimits())['who_orders'] ?? null)->toBe('both');
    });

    it('changes nothing when someone who may only look opens the contract', function () {
        oldPeopleCards($this->a, $this->admin);
        $audits = DB::table('audits')->where('contract_id', $this->a->id)->count();

        signedIn($this->viewer);
        Livewire::test(ContractBlueprint::class, ['contract' => $this->a->slug]);

        expect(DB::table('audits')->where('contract_id', $this->a->id)->count())->toBe($audits)
            ->and(inContract($this->a, fn () => app(RequiredFieldGroups::class)->outdated()))->toEqualCanonicalizing(['account_structure', 'who_can_order']);

        expect(fn () => inContract($this->a, fn () => asStaff($this->viewer, fn () => app(RequiredFieldGroups::class)->ensure($this->viewer))))->toThrow(AuthorizationException::class);
    });
});

describe('only managers sign in', function () {
    beforeEach(function () {
        foreach ([$this->a, $this->b] as $contract) {
            inContract($contract, function (): void {
                $head = Account::factory()->create(['name' => 'Head office']);
                Account::factory()->create(['name' => 'East', 'parent_id' => $head->id]);
                ClientRole::factory()->create(['name' => 'User', 'level' => 10]);
            });
        }
    });

    it('lets staff add a person without a sign-in or invitation when only managers sign in', function () {
        inContract($this->a, fn () => setWhoSignsIn('others', $this->admin));
        [$east, $role] = inContract($this->a, fn () => [Account::query()->where('name', 'East')->value('id'), ClientRole::query()->value('id')]);

        $person = asStaff($this->admin, fn () => app(Recipients::class)->addByStaff($this->a, 'Sam Floor', $east, $role, $this->admin));

        expect($person->is_recipient)->toBeTrue()
            ->and($person->contract_id)->toBe($this->a->id)
            ->and($person->user->email)->toEndWith('@recipients.invalid')
            ->and(UserInvitation::query()->withoutGlobalScopes()->where('membership_id', $person->id)->exists())->toBeFalse()
            ->and(DB::table('audits')->where('auditable_type', Membership::class)->where('auditable_id', $person->id)->where('event', 'created')->exists())->toBeTrue();
    });

    it('refuses it when everyone signs in, without the permission, and with another contract’s account', function () {
        [$east, $role] = inContract($this->a, fn () => [Account::query()->where('name', 'East')->value('id'), ClientRole::query()->value('id')]);
        $bEast = inContract($this->b, fn () => Account::query()->where('name', 'East')->value('id'));
        $count = Membership::query()->withoutGlobalScopes()->count();

        expect(fn () => asStaff($this->admin, fn () => app(Recipients::class)->addByStaff($this->a, 'Sam Floor', $east, $role, $this->admin)))
            ->toThrow(ClientAccessRefused::class, 'Everyone in this contract signs in');

        inContract($this->a, fn () => setWhoSignsIn('others', $this->admin));
        $noInvite = staffWith(['ViewAny:Contract', 'Update:Contract']);

        expect(fn () => asStaff($noInvite, fn () => app(Recipients::class)->addByStaff($this->a, 'Sam Floor', $east, $role, $noInvite)))->toThrow(AuthorizationException::class)
            ->and(fn () => asStaff($this->admin, fn () => app(Recipients::class)->addByStaff($this->a, 'Sam Floor', $bEast, $role, $this->admin)))->toThrow(ClientAccessRefused::class, 'Choose one of this contract’s accounts')
            ->and(Membership::query()->withoutGlobalScopes()->count())->toBe($count);
    });

    it('imports a row with no email as a person without a sign-in, and a row with an email as an invitation', function () {
        inContract($this->a, fn () => setWhoSignsIn('others', $this->admin));
        signedIn($this->admin);
        fakeBreachCheck();

        $report = app(PeopleCsvImport::class)->import($this->a, "name,email,account,role\nMia Manager,mia@example.test,East,User\nSam Floor,,East,User\n", true, $this->admin);
        $sam = inContract($this->a, fn () => Membership::query()->whereHas('user', fn ($user) => $user->where('name', 'Sam Floor'))->first());

        expect($report['created'])->toBe(2)->and($report['without_login'])->toBe(1)->and($report['held'])->toBe(1)->and($report['errors'])->toBe([])
            ->and($sam->is_recipient)->toBeTrue();
    });

    it('still needs an email in the import when everyone signs in', function () {
        signedIn($this->admin);
        $report = app(PeopleCsvImport::class)->import($this->a, "name,email,account,role\nSam Floor,,East,User\n", false, $this->admin);

        expect($report['created'])->toBe(0)->and($report['errors'][0]['message'])->toBe('Enter an email address.');
    });

    it('lets a manager order for a person with no sign-in, and add one under their own branch', function () {
        $w = clientWorld();
        $people = [
            ['type' => 'staff_details', 'data' => ['departments' => [], 'job_titles' => [], 'employment_types' => []]],
            ['type' => 'branches', 'data' => ['label' => 'Branch']],
            ['type' => 'structure_limits', 'data' => [...ComponentCatalogue::find('account_structure')['defaults'], 'who_orders' => 'others']],
        ];
        $version = publishContractVersion([...orderRuleParts(whoOrders: 'both'), 'people_accounts' => $people], legacy: true);
        grantClientPermissions($w['branchAdminRole'], [P::ORDER_FOR_OTHERS]);

        $sam = asStaff($this->admin, fn () => app(Recipients::class)->addByStaff($w['contract'], 'Sam Floor', $w['east']->id, $w['userRole']->id, $this->admin));
        actAs($w['eastAdmin']);
        app(WhoMayOrder::class)->assertMayOrder($w['eastAdmin'], $sam, $version);
        $kai = app(Recipients::class)->add('Kai Floor', $w['east']->id, $w['eastAdmin']);

        expect($kai->is_recipient)->toBeTrue()
            ->and(app(ClientAccess::class)->canSee($w['eastAdmin'], $sam))->toBeTrue()
            ->and(app(ClientAccess::class)->canSee($w['westAdmin'], $sam))->toBeFalse();

        // The People and places answer reached the version: Who can order there is "others", whatever the draft's block held.
        expect(OrderRules::whoOrders($version))->toBe(WhoOrders::Others);

        // Never sideways: the West admin may not order for East's staff.
        expect(fn () => app(WhoMayOrder::class)->assertMayOrder($w['westAdmin'], $sam, $version))->toThrow(AuthorizationException::class);
    });

    it('keeps everyone contracts as they were: a recipient only under a sub-agent account', function () {
        $w = orderWorld(legacy: true);
        grantClientPermissions($w['branchAdminRole'], [P::ORDER_FOR_OTHERS]);
        actAs($w['eastAdmin']);

        expect(fn () => app(Recipients::class)->add('Kai Floor', $w['east']->id, $w['eastAdmin']))->toThrow(ClientAccessRefused::class, 'sub-agent');
    });

    it('publishes the People and places answer as the contract’s who orders, and refuses a contract with no answer', function () {
        $by = builderStaff();
        inContract($this->a, function () use ($by): void {
            completeContract($by, ['ordering' => [
                ['type' => 'who_can_order', 'data' => ['who_orders' => 'people', 'order_edit_hours' => 24]],
                ['type' => 'approval', 'data' => ['mode' => 'su', 'expiry_days' => 14]],
            ]]);
            setWhoSignsIn('others', $by);
        });

        $parts = fn (array $limits) => builderBlocks([
            'people_accounts' => [...builderBlocks()['people_accounts'], ['type' => 'structure_limits', 'data' => $limits]],
            'ordering' => [['type' => 'who_can_order', 'data' => ['who_orders' => 'people', 'order_edit_hours' => 24]], ['type' => 'approval', 'data' => ['mode' => 'su', 'expiry_days' => 14]]],
        ]);
        $version = inContract($this->a, fn () => publishContractVersion($parts(limitsBlock(['who_orders' => 'others'])), by: $by, legacy: true));

        expect(OrderRules::whoOrders($version))->toBe(WhoOrders::Others)
            ->and(ContractSnapshot::ceiling($version->snapshot))->toContain(P::ORDER_FOR_OTHERS)
            ->and(inContract($this->a, fn () => app(StructureLimits::class)->managersOnly()))->toBeTrue();

        expect(fn () => inContract($this->b, function () use ($parts, $by) {
            completeContract($by);

            return publishContractVersion($parts(array_diff_key(limitsBlock(), ['who_orders' => true])), by: $by, legacy: true);
        }))->toThrow(ContractRulesRefused::class);
    });
});

describe('who orders for whom is asked once', function () {
    it('does not offer Order for other people on Main admin, and says where it is set', function () {
        expect(AccessCeilingBlock::tickable())->not->toHaveKey(P::ORDER_FOR_OTHERS)
            ->and(ComponentCatalogue::find('main_admin')['fields'][0]['choices'])->not->toContain(P::LABELS[P::ORDER_FOR_OTHERS]);

        inContract($this->a, fn () => completeContract($this->admin));
        signedIn($this->admin);

        Livewire::withQueryParams(['tab' => 'details', 'step' => 'access_ceiling'])->test(ContractBlueprint::class, ['contract' => $this->a->slug])
            ->assertDontSeeHtml('value="'.P::ORDER_FOR_OTHERS.'"')
            ->assertSee('Order for other people: allowed, from People and places (“Both”).');
    });

    it('sets ordering for others in the published version from the who orders answer, whatever was ticked', function (string $who, array $ticked, bool $allowed) {
        $w = clientWorld();
        $version = publishContractVersion([...contractParts(), 'client_access' => [['type' => 'access_ceiling', 'data' => ['permissions' => $ticked]]], 'ordering' => orderRuleParts(whoOrders: $who)['ordering']], legacy: true);

        expect(in_array(P::ORDER_FOR_OTHERS, ContractSnapshot::ceiling($version->snapshot), true))->toBe($allowed)
            ->and(in_array(P::ORDER_OWN, ContractSnapshot::ceiling($version->snapshot), true))->toBeTrue();

        // The main admin holds the whole ceiling, so they may order for others exactly when the answer says so.
        expect(app(ClientAccess::class)->can($w['owner'], P::ORDER_FOR_OTHERS))->toBe($allowed);
    })->with([
        'people, ticked' => ['people', [P::ORDER_OWN, P::ORDER_FOR_OTHERS], false],
        'others, not ticked' => ['others', [P::ORDER_OWN], true],
        'both, not ticked' => ['both', [P::ORDER_OWN], true],
    ]);

    it('changes nothing for clients until the next publish', function () {
        $w = orderWorld(whoOrders: 'both', legacy: true);
        $by = builderStaff();
        saveBuilderPart('ordering', orderRuleParts(whoOrders: 'people')['ordering'], $by);
        app(ClientAccess::class)->forgetCeilings();

        expect(app(ClientAccess::class)->can($w['owner'], P::ORDER_FOR_OTHERS))->toBeTrue();
    });
});

describe('Staff details lists are real', function () {
    beforeEach(function () {
        foreach ([$this->a, $this->b] as $contract) {
            inContract($contract, fn () => completeContract($this->admin, ['people_accounts' => [
                ['type' => 'staff_details', 'data' => ['departments' => $contract->is($this->a) ? ['Kitchen', 'Front of house'] : ['Laundry'], 'job_titles' => ['Chef'], 'employment_types' => []]],
                ['type' => 'branches', 'data' => ['label' => 'Branch']],
            ]]));
        }

        $this->person = inContract($this->a, fn () => seat(Account::factory()->create(['name' => 'Head office'])));
        $this->other = inContract($this->b, fn () => seat(Account::factory()->create(['name' => 'Head office'])));
    });

    it('picks the department and job title from the lists on the People record, audited; an unused list is not asked', function () {
        signedIn($this->admin);

        $page = Livewire::withQueryParams(['membership' => $this->person->id])->test(PersonRecord::class);
        $inputs = (new ReflectionMethod($page->instance(), 'staffDetailInputs'))->invoke($page->instance());

        expect(array_map(fn ($input) => $input->getName(), $inputs))->toBe(['staff.department', 'staff.job_role'])
            ->and($inputs[0]->getOptions())->toBe(['Kitchen' => 'Kitchen', 'Front of house' => 'Front of house']);

        $page->callAction('editDetails', ['staff' => ['department' => 'Kitchen', 'job_role' => 'Chef', 'employment_type' => 'Casual']])->assertHasNoActionErrors();

        $fresh = Membership::query()->withoutGlobalScopes()->find($this->person->id);
        expect($fresh->department)->toBe('Kitchen')->and($fresh->job_role)->toBe('Chef')->and($fresh->employment_type)->toBeNull()
            ->and(DB::table('audits')->where('auditable_type', Membership::class)->where('auditable_id', $this->person->id)->where('event', 'updated')->exists())->toBeTrue();
    });

    it('refuses a value that is not on the list, another contract’s list, and an unused list', function () {
        $lists = fn (array $input) => inContract($this->a, fn () => asStaff($this->admin, fn () => app(StaffDetailLists::class)->save($this->person, $input, $this->admin)));

        expect(fn () => $lists(['department' => 'Laundry']))->toThrow(ValidationException::class, 'isn’t on this contract’s Department list')
            ->and(fn () => $lists(['employment_type' => 'Casual']))->toThrow(ValidationException::class, 'doesn’t use Employment type');

        expect($lists(['department' => 'kitchen'])->department)->toBe('Kitchen');
    });

    it('refuses a staff member who may not change contracts, and a person of another contract', function () {
        signedIn($this->viewer);
        Livewire::withQueryParams(['membership' => $this->person->id])->test(PersonRecord::class)->assertActionHidden('editDetails');

        expect(fn () => inContract($this->a, fn () => asStaff($this->viewer, fn () => app(StaffDetailLists::class)->save($this->person, ['department' => 'Kitchen'], $this->viewer))))->toThrow(AuthorizationException::class)
            ->and(fn () => inContract($this->a, fn () => asStaff($this->admin, fn () => app(StaffDetailLists::class)->save($this->other, ['department' => 'Kitchen'], $this->admin))))->toThrow(AuthorizationException::class);

        expect(Membership::query()->withoutGlobalScopes()->find($this->other->id)->department)->toBeNull();
    });

    it('checks the lists in the People import, row by row, with a clear message', function () {
        signedIn($this->admin);
        fakeBreachCheck();

        $report = app(PeopleCsvImport::class)->import($this->a, "name,email,account,role,department,job title,employment type\n"
            ."Ann Lee,ann@example.test,Head office,User,front of house,Chef,\n"
            ."Bob Ray,bob@example.test,Head office,User,Laundry,,\n"
            ."Cat Moe,cat@example.test,Head office,User,,,Casual\n", false, $this->admin);
        $ann = inContract($this->a, fn () => Membership::query()->whereHas('user', fn ($user) => $user->where('email', 'ann@example.test'))->first());

        expect($report['created'])->toBe(1)
            ->and($report['errors'])->toBe([
                ['row' => 3, 'message' => '“Laundry” isn’t on this contract’s Department list. Choose one of: Kitchen, Front of house.'],
                ['row' => 4, 'message' => 'This contract doesn’t use Employment type: its list on Staff details is empty. Leave it empty, or add the list first.'],
            ])
            ->and($ann->department)->toBe('Front of house')->and($ann->job_role)->toBe('Chef');
    });
});

describe('the People import never drops a column silently', function () {
    beforeEach(function () {
        foreach ([$this->a, $this->b] as $contract) {
            inContract($contract, function (): void {
                Account::factory()->create(['name' => 'Head office']);
                ClientRole::factory()->create(['name' => 'User', 'level' => 10]);
                asStaff($this->admin, fn () => app(RequiredFieldGroups::class)->ensure($this->admin));
            });
        }

        $this->csv = "name,email,account,Shirt size,Locker\nAnn Lee,ann@example.test,Head office,M,\nBob Ray,bob@example.test,Head office,L,\n";
        $this->inviter = staffWith(['ViewAny:Contract', 'ViewAny:Membership', 'Create:Membership']);
        fakeBreachCheck();
    });

    it('lists each unknown column with how many rows hold a value, and saves nothing until each is answered', function () {
        signedIn($this->inviter);
        $people = Membership::query()->withoutGlobalScopes()->count();

        expect(app(PeopleCsvImport::class)->unknownColumns($this->a, $this->csv, $this->inviter))->toBe([
            ['column' => 'shirt size', 'label' => 'Shirt size', 'rows' => 2],
            ['column' => 'locker', 'label' => 'Locker', 'rows' => 0],
        ]);

        expect(fn () => app(PeopleCsvImport::class)->import($this->a, $this->csv, false, $this->inviter, ['shirt size' => PeopleCsvImport::IGNORE]))
            ->toThrow(ClientAccessRefused::class, 'This contract has no field for “Locker”. Choose Add it or Ignore it for each.')
            ->and(Membership::query()->withoutGlobalScopes()->count())->toBe($people);
    });

    it('imports the rest when the columns are ignored, and adds no field', function () {
        signedIn($this->inviter);
        $fields = inContract($this->a, fn () => app(PersonFieldValues::class)->fields());

        $report = app(PeopleCsvImport::class)->import($this->a, $this->csv, false, $this->inviter, ['shirt size' => PeopleCsvImport::IGNORE, 'locker' => PeopleCsvImport::IGNORE]);

        expect($report['created'])->toBe(2)->and($report['errors'])->toBe([])
            ->and(inContract($this->a, fn () => app(PersonFieldValues::class)->fields()))->toBe($fields);
    });

    it('adds a column as a per-person text field in Staff details, audited, then imports its values; the other contract is untouched', function () {
        signedIn($this->admin);
        $otherParts = inContract($this->b, fn () => ContractPart::query()->where('part', 'people_accounts')->first()->blocks);

        $report = app(PeopleCsvImport::class)->import($this->a, $this->csv, false, $this->admin, ['shirt size' => PeopleCsvImport::ADD, 'locker' => PeopleCsvImport::IGNORE]);
        $field = inContract($this->a, fn () => collect(app(PersonFieldValues::class)->fields())->firstWhere('label', 'Shirt size'));
        $ann = inContract($this->a, fn () => Membership::query()->whereHas('user', fn ($user) => $user->where('email', 'ann@example.test'))->first());

        expect($report['created'])->toBe(2)
            ->and($field['type'])->toBe('text')
            ->and($ann->field_values[$field['key']] ?? null)->toBe('M')
            ->and(inContract($this->a, fn () => collect(app(PersonFieldValues::class)->fields())->pluck('label')->all()))->not->toContain('Locker')
            ->and(DB::table('audits')->where('contract_id', $this->a->id)->where('auditable_type', ContractPart::class)->where('user_id', $this->admin->getKey())->where('event', 'updated')->exists())->toBeTrue()
            ->and(inContract($this->b, fn () => ContractPart::query()->where('part', 'people_accounts')->first()->blocks))->toBe($otherParts);

        // The column is known now: a second file with it lists nothing.
        expect(app(PeopleCsvImport::class)->unknownColumns($this->a, "name,email,account,Shirt size\n", $this->admin))->toBe([]);
    });

    it('refuses Add it to staff who may not change the contract, and saves nobody', function () {
        signedIn($this->inviter);
        $people = Membership::query()->withoutGlobalScopes()->count();

        expect(fn () => app(PeopleCsvImport::class)->import($this->a, $this->csv, false, $this->inviter, ['shirt size' => PeopleCsvImport::ADD, 'locker' => PeopleCsvImport::IGNORE]))
            ->toThrow(AuthorizationException::class)
            ->and(Membership::query()->withoutGlobalScopes()->count())->toBe($people)
            ->and(inContract($this->a, fn () => app(PersonFieldValues::class)->fields()))->toBe([]);
    });

    it('refuses a file with a value under a column that has no name, or two columns of one name', function () {
        signedIn($this->inviter);

        expect(fn () => app(PeopleCsvImport::class)->unknownColumns($this->a, "name,email,account,\nAnn Lee,ann@example.test,Head office,M\n", $this->inviter))
            ->toThrow(ClientAccessRefused::class, 'Column 4 has values but no name')
            ->and(fn () => app(PeopleCsvImport::class)->unknownColumns($this->a, "name,email,account,Size,size\n", $this->inviter))
            ->toThrow(ClientAccessRefused::class, 'Two columns are named “size”');
    });
});
