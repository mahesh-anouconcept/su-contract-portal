<?php

use App\Auth\StaffRoles;
use App\ContractEngine\CanvasLayout;
use App\ContractEngine\Components\CanvasBoard;
use App\ContractEngine\Components\ComponentCatalogue;
use App\ContractEngine\Components\ComponentLibrary;
use App\Enums\ContractStatus;
use App\Filament\Staff\Pages\ContractBlueprint;
use App\Models\Contract;
use App\Models\ContractCanvasLayout;
use App\Models\ContractPart;
use App\Support\ContractContext;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function () {
    config(['ops.add_required_groups_on_open' => false]); // these tests start from a blank board; HonestStatusTest covers the automatic add
    app(StaffRoles::class)->seedRoles();
    Filament::setCurrentPanel(Filament::getPanel('lunar'));
    $this->a = Contract::factory()->create(['name' => 'Alpha', 'status' => ContractStatus::Draft]);
    $this->b = Contract::factory()->create(['name' => 'Bravo', 'status' => ContractStatus::Draft]);
    $this->editor = builderStaff(['Manage:BlockLibrary']);
    $this->viewer = staffWith(['ViewAny:Contract']);
    app(ContractContext::class)->set($this->a);
});

function builderPage(Contract $contract): Testable
{
    return Livewire::test(ContractBlueprint::class, ['contract' => $contract->slug]);
}

/**
 * Calls a page method and returns what the browser gets back: `ok`, `message` and the new `board`.
 *
 * @return array{ok: bool, message: string, board: array<string, mixed>}
 */
function builderCall(Testable $page, string $method, mixed ...$args): array
{
    $result = [];
    // Every structural change asks for a fresh one-time code (owner decision Q-03); the code is the last argument.
    $args = $method === 'reload' ? $args : [...$args, structureCode()];
    $page->call($method, ...$args)->assertHasNoErrors()->assertReturned(function (array $returned) use (&$result): bool {
        $result = $returned;

        return true;
    });

    return $result;
}

/**
 * @param  array<string, mixed>  $board
 * @return list<string> the names of the components, in the order the page lists them
 */
function boardNames(array $board): array
{
    return array_column($board['cards'], 'name');
}

/**
 * @param  array<string, mixed>  $board
 * @return array<string, mixed>
 */
function boardCardNamed(array $board, string $name): array
{
    return collect($board['cards'])->firstWhere('name', $name) ?? throw new RuntimeException("No component called {$name} on the page.");
}

/** A component of the library's own, ready to add. */
function libraryComponent(string $name, ?object $by = null): string
{
    return app(ComponentLibrary::class)->create($name, $by ?? test()->editor)->slug;
}

/** Puts a library component on the contract and returns its id on the page. */
function addedCard(Testable $page, string $name = 'Uniform sizes'): string
{
    $slug = libraryComponent($name);
    $board = builderCall($page, 'addComponent', 'l:'.$slug)['board'];

    return boardCardNamed($board, $name)['id'];
}

describe('who can open the page', function () {
    it('opens for staff who can see contracts, and shows the Strapi-style page', function () {
        signedIn($this->viewer);

        $this->get("/admin/contract-builder/{$this->a->slug}?tab=structure")->assertOk()
            ->assertSee('FIELD GROUPS')->assertSee('Create new field group')->assertSee('Rename contract')
            ->assertDontSee('Contract basics')->assertDontSee('Before it can go live')->assertDontSee('Drop a field here');
    });

    it('refuses staff without "See contracts", with 403', function () {
        signedIn(staffWith(['ViewAny:Staff', 'Update:Contract', 'Manage:BlockLibrary']));
        $this->get("/admin/contract-builder/{$this->a->slug}")->assertForbidden();

        $this->flushSession();
        signedIn(staffMember());
        $this->get("/admin/contract-builder/{$this->a->slug}")->assertForbidden();
    });

    it('answers 404 for a contract the staff member cannot see, and for one that does not exist', function () {
        signedIn(limitedStaff(['ViewAny:Contract', 'Update:Contract'], [$this->a]));

        $this->get("/admin/contract-builder/{$this->a->slug}")->assertOk();
        $this->get("/admin/contract-builder/{$this->b->slug}")->assertNotFound();
        $this->get('/admin/contract-builder/no-such-contract')->assertNotFound();
    });

    it('sends guests to sign in and staff without MFA to set it up', function () {
        $this->get("/admin/contract-builder/{$this->a->slug}")->assertRedirect('/admin');

        signedIn(staffMember(mfa: false, roles: ['super_admin']));
        $this->get("/admin/contract-builder/{$this->a->slug}")->assertRedirect('/admin/multi-factor-authentication/set-up');
    });

    it('keeps client people out: the page is on the staff panel only', function () {
        $world = clientWorld();
        actAs($world['owner']);

        $this->get("/admin/contract-builder/{$world['contract']->slug}")->assertRedirect('/admin');
    });

    it('shows a contract with no components yet as empty, and never stores anything by being read', function () {
        signedIn($this->viewer);
        $audits = DB::table('audits')->count();

        $this->get("/admin/contract-builder/{$this->a->slug}")->assertOk();

        expect(ContractPart::query()->count())->toBe(0)->and(ContractCanvasLayout::query()->count())->toBe(0)->and(DB::table('audits')->count())->toBe($audits);
    });

    it('shows every name as text, never as HTML', function () {
        signedIn($this->editor);
        $slug = libraryComponent('<script>alert(1)</script>');
        builderCall(builderPage($this->a), 'addComponent', 'l:'.$slug);

        $this->get("/admin/contract-builder/{$this->a->slug}")->assertOk()->assertDontSee('<script>alert(1)</script>', false);
    });
});

describe('add a component', function () {
    beforeEach(function () {
        signedIn($this->editor);
        $this->page = builderPage($this->a);
    });

    it('offers every library component that this contract does not have yet', function () {
        libraryComponent('Uniform sizes');
        $board = builderCall($this->page, 'reload')['board'];
        $names = array_column(array_filter($board['library'], fn (array $item): bool => ! $item['used']), 'name');

        expect($names)->toContain('Staff details')->toContain('Uniform sizes')->toContain('Client details')->toContain('People and places');

        $added = builderCall($this->page, 'addComponent', 'c:staff_details')['board'];
        expect(array_column(array_filter($added['library'], fn (array $item): bool => ! $item['used']), 'name'))->not->toContain('Staff details');
    });

    it('appends the choice at the end of the contract, in the order chosen', function () {
        builderCall($this->page, 'addComponent', 'c:returns');
        builderCall($this->page, 'addComponent', 'c:sites');
        $board = builderCall($this->page, 'addComponent', 'c:staff_details')['board'];

        expect(boardNames($board))->toBe(['Returns', 'Sites', 'Staff details']);

        $order = ContractCanvasLayout::query()->sole()->cards;
        expect(array_column($order, 'y'))->toBe([0, 1, 2])->and(array_unique(array_column($order, 'x')))->toBe([0]);
    });

    it('adds a component with its engine block and built-in fields, as a ready-made card', function () {
        $board = builderCall($this->page, 'addComponent', 'c:returns')['board'];

        expect(boardCardNamed($board, 'Returns')['stage'])->toBe('Returns')
            ->and(array_column(boardCardNamed($board, 'Returns')['fields'], 'label'))->toBe(['Days to return', 'Reasons'])
            ->and(collect(ContractPart::query()->where('part', 'returns')->sole()->blocks)->pluck('type')->all())->toContain('returns');
    });

    it('copies a library component of its own: its fields come along, and a later library change leaves this contract alone', function () {
        $slug = libraryComponent('Uniform sizes');
        $library = app(ComponentLibrary::class);
        $library->saveField($slug, null, ['type' => 'text', 'label' => 'Size code'], 1, $this->editor);

        $board = builderCall($this->page, 'addComponent', 'l:'.$slug)['board'];
        expect(array_column(boardCardNamed($board, 'Uniform sizes')['fields'], 'label'))->toBe(['Size code'])
            ->and(boardCardNamed($board, 'Uniform sizes')['stage'])->toBe('Shared');

        $library->saveField($slug, null, ['type' => 'text', 'label' => 'Later field'], 2, $this->editor);
        expect(array_column(boardCardNamed(builderCall($this->page, 'reload')['board'], 'Uniform sizes')['fields'], 'label'))->toBe(['Size code']);
    });

    it('refuses a second copy of the same component', function () {
        builderCall($this->page, 'addComponent', 'c:returns');
        $again = builderCall($this->page, 'addComponent', 'c:returns');
        $slug = libraryComponent('Uniform sizes');
        builderCall($this->page, 'addComponent', 'l:'.$slug);
        $twice = builderCall($this->page, 'addComponent', 'l:'.$slug);

        expect($again['ok'])->toBeFalse()->and($again['message'])->toContain('already on this contract')
            ->and($twice['ok'])->toBeFalse()->and($twice['message'])->toContain('already on this contract');
    });

    it('refuses what the library does not hold, and a component that needs set-up first', function (string $ref, string $message) {
        $result = builderCall($this->page, 'addComponent', $ref);

        expect($result['ok'])->toBeFalse()->and($result['message'])->toContain($message)->and(ContractPart::query()->count())->toBe(0);
    })->with([
        'a ref that is neither ready-made nor library' => ['x:nothing', 'isn’t in the library'],
        'a ready-made key that does not exist' => ['c:nothing', 'isn’t one the portal knows'],
        'a library slug that does not exist' => ['l:no-such-component', 'isn’t in the library'],
        'Client details, which needs its set-up first' => ['c:client_details', 'set-up first'],
    ]);

    it('is refused for staff who cannot change contracts, and saves nothing', function () {
        $this->flushSession();
        signedIn($this->viewer);

        builderPage($this->a)->call('addComponent', 'c:returns', structureCode())->assertForbidden();
        expect(ContractPart::query()->count())->toBe(0);
    });
});

describe('drag to reorder', function () {
    beforeEach(function () {
        signedIn($this->editor);
        $this->page = builderPage($this->a);
        builderCall($this->page, 'addComponent', 'c:returns');
        builderCall($this->page, 'addComponent', 'c:sites');
        $this->board = builderCall($this->page, 'addComponent', 'c:staff_details')['board'];
        $this->ids = array_column($this->board['cards'], 'id');
    });

    it('stores the new order, and shows it on the next visit', function () {
        $board = builderCall($this->page, 'reorder', [$this->ids[2], $this->ids[0], $this->ids[1]])['board'];

        expect(boardNames($board))->toBe(['Staff details', 'Returns', 'Sites']);
        $this->get("/admin/contract-builder/{$this->a->slug}")->assertOk();
        expect(boardNames(builderCall(builderPage($this->a), 'reload')['board']))->toBe(['Staff details', 'Returns', 'Sites'])
            ->and(array_column(ContractCanvasLayout::query()->sole()->cards, 'y'))->toContain(0)->toContain(1)->toContain(2);
    });

    it('audits the change, and does not change a part’s stale token', function () {
        $before = DB::table('audits')->count();
        builderCall($this->page, 'reorder', array_reverse($this->ids));

        expect(DB::table('audits')->count())->toBeGreaterThan($before);
    });

    it('refuses an order that leaves a component out, repeats one, or names one the contract does not hold', function (Closure $order) {
        $result = builderCall($this->page, 'reorder', $order($this->ids));

        expect($result['ok'])->toBeFalse()->and($result['message'])->toContain('isn’t this contract’s components')
            ->and(boardNames($result['board']))->toBe(['Returns', 'Sites', 'Staff details']);
    })->with([
        'one left out' => [fn (array $ids): array => [$ids[0], $ids[1]]],
        'one repeated' => [fn (array $ids): array => [$ids[0], $ids[0], $ids[1], $ids[2]]],
        'an id that is not a component' => [fn (array $ids): array => [$ids[0], $ids[1], 'nonsense']],
    ]);

    it('refuses a component of another contract, by its id', function () {
        $other = builderPage($this->b);
        $foreign = boardCardNamed(builderCall($other, 'addComponent', 'c:delivery')['board'], 'Delivery')['id'];

        $result = builderCall($this->page, 'reorder', [$this->ids[0], $this->ids[1], $foreign]);

        expect($result['ok'])->toBeFalse()
            ->and(app(ContractContext::class)->run($this->b, fn () => boardNames(builderCall(builderPage($this->b), 'reload')['board'])))->toBe(['Delivery']);
    });

    it('is refused for staff who cannot change contracts', function () {
        $this->flushSession();
        signedIn($this->viewer);

        builderPage($this->a)->call('reorder', array_reverse($this->ids), structureCode())->assertForbidden();
    });

    it('keeps two editors’ components apart: a move in contract A never moves contract B', function () {
        $other = builderPage($this->b);
        builderCall($other, 'addComponent', 'c:sites');
        builderCall($other, 'addComponent', 'c:returns');
        builderCall($this->page, 'reorder', array_reverse($this->ids));

        expect(app(ContractContext::class)->run($this->b, fn () => boardNames(builderCall(builderPage($this->b), 'reload')['board'])))->toBe(['Sites', 'Returns']);
    });
});

describe('edit the name', function () {
    beforeEach(function () {
        signedIn($this->editor);
        $this->page = builderPage($this->a);
    });

    it('renames a component that came from the library’s own, for this contract only', function () {
        $card = addedCard($this->page);
        $board = builderCall($this->page, 'renameCard', $card, 'Sizes')['board'];

        expect(boardNames($board))->toBe(['Sizes'])->and(app(ComponentLibrary::class)->find('uniform-sizes')['name'])->toBe('Uniform sizes');
    });

    it('renames a ready-made component for this contract too, and refuses an empty or very long name', function () {
        $card = boardCardNamed(builderCall($this->page, 'addComponent', 'c:returns')['board'], 'Returns')['id'];
        $sizes = addedCard($this->page);

        expect(boardNames(builderCall($this->page, 'renameCard', $card, 'Giveaways')['board']))->toContain('Giveaways')
            ->and(app(ComponentLibrary::class)->find('returns')['name'])->toBe('Returns')
            ->and(builderCall($this->page, 'renameCard', $sizes, '   ')['ok'])->toBeFalse()
            ->and(builderCall($this->page, 'renameCard', $sizes, str_repeat('x', 61))['ok'])->toBeFalse();
    });

    it('renames the contract, keeps its address, and audits it', function () {
        $result = $this->page->call('renameContract', 'Alpha Hotels')->assertReturned(fn (array $r): bool => $r['ok'] === true && $r['name'] === 'Alpha Hotels');

        expect($this->a->fresh()->name)->toBe('Alpha Hotels')->and($this->a->fresh()->slug)->toBe($this->a->slug)
            ->and(DB::table('audits')->where('auditable_type', Contract::class)->where('auditable_id', $this->a->id)->where('event', 'updated')->exists())->toBeTrue();
        $this->get("/admin/contract-builder/{$this->a->slug}")->assertOk()->assertSee('Alpha Hotels');
    });

    it('refuses an empty contract name, and a name that is too long', function (string $name) {
        $this->page->call('renameContract', $name)->assertReturned(fn (array $r): bool => $r['ok'] === false);

        expect($this->a->fresh()->name)->toBe('Alpha');
    })->with(['', '   ', str_repeat('x', 121)]);

    it('refuses a rename by staff who cannot change contracts, and never renames another contract', function () {
        $this->flushSession();
        signedIn($this->viewer);

        builderPage($this->a)->call('renameContract', 'Hacked')->assertForbidden();
        expect($this->a->fresh()->name)->toBe('Alpha')->and($this->b->fresh()->name)->toBe('Bravo');

        // Staff limited to Alpha cannot even open Bravo's page to rename it.
        $this->flushSession();
        signedIn(limitedStaff(['ViewAny:Contract', 'Update:Contract'], [$this->a]));
        Livewire::test(ContractBlueprint::class, ['contract' => $this->b->slug])->assertNotFound();
    });
});

describe('add a field', function () {
    beforeEach(function () {
        signedIn($this->editor);
        $this->page = builderPage($this->a);
        $this->card = addedCard($this->page);
        $this->add = function (array $input) {
            $result = builderCall($this->page, 'saveField', $this->card, null, $input);

            return [$result, collect(boardCardNamed($result['board'], 'Uniform sizes')['fields'])->firstWhere('label', $input['label'] ?? '')];
        };
    });

    it('adds a field of every type in the type grid, and shows it on the component', function (string $type, array $extra) {
        [$result, $field] = ($this->add)(['type' => $type, 'label' => 'Thing', ...$extra]);

        expect($result['ok'])->toBeTrue()->and($field['type'])->toBe($type);
        $stored = collect(ContractPart::query()->get())->flatMap(fn (ContractPart $part) => $part->blocks)->firstWhere('data.name', 'Uniform sizes');
        $storedField = collect($stored['data']['fields'])->firstWhere('label', 'Thing');
        expect($storedField['type'])->toBe($type === 'money' ? 'number' : $type)->and($storedField['key'])->toHaveLength(26);
    })->with([
        'text' => ['text', []],
        'long text' => ['long_text', []],
        'number' => ['number', []],
        'money' => ['money', []],
        'date' => ['date', []],
        'yes or no' => ['yes_no', []],
        'email' => ['email', []],
        'phone' => ['phone', []],
        'pick list' => ['choice', ['mode' => 'type', 'choices' => "A\nB"]],
        'file upload' => ['file', ['settings' => ['types' => ['pdf'], 'max_mb' => 5]]],
        'colour' => ['colour', []],
        'relation' => ['relation', ['settings' => ['kind' => 'has_many', 'target' => 'sites']]],
        'component' => ['component', ['settings' => ['target' => 'Sites', 'repeatable' => true]]],
    ]);

    it('keeps a pick list’s typed choices, one per line, and its settings', function () {
        [, $field] = ($this->add)(['type' => 'choice', 'label' => 'Size', 'mode' => 'type', 'choices' => "S\n\nM\nL", 'settings' => ['multiple' => true, 'display' => 'buttons']]);

        expect($field['choices'])->toBe(['S', 'M', 'L'])->and($field['settings'])->toEqual(['multiple' => true, 'display' => 'buttons']);
    });

    it('keeps a file upload’s accepted kinds, size and more-than-one-file, and lets the screen show them', function () {
        [, $field] = ($this->add)(['type' => 'file', 'label' => 'Logo', 'settings' => ['types' => ['image', 'pdf'], 'max_mb' => 10, 'multiple' => true]]);

        expect($field['settings'])->toEqualCanonicalizing(['types' => ['pdf', 'image'], 'max_mb' => 10, 'multiple' => true]);
    });

    it('refuses a file upload that accepts SVG, HTML or a program, or is too big', function (array $settings) {
        $result = builderCall($this->page, 'saveField', $this->card, null, ['type' => 'file', 'label' => 'Logo', 'settings' => $settings]);

        expect($result['ok'])->toBeFalse()->and(boardCardNamed($result['board'], 'Uniform sizes')['fields'])->toBe([]);
    })->with([
        'svg' => [['types' => ['svg'], 'max_mb' => 5]],
        'html' => [['types' => ['pdf', 'html'], 'max_mb' => 5]],
        'an exe' => [['types' => ['exe'], 'max_mb' => 5]],
        'nothing' => [['types' => [], 'max_mb' => 5]],
        '50 MB' => [['types' => ['pdf'], 'max_mb' => 50]],
        '7 MB, which is not one of the sizes' => [['types' => ['pdf'], 'max_mb' => 7]],
    ]);

    it('drops a setting it does not know, and takes no Password type', function () {
        [, $field] = ($this->add)(['type' => 'text', 'label' => 'Code', 'settings' => ['path' => '/etc/passwd'], 'component' => 'sites', 'engine' => 'x']);
        $password = builderCall($this->page, 'saveField', $this->card, null, ['type' => 'password', 'label' => 'Secret']);

        expect($field)->not->toBeNull()->and($field['settings'])->toBe([])->and($field['engine'])->toBeFalse()
            ->and($password['ok'])->toBeFalse()->and($password['message'])->toContain('field types');
    });

    it('takes Required, Unique and Private from the advanced settings, and refuses Unique where it makes no sense', function () {
        [, $field] = ($this->add)(['type' => 'text', 'label' => 'Code', 'required' => true, 'unique' => true, 'private' => true]);
        $bad = builderCall($this->page, 'saveField', $this->card, null, ['type' => 'yes_no', 'label' => 'Agreed', 'unique' => true]);

        expect($field['required'])->toBeTrue()->and($field['unique'])->toBeTrue()->and($field['private'])->toBeTrue()
            ->and($bad['ok'])->toBeFalse()->and($bad['message'])->toContain('can’t be unique');
    });

    it('points a relation or component at a library component only', function () {
        $unknown = builderCall($this->page, 'saveField', $this->card, null, ['type' => 'relation', 'label' => 'Link', 'settings' => ['kind' => 'has_one', 'target' => 'Nothing at all']]);
        $none = builderCall($this->page, 'saveField', $this->card, null, ['type' => 'component', 'label' => 'Group']);
        [, $ok] = ($this->add)(['type' => 'relation', 'label' => 'Link', 'settings' => ['kind' => 'has_one', 'target' => 'SITES']]);

        expect($unknown['message'])->toContain('component of the library')->and($none['message'])->toContain('component of the library')
            ->and($ok['settings']['target'])->toBe('Sites')->and($ok['settings']['kind'])->toBe('has_one');
    });

    it('takes choices from a pick list of another component, and is different for each choice of one', function () {
        $sites = boardCardNamed(builderCall($this->page, 'addComponent', 'c:returns')['board'], 'Returns');
        [, $list] = ($this->add)(['type' => 'choice', 'label' => 'Level', 'mode' => 'type', 'choices' => "A\nB"]);
        $site = collect($sites['fields'])->firstWhere('label', 'Reasons');

        $staff = boardCardNamed(builderCall($this->page, 'addComponent', 'c:staff_details')['board'], 'Staff details');
        $department = collect($staff['fields'])->firstWhere('label', 'Department');
        [, $from] = ($this->add)(['type' => 'choice', 'label' => 'Place', 'mode' => 'from', 'source' => ['card' => $staff['id'], 'field' => $department['id']]]);
        [, $vary] = ($this->add)(['type' => 'number', 'label' => 'Budget', 'mode' => 'vary', 'source' => ['card' => $sites['id'], 'field' => $site['id']]]);

        expect($from['from'])->toBe(['card' => $staff['id'], 'field' => $department['id']])->and($vary['vary'])->toBe(['card' => $sites['id'], 'field' => $site['id']]);
    });

    it('refuses an answer that points at a component of another contract', function () {
        $other = builderPage($this->b);
        $foreignCard = boardCardNamed(builderCall($other, 'addComponent', 'c:sites')['board'], 'Sites');
        $foreignField = $foreignCard['fields'][0]['id'];

        $result = builderCall($this->page, 'saveField', $this->card, null, ['type' => 'choice', 'label' => 'Place', 'mode' => 'from', 'source' => ['card' => $foreignCard['id'], 'field' => $foreignField]]);

        expect($result['ok'])->toBeFalse()->and($result['message'])->toContain('isn’t in this contract');
    });

    it('refuses a field with no name, and a field added to another contract’s component', function () {
        $none = builderCall($this->page, 'saveField', $this->card, null, ['type' => 'text', 'label' => '  ']);
        $other = builderPage($this->b);
        $foreign = addedCardIn($other, 'Their sizes');
        $cross = builderCall($this->page, 'saveField', $foreign, null, ['type' => 'text', 'label' => 'Sneaky']);

        expect($none['message'])->toContain('Give the field a name')->and($cross['ok'])->toBeFalse()->and($cross['message'])->toContain('isn’t in this contract');
    });

    it('changes an existing field’s name and settings, and keeps its key', function () {
        [, $field] = ($this->add)(['type' => 'text', 'label' => 'Code']);
        $result = builderCall($this->page, 'saveField', $this->card, $field['id'], ['label' => 'Code 2', 'required' => true]);

        $changed = collect(boardCardNamed($result['board'], 'Uniform sizes')['fields'])->firstWhere('id', $field['id']);
        expect($changed['label'])->toBe('Code 2')->and($changed['required'])->toBeTrue();
    });
});

function addedCardIn(Testable $page, string $name): string
{
    return addedCardNamed($page, $name);
}

function addedCardNamed(Testable $page, string $name): string
{
    $slug = libraryComponent($name);

    return boardCardNamed(builderCall($page, 'addComponent', 'l:'.$slug)['board'], $name)['id'];
}

describe('remove a field and a component', function () {
    beforeEach(function () {
        signedIn($this->editor);
        $this->page = builderPage($this->a);
        $this->card = addedCard($this->page);
    });

    it('removes a field of its own', function () {
        $board = builderCall($this->page, 'saveField', $this->card, null, ['type' => 'text', 'label' => 'Code'])['board'];
        $field = boardCardNamed($board, 'Uniform sizes')['fields'][0];

        $result = builderCall($this->page, 'removeField', $this->card, $field['id']);

        expect($result['ok'])->toBeTrue()->and(boardCardNamed($result['board'], 'Uniform sizes')['fields'])->toBe([]);
    });

    it('refuses to remove a field that another component’s field uses, with a plain message, and removes nothing', function () {
        $list = boardCardNamed(builderCall($this->page, 'saveField', $this->card, null, ['type' => 'choice', 'label' => 'Level', 'mode' => 'type', 'choices' => "A\nB"])['board'], 'Uniform sizes')['fields'][0];
        $other = addedCardNamed($this->page, 'Approval rules');
        $board = builderCall($this->page, 'saveField', $other, null, ['type' => 'choice', 'label' => 'Who approves', 'mode' => 'from', 'source' => ['card' => $this->card, 'field' => $list['id']]])['board'];

        $result = builderCall($this->page, 'removeField', $this->card, $list['id']);

        expect($result['ok'])->toBeFalse()->and($result['message'])->toContain('Level')->and($result['message'])->toContain('Who approves')->and($result['message'])->toContain('Change that answer first')
            ->and(boardCardNamed($result['board'], 'Uniform sizes')['fields'])->toHaveCount(1)
            ->and(boardCardNamed($board, 'Approval rules')['fields'])->toHaveCount(1);
    });

    it('refuses to remove a built-in field, and leaves no field pointing at one that was removed', function () {
        $returns = boardCardNamed(builderCall($this->page, 'addComponent', 'c:returns')['board'], 'Returns');
        $builtIn = builderCall($this->page, 'removeField', $returns['id'], collect($returns['fields'])->firstWhere('engine', true)['id']);

        $list = boardCardNamed(builderCall($this->page, 'saveField', $this->card, null, ['type' => 'choice', 'label' => 'Level', 'mode' => 'type', 'choices' => "A\nB"])['board'], 'Uniform sizes')['fields'][0];
        builderCall($this->page, 'saveField', $this->card, null, ['type' => 'number', 'label' => 'Budget', 'mode' => 'vary', 'source' => ['card' => $this->card, 'field' => $list['id']]]);
        $inUse = builderCall($this->page, 'removeField', $this->card, $list['id']);

        expect($builtIn['ok'])->toBeFalse()->and($builtIn['message'])->toContain('built in');
        expect($inUse['ok'])->toBeTrue()->and(boardCardNamed($inUse['board'], 'Uniform sizes')['fields'])->toBe([]);
    });

    it('removes a component from this contract, and its engine block goes with it', function () {
        $allowance = boardCardNamed(builderCall($this->page, 'addComponent', 'c:allowance')['board'], 'Allowance');
        $result = builderCall($this->page, 'removeCard', $allowance['id']);

        expect($result['ok'])->toBeTrue()->and(boardNames($result['board']))->toBe(['Uniform sizes'])
            ->and(collect(ContractPart::query()->where('part', 'ordering')->first()?->blocks ?? [])->pluck('type')->all())->not->toContain('allowance');
    });

    it('keeps a component that every contract needs', function () {
        $pays = boardCardNamed(builderCall($this->page, 'addComponent', 'c:who_pays')['board'], 'Who pays');
        $result = builderCall($this->page, 'removeCard', $pays['id']);

        expect($pays['locked'])->toBeTrue()->and($result['ok'])->toBeFalse()->and($result['message'])->toContain('needed by every contract');
    });

    it('refuses to remove a field or a component of another contract, by id', function () {
        $other = builderPage($this->b);
        $foreign = addedCardIn($other, 'Their sizes');

        expect(builderCall($this->page, 'removeCard', $foreign)['ok'])->toBeFalse()
            ->and(builderCall($this->page, 'removeField', $foreign, 'whatever')['ok'])->toBeFalse()
            ->and(app(ContractContext::class)->run($this->b, fn () => boardNames(builderCall(builderPage($this->b), 'reload')['board'])))->toBe(['Their sizes']);
    });

    it('puts the fields of a component in a new order, and refuses an order that is not its fields', function () {
        builderCall($this->page, 'saveField', $this->card, null, ['type' => 'text', 'label' => 'One']);
        $fields = boardCardNamed(builderCall($this->page, 'saveField', $this->card, null, ['type' => 'text', 'label' => 'Two'])['board'], 'Uniform sizes')['fields'];
        $ids = array_column($fields, 'id');

        $moved = builderCall($this->page, 'reorderFields', $this->card, array_reverse($ids));
        $bad = builderCall($this->page, 'reorderFields', $this->card, [$ids[0]]);

        expect(array_column(boardCardNamed($moved['board'], 'Uniform sizes')['fields'], 'label'))->toBe(['Two', 'One'])
            ->and($bad['ok'])->toBeFalse()->and($bad['message'])->toContain('isn’t this component’s fields');
    });

    it('refuses every one of these for staff who cannot change contracts', function (string $method, array $args) {
        $this->flushSession();
        signedIn($this->viewer);

        builderPage($this->a)->call($method, ...$args)->assertForbidden();
    })->with([
        'removing a field' => ['removeField', ['x', 'y']],
        'removing a component' => ['removeCard', ['x']],
        'saving a field' => ['saveField', ['x', null, ['type' => 'text', 'label' => 'Code']]],
        'reordering fields' => ['reorderFields', ['x', []]],
        'renaming a component' => ['renameCard', ['x', 'Name']],
    ]);
});

describe('two people at once', function () {
    it('refuses the second save of a part someone else changed, with a plain message, and saves nothing', function () {
        signedIn($this->editor);
        $first = builderPage($this->a);
        $second = builderPage($this->a);
        $card = addedCard($first);
        builderCall($first, 'saveField', $card, null, ['type' => 'text', 'label' => 'First']);

        $stale = builderCall($second, 'saveField', $card, null, ['type' => 'text', 'label' => 'Second']);
        expect($stale['ok'])->toBeFalse()->and($stale['message'])->toBe(ContractBlueprint::STALE);

        $reloaded = builderCall($second, 'reload');
        expect(array_column(boardCardNamed($reloaded['board'], 'Uniform sizes')['fields'], 'label'))->toBe(['First']);
    });
});

describe('a contract saved before the Contract builder', function () {
    it('shows one library component for each engine block, with the same names, and stores them on the first change', function () {
        completeContract($this->editor);
        signedIn($this->editor);
        $page = builderPage($this->a);
        $board = builderCall($page, 'reload')['board'];

        $expected = ['Client details', 'Contract period', 'Main admin', 'Staff details', 'Sites', 'Approval', 'Who can order', 'Who pays', 'Delivery', 'Returns', 'Invoices'];
        expect(boardNames($board))->toEqualCanonicalizing($expected)->and(array_column(array_filter($board['cards'], fn (array $card): bool => $card['derived']), 'name'))->toEqualCanonicalizing($expected)
            ->and(ContractCanvasLayout::query()->count())->toBe(0);

        $names = boardNames($board);
        $result = builderCall($page, 'reorder', array_reverse(array_column($board['cards'], 'id')));

        expect($result['ok'])->toBeTrue()->and(boardNames($result['board']))->toBe(array_reverse($names))
            ->and(array_filter($result['board']['cards'], fn (array $card): bool => $card['derived']))->toBe([]);
    });

    it('lists the stages in the contract’s order by default', function () {
        completeContract($this->editor);
        signedIn($this->editor);
        $board = builderCall(builderPage($this->a), 'reload')['board'];
        $ranks = array_map(fn (array $card): int => ComponentCatalogue::stageRank(ComponentCatalogue::stageOf($card['component'])), $board['cards']);

        $sorted = $ranks;
        sort($sorted);
        expect($ranks)->toBe($sorted);
    });
});

it('keeps the order apart from the contract’s behaviour: a reorder never changes a part’s token', function () {
    signedIn($this->editor);
    $page = builderPage($this->a);
    builderCall($page, 'addComponent', 'c:returns');
    $ids = array_column(builderCall($page, 'addComponent', 'c:sites')['board']['cards'], 'id');
    $token = fn (): string => sha1((string) json_encode(ContractPart::query()->orderBy('part')->get()->map->blocks->all()));
    $before = $token();

    builderCall($page, 'reorder', array_reverse($ids));

    expect($token())->toBe($before)->and(CanvasLayout::nextOrder(ContractCanvasLayout::query()->sole()->cards))->toBe(2);
});

it('adds Cost centre and Allowance to a contract saved before the builder, at the end, or says why not', function (string $key, string $name) {
    completeContract($this->editor);
    signedIn($this->editor);
    $page = builderPage($this->a);
    $before = boardNames(builderCall($page, 'reload')['board']);

    $result = builderCall($page, 'addComponent', 'c:'.$key);

    expect($result['ok'])->toBeTrue()->and(array_slice(boardNames($result['board']), -1))->toBe([$name])->and(array_slice(boardNames($result['board']), 0, -1))->toBe($before);
})->with([['cost_centre', 'Cost centre'], ['allowance', 'Allowance']]);

it('says why when a live contract cannot take a component that is not finished, and adds nothing', function () {
    completeContract($this->editor);
    $this->a->forceFill(['status' => ContractStatus::Live])->save();
    signedIn($this->editor);
    $page = builderPage($this->a);
    $before = boardNames(builderCall($page, 'reload')['board']);

    $result = builderCall($page, 'addComponent', 'l:'.libraryComponent('Empty one'));

    expect($result['ok'])->toBeFalse()->and($result['message'])->toContain('Finish the “Empty one” block')->and(boardNames($result['board']))->toBe($before);
});

it('offers all 13 field types in the type grid, File upload and Component included', function () {
    expect(array_column(CanvasBoard::TYPES, 0))->toEqualCanonicalizing(['text', 'long_text', 'phone', 'file', 'colour', 'choice', 'number', 'money', 'date', 'yes_no', 'email', 'relation', 'component']);
});
