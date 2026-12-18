<?php

use App\Auth\StaffRoles;
use App\Auth\StepUp;
use App\ContractEngine\Components\ComponentCatalogue;
use App\ContractEngine\Components\ContractBoards;
use App\ContractEngine\Components\FieldGroupControls;
use App\ContractEngine\ContractRulesRefused;
use App\Enums\ContractStatus;
use App\Filament\Staff\Pages\ContractBlueprint;
use App\Models\Audit;
use App\Models\Contract;
use App\Models\FieldGroupControl;
use App\Support\ContractContext;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * The Structure tab's field group controls (plan piece 10) and its "Add a field" window: Lock, Disable and Required on or off need
 * "Control:FieldGroup" and a fresh one-time code, are audited, and a locked group refuses changes by anyone but who locked it.
 */

function structurePage(Contract $contract): Testable
{
    return Livewire::test(ContractBlueprint::class, ['contract' => $contract->slug]);
}

/** @return array<string, mixed> the card of the contract in context with this name */
function structureCard(Contract $contract, string $name): array
{
    return collect(app(ContractContext::class)->run($contract, fn () => app(FieldGroupControls::class)->decorate(app(ContractBoards::class)->board(false), true, auth('staff')->user()))['cards'])->firstWhere('name', $name) ?? throw new RuntimeException("No field group {$name}.");
}

beforeEach(function () {
    config(['ops.add_required_groups_on_open' => false]);
    app(StaffRoles::class)->seedRoles();
    Filament::setCurrentPanel(Filament::getPanel('lunar'));
    $this->a = Contract::factory()->create(['name' => 'Alpha', 'status' => ContractStatus::Draft]);
    $this->b = Contract::factory()->create(['name' => 'Bravo', 'status' => ContractStatus::Draft]);
    $this->editor = builderStaff([]);
    $this->boss = builderStaff([FieldGroupControls::PERMISSION]);
    app(ContractContext::class)->set($this->a);
    // Allowance is optional-capable (it has a safe default); Who pays is required and has none.
    $this->allowance = addComponent('allowance', $this->boss);
    $this->payer = addComponent('who_pays', $this->boss);
    $this->custom = addBlueprintBlock('ordering', 'Badges', [bpField('Badge number', 'text')], $this->boss);
});

describe('who sees the controls', function () {
    it('draws them only for staff with the control permission', function () {
        signedIn($this->boss);
        $board = structurePage($this->a)->instance()->board();
        expect(collect($board['cards'])->every(fn (array $card): bool => $card['control']['can'] === true))->toBeTrue();

        $this->flushSession();
        signedIn($this->editor);
        $board = structurePage($this->a)->instance()->board();
        expect(collect($board['cards'])->contains(fn (array $card): bool => $card['control']['can'] === true))->toBeFalse();
    });

    it('draws the Structure tab as the agreed mock: field groups, the open group, and no role names', function () {
        signedIn($this->boss);

        $this->get(ContractBlueprint::tabUrl($this->a->slug, 'structure'))->assertOk()
            ->assertSee('FIELD GROUPS')->assertSee('Create new field group')->assertSee('+ Add another field', false)
            ->assertSee('Coming later')->assertSee('Who provides it?')->assertSee('What is it about?')
            ->assertDontSee('<th>Where it is used', false)
            ->assertDontSee('Super admin')->assertDontSee('super_admin');
    });
});

describe('lock, disable and required', function () {
    it('locks a field group with the permission and a one-time code, and audits it', function () {
        signedIn($this->boss);
        $card = structureCard($this->a, 'Badges');

        structurePage($this->a)->callAction('controlGroup', ['code' => totp($this->boss)], ['group' => $card['id'], 'control' => 'lock', 'on' => true])->assertNotified('Saved');

        $row = FieldGroupControl::query()->where('group_key', $card['id'])->sole();
        expect($row->locked)->toBeTrue()->and($row->locked_by)->toBe($this->boss->id)
            ->and(Audit::query()->where('auditable_type', (new FieldGroupControl)->getMorphClass())->where('auditable_id', $row->id)->count())->toBeGreaterThan(0)
            ->and(structureCard($this->a, 'Badges')['control']['groupLocked'])->toBeTrue();
    });

    it('disables and enables a field group, audited', function () {
        signedIn($this->boss);
        $card = structureCard($this->a, 'Badges');

        structurePage($this->a)->callAction('controlGroup', ['code' => totp($this->boss)], ['group' => $card['id'], 'control' => 'disable', 'on' => true])->assertNotified('Saved');
        expect(structureCard($this->a, 'Badges')['control']['disabled'])->toBeTrue();

        $this->travel(30)->seconds();
        structurePage($this->a)->callAction('controlGroup', ['code' => totp($this->boss)], ['group' => $card['id'], 'control' => 'disable', 'on' => false])->assertNotified('Saved');
        $row = FieldGroupControl::query()->where('group_key', $card['id'])->sole();
        expect($row->disabled)->toBeFalse()
            ->and(Audit::query()->where('auditable_type', $row->getMorphClass())->where('auditable_id', $row->id)->count())->toBe(2);
    });

    it('makes a required group optional and required again, and then lets it be removed', function () {
        signedIn($this->boss);
        // A group every contract needs, with a safe default (Allowance is not required, so Required does not apply to it).
        $required = collect(ComponentCatalogue::all())->filter(fn (array $c, string $key): bool => $c['required'] && $c['placeable'] && $c['defaults'] !== null && $key !== 'sites')->keys()->first();
        $added = addComponent($required, $this->boss);
        $group = $added['key'];

        structurePage($this->a)->callAction('controlGroup', ['code' => totp($this->boss)], ['group' => $group, 'control' => 'required', 'on' => false])->assertNotified('Saved');
        expect(FieldGroupControl::query()->where('group_key', $group)->sole()->optional)->toBeTrue()
            ->and(app(ContractContext::class)->run($this->a, fn () => app(FieldGroupControls::class)->optionalComponents()))->toContain($required);

        $this->travel(30)->seconds();
        structurePage($this->a)->callAction('controlGroup', ['code' => totp($this->boss)], ['group' => $group, 'control' => 'required', 'on' => true])->assertNotified('Saved');
        expect(FieldGroupControl::query()->where('group_key', $group)->sole()->optional)->toBeFalse();
    });

    it('greys Required where the engine cannot run without the group, and refuses it', function () {
        signedIn($this->boss);
        $payer = structureCard($this->a, 'Who pays');
        $none = collect(ComponentCatalogue::all())->first(fn (array $c): bool => $c['required'] && $c['placeable'] && $c['defaults'] === null);

        expect(FieldGroupControls::optionalWhy(array_search($none, ComponentCatalogue::all(), true)))->toBeString()
            ->and($payer['control'])->toHaveKey('requiredWhy');
        expect(fn () => app(ContractContext::class)->run($this->a, fn () => app(FieldGroupControls::class)->set($this->boss, $this->custom['key'], 'required', false)))->toThrow(ContractRulesRefused::class);
    });

    it('refuses staff without the control permission, and refuses a missing or wrong code', function () {
        signedIn($this->boss);
        $card = structureCard($this->a, 'Badges');
        $args = ['group' => $card['id'], 'control' => 'lock', 'on' => true];

        $this->flushSession();
        signedIn($this->editor);
        structurePage($this->a)->assertActionHidden('controlGroup');
        expect(fn () => app(ContractContext::class)->run($this->a, fn () => app(FieldGroupControls::class)->set($this->editor, $card['id'], 'lock', true)))->toThrow(AuthorizationException::class);
        expect(FieldGroupControl::query()->where('group_key', $card['id'])->exists())->toBeFalse();

        $this->flushSession();
        signedIn($this->boss);
        structurePage($this->a)->callAction('controlGroup', ['code' => ''], $args)->assertHasActionErrors(['code' => 'required']);
        structurePage($this->a)->callAction('controlGroup', ['code' => '000000'], $args)->assertNotified('Code not accepted');
        expect(FieldGroupControl::query()->where('group_key', $card['id'])->exists())->toBeFalse();
    });

    it('refuses the service without a confirmed code, even with the permission', function () {
        signedIn($this->boss);
        $card = structureCard($this->a, 'Badges');

        expect(fn () => app(ContractContext::class)->run($this->a, fn () => app(FieldGroupControls::class)->set($this->boss, $card['id'], 'lock', true)))
            ->toThrow(ContractRulesRefused::class, 'fresh code');

        // A code for another group is not enough.
        $other = structureCard($this->a, 'Allowance');
        expect(app(StepUp::class)->confirm('staff', FieldGroupControls::STEP_UP, FieldGroupControls::target($this->a->id, $other['id']), totp($this->boss)))->toBeTrue();
        expect(fn () => app(ContractContext::class)->run($this->a, fn () => app(FieldGroupControls::class)->set($this->boss, $card['id'], 'lock', true)))
            ->toThrow(ContractRulesRefused::class, 'fresh code');
    });
});

describe('a locked group', function () {
    beforeEach(function () {
        signedIn($this->boss);
        $this->card = structureCard($this->a, 'Badges');
        structurePage($this->a)->callAction('controlGroup', ['code' => totp($this->boss)], ['group' => $this->card['id'], 'control' => 'lock', 'on' => true]);
        $this->flushSession();
        $this->other = builderStaff(['Manage:BlockLibrary']);
    });

    it('refuses every change by anyone but the person who locked it', function () {
        signedIn($this->other);
        $page = structurePage($this->a);
        $field = $this->card['fields'][0]['id'];

        foreach ([
            fn () => $page->call('saveField', $this->card['id'], null, ['type' => 'text', 'label' => 'Extra', 'filled_by' => 'southern_uniforms'], structureCode()),
            fn () => $page->call('saveField', $this->card['id'], $field, ['type' => 'text', 'label' => 'Renamed'], structureCode()),
            fn () => $page->call('removeField', $this->card['id'], $field, structureCode()),
            fn () => $page->call('renameCard', $this->card['id'], 'Another name', structureCode()),
            fn () => $page->call('removeCard', $this->card['id'], structureCode()),
        ] as $change) {
            $change()->assertReturned(fn (array $answer): bool => $answer['ok'] === false && str_contains($answer['message'], 'locked'));
        }

        expect(structureCard($this->a, 'Badges')['fields'])->toHaveCount(1)->and(structureCard($this->a, 'Badges')['fields'][0]['label'])->toBe('Badge number');
    });

    it('lets the person who locked it keep changing it, and only they unlock it', function () {
        $this->flushSession();
        signedIn($this->boss);

        structurePage($this->a)->call('saveField', $this->card['id'], null, ['type' => 'text', 'label' => 'Extra', 'filled_by' => 'southern_uniforms'], structureCode())
            ->assertReturned(fn (array $answer): bool => $answer['ok'] === true);

        $second = builderStaff([FieldGroupControls::PERMISSION]);
        $this->flushSession();
        signedIn($second);
        $this->travel(30)->seconds();
        structurePage($this->a)->callAction('controlGroup', ['code' => totp($second)], ['group' => $this->card['id'], 'control' => 'lock', 'on' => false])->assertNotified('Not changed');
        expect(FieldGroupControl::query()->where('group_key', $this->card['id'])->sole()->locked)->toBeTrue();
    });
});

describe('add a field through the window', function () {
    it('adds a field of the chosen kind that does what the window says, and records who made a new group', function () {
        signedIn($this->editor);
        $card = structureCard($this->a, 'Badges');

        $page = structurePage($this->a)->call('saveField', $card['id'], null, ['type' => 'yes_no', 'label' => 'Wears a badge', 'required' => false, 'unique' => false, 'private' => false,
            'filled_by' => 'orderer', 'shows_on' => ['order_form'], 'settings' => [], 'mode' => 'keep', 'choices' => '', 'source' => null], structureCode());
        $page->assertReturned(fn (array $answer): bool => $answer['ok'] === true);

        $field = collect(structureCard($this->a, 'Badges')['fields'])->firstWhere('label', 'Wears a badge');
        expect($field['type'])->toBe('yes_no')->and($field['showsOn'])->toBe(['order_form'])->and($field['filledBy'])->toBe('orderer');

        // "Stored only": it is used nowhere.
        structurePage($this->a)->call('saveField', $card['id'], null, ['type' => 'text', 'label' => 'Locker', 'filled_by' => 'southern_uniforms', 'shows_on' => [], 'settings' => [], 'mode' => 'keep', 'choices' => '', 'source' => null], structureCode());
        expect(collect(structureCard($this->a, 'Badges')['fields'])->firstWhere('label', 'Locker')['showsOn'])->toBe([]);
    });

    it('adds "pick one from a list" taking its choices from another group, and a typed pick list', function () {
        signedIn($this->editor);
        $badges = structureCard($this->a, 'Badges');
        $source = addBlueprintBlock('ordering', 'Places', [bpList('Place', ['North', 'South'])], $this->boss);
        $from = ['card' => $source['key'], 'field' => $source['data']['fields'][0]['key']];

        structurePage($this->a)->call('saveField', $badges['id'], null, ['type' => 'choice', 'label' => 'Home place', 'filled_by' => 'southern_uniforms', 'shows_on' => [], 'settings' => ['multiple' => true, 'display' => 'dropdown'], 'mode' => 'from', 'choices' => '', 'source' => $from], structureCode())
            ->assertReturned(fn (array $answer): bool => $answer['ok'] === true);
        structurePage($this->a)->call('saveField', $badges['id'], null, ['type' => 'choice', 'label' => 'Size', 'filled_by' => 'southern_uniforms', 'shows_on' => [], 'settings' => ['multiple' => false, 'display' => 'dropdown'], 'mode' => 'type', 'choices' => "Small\nLarge", 'source' => null], structureCode())
            ->assertReturned(fn (array $answer): bool => $answer['ok'] === true);

        $fields = collect(structureCard($this->a, 'Badges')['fields']);
        expect($fields->firstWhere('label', 'Home place')['from'])->toBe($from)->and($fields->firstWhere('label', 'Size')['choices'])->toBe(['Small', 'Large']);
    });

    it('records who added a new field group and shows it as created by them', function () {
        signedIn($this->boss);
        $page = structurePage($this->a);
        $answer = $page->instance()->addComponent('c:approval', structureCode());

        expect($answer['ok'])->toBeTrue();
        $added = collect($answer['board']['cards'])->firstWhere('name', 'Approval');
        $row = FieldGroupControl::query()->where('group_key', $added['id'])->sole();
        expect($row->created_by)->toBe($this->boss->id)->and($added['control']['createdBy'])->not->toBeNull();
    });
});

describe('two clients', function () {
    it('never reaches a group or field of contract B from contract A', function () {
        app(ContractContext::class)->set($this->b);
        $bBadges = addBlueprintBlock('ordering', 'Badges B', [bpField('Secret field', 'text')], $this->boss);
        app(ContractContext::class)->set($this->a);

        signedIn($this->boss);
        $page = structurePage($this->a);
        $board = $page->instance()->board();
        expect(array_column($board['cards'], 'name'))->not->toContain('Badges B');

        $page->call('saveField', $bBadges['key'], null, ['type' => 'text', 'label' => 'Planted', 'filled_by' => 'southern_uniforms', 'shows_on' => [], 'settings' => [], 'mode' => 'keep', 'choices' => '', 'source' => null], structureCode())
            ->assertReturned(fn (array $answer): bool => $answer['ok'] === false);
        $page->call('removeField', $bBadges['key'], $bBadges['data']['fields'][0]['key'], structureCode())->assertReturned(fn (array $answer): bool => $answer['ok'] === false);

        // Controls: A's contract cannot lock a group of B (not found in this contract), even with a confirmed code.
        expect(fn () => app(ContractContext::class)->run($this->a, function () use ($bBadges) {
            expect(app(StepUp::class)->confirm('staff', FieldGroupControls::STEP_UP, FieldGroupControls::target($this->a->id, $bBadges['key']), totp($this->boss)))->toBeTrue();

            return app(FieldGroupControls::class)->set($this->boss, $bBadges['key'], 'lock', true);
        }))->toThrow(ContractRulesRefused::class, 'isn’t in this contract');

        expect(FieldGroupControl::query()->withoutGlobalScopes()->where('group_key', $bBadges['key'])->exists())->toBeFalse();
    });

    it('keeps one contract’s lock off the other contract', function () {
        signedIn($this->boss);
        $card = structureCard($this->a, 'Badges');
        structurePage($this->a)->callAction('controlGroup', ['code' => totp($this->boss)], ['group' => $card['id'], 'control' => 'lock', 'on' => true]);

        $rows = app(ContractContext::class)->run($this->b, fn () => FieldGroupControl::query()->count());
        expect($rows)->toBe(0);
    });
});
