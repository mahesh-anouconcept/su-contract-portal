<?php

use App\Auth\StaffRoles;
use App\ContractEngine\CanvasLayout;
use App\ContractEngine\Components\ComponentCatalogue;
use App\ContractEngine\ContractParts;
use App\Enums\ContractPartName;
use App\Enums\ContractStatus;
use App\Filament\Staff\Pages\ContractBlueprint;
use App\Filament\Staff\Pages\ContractHub;
use App\Models\Contract;
use App\Models\ContractPart;
use App\Models\LibraryBlock;
use App\Support\ContractContext;
use Filament\Facades\Filament;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function () {
    app(StaffRoles::class)->seedRoles();
    Filament::setCurrentPanel(Filament::getPanel('lunar'));
    $this->a = Contract::factory()->create(['name' => 'Alpha', 'status' => ContractStatus::Draft]);
    $this->b = Contract::factory()->create(['name' => 'Bravo', 'status' => ContractStatus::Draft]);
    $this->editor = builderStaff();
    $this->viewer = staffWith(['ViewAny:Contract']);
    app(ContractContext::class)->set($this->a);
});

function blueprintPage(Contract $contract): Testable
{
    return Livewire::test(ContractBlueprint::class, ['contract' => $contract->slug]);
}

/**
 * Calls a canvas method and returns what the browser gets back: `ok`, `message` and the new `board`.
 *
 * @return array{ok: bool, message: string, board: array<string, mixed>}
 */
function canvasCall(Testable $page, string $method, mixed ...$args): array
{
    $result = [];
    $page->call($method, ...$args)->assertHasNoErrors()->assertReturned(function (array $returned) use (&$result): bool {
        $result = $returned;

        return true;
    });

    return $result;
}

/**
 * @param  array<string, mixed>  $board
 * @return array<string, mixed> the card with this name, from a board
 */
function boardCard(array $board, string $name): array
{
    return collect($board['cards'])->firstWhere('name', $name) ?? throw new RuntimeException("No card called {$name} on the board.");
}

/**
 * @param  array<string, mixed>  $card
 * @return array<string, mixed>
 */
function boardField(array $card, string $label): array
{
    return collect($card['fields'])->firstWhere('label', $label) ?? throw new RuntimeException("No field called {$label} on the card.");
}

/** @return list<array<string, mixed>> the blocks stored in a part of contract A */
function storedBlocks(string $part): array
{
    return ContractPart::query()->where('part', $part)->first()?->blocks ?? [];
}

/** @return array<string, mixed>|null the stored card of a name */
function storedCardNamed(string $name): ?array
{
    foreach (ContractPart::query()->get() as $part) {
        foreach ($part->blocks as $block) {
            if ($block['type'] === 'blueprint_block' && $block['data']['name'] === $name) {
                return $block;
            }
        }
    }

    return null;
}

function storedCards(): int
{
    return collect(ContractPart::query()->get())->sum(fn (ContractPart $part): int => count(array_filter($part->blocks, fn (array $block): bool => $block['type'] === 'blueprint_block')));
}

describe('who can open the page', function () {
    it('opens for staff who can see contracts, and shows the canvas', function () {
        signedIn($this->viewer);

        $this->get("/admin/contracts/{$this->a->slug}/blueprint")->assertOk()
            ->assertSee('Blueprint')->assertSee('This contract')->assertSee('+ New component')->assertSee('Drop a field here')->assertSee('Undo');
    });

    it('refuses staff without "See contracts", with 403', function () {
        signedIn(staffWith(['ViewAny:Staff', 'Update:Contract', 'Manage:BlockLibrary']));
        $this->get("/admin/contracts/{$this->a->slug}/blueprint")->assertForbidden();

        $this->flushSession();
        signedIn(staffMember());
        $this->get("/admin/contracts/{$this->a->slug}/blueprint")->assertForbidden();
    });

    it('answers 404 for a contract the staff member cannot see, and for one that does not exist', function () {
        signedIn(limitedStaff(['ViewAny:Contract', 'Update:Contract'], [$this->a]));

        $this->get("/admin/contracts/{$this->a->slug}/blueprint")->assertOk();
        $this->get("/admin/contracts/{$this->b->slug}/blueprint")->assertNotFound();
        $this->get('/admin/contracts/no-such-contract/blueprint')->assertNotFound();
    });

    it('sends guests to sign in and staff without MFA to set it up', function () {
        $this->get("/admin/contracts/{$this->a->slug}/blueprint")->assertRedirect('/admin');

        signedIn(staffMember(mfa: false, roles: ['super_admin']));
        $this->get("/admin/contracts/{$this->a->slug}/blueprint")->assertRedirect('/admin/multi-factor-authentication/set-up');
    });

    it('keeps client people out: the page is on the staff panel only', function () {
        $world = clientWorld();
        actAs($world['owner']);

        $this->get("/admin/contracts/{$world['contract']->slug}/blueprint")->assertRedirect('/admin');
    });

    it('is a tab of the contract hub, for the same people', function () {
        signedIn($this->viewer);

        expect(Livewire::test(ContractHub::class, ['contract' => $this->a->slug])->instance()->tabs())->toHaveKey('blueprint');
    });
});

describe('adding components and cards', function () {
    it('drops a ready-made component on the canvas with its settings, and stores its place', function () {
        signedIn($this->editor);
        $result = canvasCall(blueprintPage($this->a), 'addComponent', 'sites', 400, 120);

        expect($result['ok'])->toBeTrue()->and($result['message'])->toBe('Added “Sites” to this contract');

        $card = boardCard($result['board'], 'Sites');
        expect($card['component'])->toBe('sites')->and($card['x'])->toBe(400)->and($card['y'])->toBe(120)
            ->and(array_column($card['fields'], 'label'))->toBe(['Site name', 'Address'])
            ->and(boardField($card, 'Site name')['engine'])->toBeTrue()
            ->and(array_column(storedBlocks('people_accounts'), 'type'))->toBe(['branches', 'blueprint_block'])
            ->and(app(CanvasLayout::class)->read())->toBe([storedCardNamed('Sites')['key'] => ['x' => 400, 'y' => 120]]);
    });

    it('puts a card in the next free place when it is added without a position (the keyboard way)', function () {
        signedIn($this->editor);
        $page = blueprintPage($this->a);
        $first = canvasCall($page, 'addComponent', 'sites');
        $second = canvasCall($page, 'addComponent', 'who_pays');

        expect(boardCard($second['board'], 'Sites')['x'])->toBe(40)->and(boardCard($second['board'], 'Sites')['y'])->toBe(40)
            ->and(boardCard($second['board'], 'Who pays')['x'])->toBe(360)->and($first['ok'])->toBeTrue();
    });

    it('refuses a second card for the same component, an unknown one, Embroidery, and Invoices that has no set-up yet, and stores nothing', function (string $component, string $message) {
        signedIn($this->editor);
        $page = blueprintPage($this->a);
        canvasCall($page, 'addComponent', 'sites');
        $stored = storedCards();
        $result = canvasCall($page, 'addComponent', $component);

        expect($result['ok'])->toBeFalse()->and($result['message'])->toContain($message)->and(storedCards())->toBe($stored);
    })->with([
        'again' => ['sites', 'already on this contract'],
        'unknown' => ['nothing', 'isn’t one the portal knows'],
        'embroidery' => ['embroidery', 'coming later'],
        'invoices' => ['invoices', 'needs its set-up first'],
    ]);

    it('makes a card for this contract only with "+ New component", and nothing goes to the library', function () {
        signedIn($this->editor);
        $result = canvasCall(blueprintPage($this->a), 'addCard', 'Uniform sizes', 200, 80);
        $card = boardCard($result['board'], 'Uniform sizes');
        $stored = storedCardNamed('Uniform sizes');

        expect($result['message'])->toBe('Created “Uniform sizes”. Drag fields into it.')
            ->and($card['component'])->toBeNull()->and($card['fields'])->toBe([])->and($card['x'])->toBe(200)
            ->and($stored['data']['fields'])->toBe([])
            ->and(LibraryBlock::query()->count())->toBe(0)
            ->and(canvasCall(blueprintPage($this->a), 'addCard', '   ')['message'])->toBe('Give the component a name.');
    });

    it('keeps a position inside the canvas', function () {
        signedIn($this->editor);
        canvasCall(blueprintPage($this->a), 'addCard', 'Far away', -50, 99999);

        expect(array_values(app(CanvasLayout::class)->read()))->toBe([['x' => 0, 'y' => 20000]]);
    });
});

describe('fields and their answers', function () {
    beforeEach(function () {
        signedIn($this->editor);
        $this->page = blueprintPage($this->a);
        $this->board = canvasCall($this->page, 'addComponent', 'sites')['board'];
        $this->board = canvasCall($this->page, 'addComponent', 'staff_details')['board'];
        $this->sites = boardCard($this->board, 'Sites');
        $this->staff = boardCard($this->board, 'Staff details');
    });

    it('adds a field of each type to a card, for this contract only, and marks it as changed', function (string $type, string $stored, ?string $unit) {
        $result = canvasCall($this->page, 'saveField', $this->sites['id'], null, ['type' => $type, 'label' => 'Extra', 'mode' => 'same']);
        $field = collect(storedCardNamed('Sites')['data']['fields'])->firstWhere('label', 'Extra');
        $card = boardCard($result['board'], 'Sites');

        expect($result['message'])->toBe('Added “Extra”, for this contract only')
            ->and($field['type'])->toBe($stored)->and($field['unit'] ?? null)->toBe($unit)->and($field['own'])->toBeTrue()->and($field['filled_by'])->toBe('southern_uniforms')
            ->and($card['changed'])->toBeTrue()->and(boardField($card, 'Extra')['type'])->toBe($type)->and(boardField($card, 'Extra')['own'])->toBeTrue();
    })->with([
        'text' => ['text', 'text', null],
        'pick list' => ['choice', 'choice', null],
        'number' => ['number', 'number', null],
        'money (stored in cents)' => ['money', 'number', 'cents'],
        'date' => ['date', 'date', null],
        'yes or no' => ['yes_no', 'yes_no', null],
    ]);

    it('adds a field to a card of your own, and a pick list with typed choices', function () {
        $card = boardCard(canvasCall($this->page, 'addCard', 'Sizes')['board'], 'Sizes');
        $result = canvasCall($this->page, 'saveField', $card['id'], null, ['type' => 'choice', 'label' => 'Size', 'mode' => 'type', 'choices' => "Small\n Medium \n\nLarge"]);
        $field = storedCardNamed('Sizes')['data']['fields'][0];

        expect($field['choices'])->toBe(['Small', 'Medium', 'Large'])->and($field['own'] ?? false)->toBeFalse()
            ->and(boardField(boardCard($result['board'], 'Sizes'), 'Size')['choices'])->toBe(['Small', 'Medium', 'Large']);
    });

    it('sets where the choices come from, and draws the answer as a line, and sets it back to typed', function () {
        $result = canvasCall($this->page, 'saveField', $this->staff['id'], null, ['type' => 'choice', 'label' => 'Site', 'mode' => 'from', 'source' => ['card' => $this->sites['id'], 'field' => boardField($this->sites, 'Site name')['id']]]);
        $site = boardField(boardCard($result['board'], 'Staff details'), 'Site');
        $stored = collect(storedCardNamed('Staff details')['data']['fields'])->firstWhere('label', 'Site');

        expect($site['from'])->toBe(['card' => $this->sites['id'], 'field' => boardField($this->sites, 'Site name')['id']])
            ->and($stored['from'])->toBe(['block' => $this->sites['id'], 'field' => boardField($this->sites, 'Site name')['id']]);

        $back = canvasCall($this->page, 'saveField', $this->staff['id'], $site['id'], ['type' => 'choice', 'label' => 'Site', 'mode' => 'type', 'choices' => "North\nSouth"]);

        expect(boardField(boardCard($back['board'], 'Staff details'), 'Site')['from'])->toBeNull()
            ->and(collect(storedCardNamed('Staff details')['data']['fields'])->firstWhere('label', 'Site')['choices'])->toBe(['North', 'South']);
    });

    it('sets that a number, money or yes or no differs for each choice of a pick list, and back to the same for everyone', function (string $type) {
        $target = boardField($this->staff, 'Employment type');
        $set = canvasCall($this->page, 'saveField', $this->sites['id'], null, ['type' => $type, 'label' => 'Budget', 'mode' => 'vary', 'source' => ['card' => $this->staff['id'], 'field' => $target['id']]]);
        $budget = boardField(boardCard($set['board'], 'Sites'), 'Budget');

        expect($budget['vary'])->toBe(['card' => $this->staff['id'], 'field' => $target['id']])
            ->and(collect(storedCardNamed('Sites')['data']['fields'])->firstWhere('label', 'Budget')['vary_by'])->toBe(['block' => $this->staff['id'], 'field' => $target['id']]);

        $same = canvasCall($this->page, 'saveField', $this->sites['id'], $budget['id'], ['type' => $type, 'label' => 'Budget', 'mode' => 'same']);

        expect(boardField(boardCard($same['board'], 'Sites'), 'Budget')['vary'])->toBeNull()
            ->and(collect(storedCardNamed('Sites')['data']['fields'])->firstWhere('label', 'Budget'))->not->toHaveKey('vary_by');
    })->with(['number', 'money', 'yes_no']);

    it('refuses an answer that points at its own card, at a field that is not there, or at the wrong kind of field, and says why', function (string $kind, string $message) {
        $source = match ($kind) {
            'its own card' => ['card' => $this->staff['id'], 'field' => $this->staff['fields'][0]['id']],
            'a field that is not there' => ['card' => $this->sites['id'], 'field' => 'nope'],
            'a card that is not there' => ['card' => 'nope', 'field' => 'x'],
            'a plain text field' => ['card' => $this->sites['id'], 'field' => $this->sites['fields'][1]['id']],
        };
        $result = canvasCall($this->page, 'saveField', $this->staff['id'], null, ['type' => 'choice', 'label' => 'Bad', 'mode' => 'from', 'source' => $source]);

        expect($result['ok'])->toBeFalse()->and($result['message'])->toContain($message)
            ->and(collect(storedCardNamed('Staff details')['data']['fields'])->pluck('label')->all())->not->toContain('Bad');
    })->with([
        'its own card' => ['its own card', 'own component'],
        'a field that is not there' => ['a field that is not there', 'isn’t on this component'],
        'a card that is not there' => ['a card that is not there', 'isn’t in this contract'],
        'a plain text field' => ['a plain text field', 'pick list'],
    ]);

    it('changes the typed choices of a built-in list through the engine block, and clears them with an empty text', function () {
        $dept = boardField($this->staff, 'Department');
        $set = canvasCall($this->page, 'saveField', $this->staff['id'], $dept['id'], ['type' => 'choice', 'label' => 'ignored', 'choices' => "Teaching\nAdmin"]);

        expect(boardField(boardCard($set['board'], 'Staff details'), 'Department')['choices'])->toBe(['Teaching', 'Admin'])
            ->and(boardField(boardCard($set['board'], 'Staff details'), 'Department')['label'])->toBe('Department')
            ->and(collect(storedBlocks('people_accounts'))->firstWhere('type', 'staff_details')['data']['departments'])->toBe(['Teaching', 'Admin']);

        $clear = canvasCall($this->page, 'saveField', $this->staff['id'], $dept['id'], ['type' => 'choice', 'choices' => '']);

        expect(boardField(boardCard($clear['board'], 'Staff details'), 'Department')['choices'])->toBe([]);
    });

    it('ignores an engine or component the browser sends, and keeps built-in fields locked', function () {
        $card = boardCard(canvasCall($this->page, 'addCard', 'Plain')['board'], 'Plain');
        canvasCall($this->page, 'saveField', $card['id'], null, ['type' => 'text', 'label' => 'Forged', 'engine' => 'items_per_year', 'component' => 'allowance', 'own' => false]);
        $plain = storedCardNamed('Plain');

        expect($plain['data'])->not->toHaveKey('component')->and($plain['data']['fields'][0])->not->toHaveKey('engine');

        $dept = boardField($this->staff, 'Department');
        $rename = canvasCall($this->page, 'saveField', $this->staff['id'], $dept['id'], ['type' => 'text', 'label' => 'Renamed', 'mode' => 'same']);

        expect(boardField(boardCard($rename['board'], 'Staff details'), 'Department')['type'])->toBe('choice')
            ->and(collect(storedCardNamed('Staff details')['data']['fields'])->pluck('label')->all())->toContain('Department')->not->toContain('Renamed');
    });

    it('says so in plain words when a name is missing or too long, and when a field type is unknown', function (array $input, string $message) {
        $result = canvasCall($this->page, 'saveField', $this->sites['id'], null, $input);

        expect($result['ok'])->toBeFalse()->and($result['message'])->not->toBe('')->and($result['message'])->toContain($message);
    })->with([
        'no name' => [['type' => 'text', 'label' => ' '], 'Give the field a name.'],
        'too long' => [['type' => 'text', 'label' => str_repeat('x', 80)], 'label'],
        'unknown type' => [['type' => 'relation', 'label' => 'X'], 'Pick one of the field types.'],
    ]);

    it('removes a field you added, and refuses a built-in one or one that another field uses', function () {
        $added = canvasCall($this->page, 'saveField', $this->sites['id'], null, ['type' => 'text', 'label' => 'Temp']);
        $temp = boardField(boardCard($added['board'], 'Sites'), 'Temp');
        $gone = canvasCall($this->page, 'removeField', $this->sites['id'], $temp['id']);

        expect($gone['message'])->toBe('Removed “Temp”')->and(collect(boardCard($gone['board'], 'Sites')['fields'])->pluck('label')->all())->toBe(['Site name', 'Address']);

        $builtIn = canvasCall($this->page, 'removeField', $this->sites['id'], boardField($this->sites, 'Address')['id']);
        expect($builtIn['ok'])->toBeFalse()->and($builtIn['message'])->toBe('“Address” is built in, so it can’t be removed.');

        canvasCall($this->page, 'saveField', $this->staff['id'], null, ['type' => 'choice', 'label' => 'Site', 'mode' => 'from', 'source' => ['card' => $this->sites['id'], 'field' => boardField($this->sites, 'Site name')['id']]]);
        $own = canvasCall($this->page, 'saveField', $this->sites['id'], null, ['type' => 'choice', 'label' => 'Area', 'mode' => 'type', 'choices' => "N\nS"]);
        $area = boardField(boardCard($own['board'], 'Sites'), 'Area');
        canvasCall($this->page, 'saveField', $this->staff['id'], null, ['type' => 'choice', 'label' => 'Where', 'mode' => 'from', 'source' => ['card' => $this->sites['id'], 'field' => $area['id']]]);
        $used = canvasCall($this->page, 'removeField', $this->sites['id'], $area['id']);

        expect($used['ok'])->toBeFalse()->and($used['message'])->toContain('“Area”')->toContain('Staff details')
            ->and(collect(storedCardNamed('Sites')['data']['fields'])->pluck('label')->all())->toContain('Area');
    });
});

describe('moving and removing cards', function () {
    beforeEach(function () {
        signedIn($this->editor);
        $this->page = blueprintPage($this->a);
        $this->sites = boardCard(canvasCall($this->page, 'addComponent', 'sites', 40, 40)['board'], 'Sites');
        $this->pays = boardCard(canvasCall($this->page, 'addComponent', 'who_pays', 360, 40)['board'], 'Who pays');
        $this->custom = boardCard(canvasCall($this->page, 'addCard', 'Sizes', 40, 300)['board'], 'Sizes');
    });

    it('moves a card and stores only that card’s place, leaving the other cards where they are', function () {
        $result = canvasCall($this->page, 'moveCard', $this->sites['id'], 500, 260);

        expect(boardCard($result['board'], 'Sites')['x'])->toBe(500)->and(boardCard($result['board'], 'Sites')['y'])->toBe(260)
            ->and(boardCard($result['board'], 'Who pays')['x'])->toBe(360)
            ->and(app(CanvasLayout::class)->read()[$this->sites['id']])->toBe(['x' => 500, 'y' => 260])
            ->and(app(CanvasLayout::class)->read()[$this->pays['id']])->toBe(['x' => 360, 'y' => 40]);
    });

    it('removes a card of your own, and a ready-made one together with its settings', function () {
        $custom = canvasCall($this->page, 'removeCard', $this->custom['id']);
        expect($custom['message'])->toBe('Removed “Sizes” from this contract')->and(storedCardNamed('Sizes'))->toBeNull();

        $sites = canvasCall($this->page, 'removeCard', $this->sites['id']);
        expect($sites['ok'])->toBeTrue()->and(storedCardNamed('Sites'))->toBeNull()
            ->and(collect(storedBlocks('people_accounts'))->pluck('type')->all())->not->toContain('branches')
            ->and(array_column($sites['board']['cards'], 'name'))->toBe(['Who pays']);
    });

    it('refuses to remove a component that every contract needs, and says so', function () {
        $result = canvasCall($this->page, 'removeCard', $this->pays['id']);

        expect($result['ok'])->toBeFalse()->and($result['message'])->toBe('“Who pays” is needed by every contract, so it can’t be removed.')
            ->and(storedCardNamed('Who pays'))->not->toBeNull()->and($this->pays['locked'])->toBeTrue();
    });

    it('refuses to remove a card that another card’s answer points at, and names who uses it', function () {
        $staff = boardCard(canvasCall($this->page, 'addComponent', 'staff_details')['board'], 'Staff details');
        canvasCall($this->page, 'saveField', $staff['id'], null, ['type' => 'choice', 'label' => 'Site', 'mode' => 'from', 'source' => ['card' => $this->sites['id'], 'field' => $this->sites['fields'][0]['id']]]);
        $result = canvasCall($this->page, 'removeCard', $this->sites['id']);

        expect($result['ok'])->toBeFalse()->and($result['message'])->toContain('Staff details')->and(storedCardNamed('Sites'))->not->toBeNull();
    });
});

describe('undo', function () {
    beforeEach(function () {
        signedIn($this->editor);
        $this->page = blueprintPage($this->a);
    });

    it('says there is nothing to undo at the start', function () {
        $result = canvasCall($this->page, 'undo');

        expect($result['ok'])->toBeFalse()->and($result['message'])->toBe('Nothing to undo')->and($result['board']['canUndo'])->toBeFalse();
    });

    it('takes back an added card, a field, and a move, one step at a time, by saving the earlier state', function () {
        $sites = boardCard(canvasCall($this->page, 'addComponent', 'sites', 40, 40)['board'], 'Sites');
        $field = canvasCall($this->page, 'saveField', $sites['id'], null, ['type' => 'text', 'label' => 'Temp']);
        $moved = canvasCall($this->page, 'moveCard', $sites['id'], 400, 400);

        expect($moved['board']['canUndo'])->toBeTrue();

        $undoMove = canvasCall($this->page, 'undo');
        expect($undoMove['message'])->toBe('Undone')->and(boardCard($undoMove['board'], 'Sites')['x'])->toBe(40)
            ->and(collect(boardCard($undoMove['board'], 'Sites')['fields'])->pluck('label')->all())->toContain('Temp');

        $undoField = canvasCall($this->page, 'undo');
        expect(collect(boardCard($undoField['board'], 'Sites')['fields'])->pluck('label')->all())->not->toContain('Temp');

        $undoAdd = canvasCall($this->page, 'undo');
        expect($undoAdd['board']['cards'])->toBe([])->and(storedCards())->toBe(0)->and($undoAdd['board']['canUndo'])->toBeFalse()
            ->and($field['ok'])->toBeTrue();
    });

    it('brings a removed card back with its fields, its answers and its place', function () {
        $page = $this->page;
        $sites = boardCard(canvasCall($page, 'addComponent', 'sites', 40, 40)['board'], 'Sites');
        $staff = boardCard(canvasCall($page, 'addComponent', 'staff_details', 400, 40)['board'], 'Staff details');
        canvasCall($page, 'saveField', $staff['id'], null, ['type' => 'choice', 'label' => 'Site', 'mode' => 'from', 'source' => ['card' => $sites['id'], 'field' => $sites['fields'][0]['id']]]);
        canvasCall($page, 'saveField', $sites['id'], null, ['type' => 'text', 'label' => 'Region']);
        $own = canvasCall($page, 'addCard', 'Sizes', 40, 300);
        $field = canvasCall($page, 'saveField', boardCard($own['board'], 'Sizes')['id'], null, ['type' => 'text', 'label' => 'Size']);
        $removed = canvasCall($page, 'removeCard', boardCard($field['board'], 'Sizes')['id']);

        expect(storedCardNamed('Sizes'))->toBeNull();

        $back = canvasCall($page, 'undo');
        $card = boardCard($back['board'], 'Sizes');

        expect($back['ok'])->toBeTrue()->and($removed['ok'])->toBeTrue()
            ->and(array_column($card['fields'], 'label'))->toBe(['Size'])->and($card['x'])->toBe(40)->and($card['y'])->toBe(300)
            ->and(storedCardNamed('Sizes')['key'])->not->toBe(boardCard($field['board'], 'Sizes')['id']);

        // A removed ready-made card comes back with its settings, and the answer that pointed at it is intact.
        canvasCall($page, 'saveField', $staff['id'], boardField($staff, 'Department')['id'], ['type' => 'choice', 'choices' => 'Admin']);
        $gone = canvasCall($page, 'removeCard', $staff['id']);
        $restored = canvasCall($page, 'undo');

        expect($gone['ok'])->toBeTrue()->and(array_column($gone['board']['cards'], 'name'))->not->toContain('Staff details')
            ->and(boardCard($restored['board'], 'Staff details')['x'])->toBe(400)
            ->and(boardField(boardCard($restored['board'], 'Staff details'), 'Department')['choices'])->toBe(['Admin'])
            ->and(boardField(boardCard($restored['board'], 'Staff details'), 'Site')['from']['card'])->toBe($sites['id']);
    });

    it('is refused when someone else changed the part since, like any other save', function () {
        $card = boardCard(canvasCall($this->page, 'addCard', 'Sizes')['board'], 'Sizes');
        saveBlueprintPart('ordering', [...storedBlocks('ordering'), bpBlock('Someone else’s')], $this->editor);
        $result = canvasCall($this->page, 'undo');

        expect($result['ok'])->toBeFalse()->and($result['message'])->toBe(ContractBlueprint::STALE)
            ->and(storedCardNamed('Sizes'))->not->toBeNull()->and($card['name'])->toBe('Sizes');
    });
});

describe('two people at once', function () {
    it('shows a plain message when someone else changed the contract, saves nothing, and works again after a reload', function () {
        signedIn($this->editor);
        $page = blueprintPage($this->a);
        canvasCall($page, 'addCard', 'First');
        saveBlueprintPart('ordering', [...storedBlocks('ordering'), bpBlock('Theirs')], $this->editor);
        $result = canvasCall($page, 'addCard', 'Second');

        expect($result['ok'])->toBeFalse()->and($result['message'])->toBe('Someone else changed this contract. Reload to see their change.')
            ->and(storedCardNamed('Second'))->toBeNull()->and(storedCardNamed('Theirs'))->not->toBeNull()
            ->and(array_column(canvasCall($page, 'reload')['board']['cards'], 'name'))->toContain('Theirs');

        expect(canvasCall($page, 'addCard', 'Second')['ok'])->toBeTrue()->and(storedCardNamed('Second'))->not->toBeNull();
    });

    it('lets two people move different cards, and both moves stay', function () {
        signedIn($this->editor);
        $one = blueprintPage($this->a);
        $two = blueprintPage($this->a);
        $first = boardCard(canvasCall($one, 'addCard', 'One', 40, 40)['board'], 'One');
        $second = boardCard(canvasCall($one, 'addCard', 'Two', 360, 40)['board'], 'Two');
        canvasCall($two, 'reload');
        canvasCall($one, 'moveCard', $first['id'], 100, 100);
        canvasCall($two, 'moveCard', $second['id'], 700, 200);

        expect(app(CanvasLayout::class)->read())->toBe([$first['id'] => ['x' => 100, 'y' => 100], $second['id'] => ['x' => 700, 'y' => 200]]);
    });
});

describe('contracts saved before the canvas', function () {
    beforeEach(function () {
        $payments = ComponentCatalogue::engineBlock('who_pays');
        saveBuilderPart('payments', [$payments], $this->editor);
        $this->tokens = fn (): string => ContractPart::query()->get()->map(fn (ContractPart $part): string => json_encode($part->blocks))->implode('|');
    });

    it('shows a card for an engine block that has none, and writes nothing for a viewer', function () {
        signedIn($this->viewer);
        $before = ($this->tokens)();
        $page = blueprintPage($this->a);
        $board = $page->instance()->board();

        expect(boardCard($board, 'Who pays')['derived'])->toBeTrue()->and(boardCard($board, 'Who pays')['locked'])->toBeTrue()
            ->and($board['canEdit'])->toBeFalse()
            ->and(($this->tokens)())->toBe($before)->and(storedCards())->toBe(0)->and(app(CanvasLayout::class)->read())->toBe([]);
    });

    it('stores the derived cards on an editor’s first change, and a field added to one counts as the contract’s own', function () {
        signedIn($this->editor);
        $page = blueprintPage($this->a);
        $derived = boardCard($page->instance()->board(), 'Who pays');

        expect($derived['id'])->toStartWith('tmp:');

        $result = canvasCall($page, 'saveField', $derived['id'], null, ['type' => 'text', 'label' => 'PO number']);
        $card = boardCard($result['board'], 'Who pays');

        expect($result['ok'])->toBeTrue()->and($card['derived'])->toBeFalse()->and($card['id'])->not->toStartWith('tmp:')
            ->and(storedCardNamed('Who pays')['data']['fields'][1]['own'])->toBeTrue()
            ->and(app(CanvasLayout::class)->read())->toHaveKey($card['id']);
    });

    it('stores nothing when the first change is refused', function () {
        signedIn($this->editor);
        $page = blueprintPage($this->a);
        $derived = boardCard($page->instance()->board(), 'Who pays');
        $result = canvasCall($page, 'removeCard', $derived['id']);

        expect($result['ok'])->toBeFalse()->and(storedCards())->toBe(0);
    });
});

describe('permissions, both ways', function () {
    it('lets staff who may change contracts use every canvas method', function (string $method, array $args) {
        signedIn($this->editor);
        $page = blueprintPage($this->a);
        $made = canvasCall($page, 'addCard', 'Base', 40, 40);
        $card = boardCard($made['board'], 'Base');
        $args = array_map(fn (mixed $arg): mixed => $arg === '@card' ? $card['id'] : $arg, $args);

        $result = canvasCall($page, $method, ...$args);
        expect($result)->toHaveKey('ok')->and($result)->toHaveKey('board');
    })->with([
        'addComponent' => ['addComponent', ['sites']],
        'addCard' => ['addCard', ['Another']],
        'saveField' => ['saveField', ['@card', null, ['type' => 'text', 'label' => 'F']]],
        'removeCard' => ['removeCard', ['@card']],
        'moveCard' => ['moveCard', ['@card', 5, 5]],
        'undo' => ['undo', []],
        'reload' => ['reload', []],
    ]);

    it('refuses every change without "Change how a contract is set up", on the server, and changes nothing', function (string $method, array $args) {
        signedIn($this->viewer);
        blueprintPage($this->a)->call($method, ...$args)->assertForbidden();

        expect(storedCards())->toBe(0)->and(app(CanvasLayout::class)->read())->toBe([]);
    })->with([
        'addComponent' => ['addComponent', ['sites', 1, 1]],
        'addCard' => ['addCard', ['Another']],
        'saveField' => ['saveField', ['abc', null, ['type' => 'text', 'label' => 'F']]],
        'removeField' => ['removeField', ['abc', 'def']],
        'removeCard' => ['removeCard', ['abc']],
        'moveCard' => ['moveCard', ['abc', 5, 5]],
        'undo' => ['undo', []],
    ]);

    it('does not offer changes to staff who cannot make them', function () {
        signedIn($this->viewer);

        expect(blueprintPage($this->a)->instance()->board()['canEdit'])->toBeFalse();

        signedIn($this->editor);

        expect(blueprintPage($this->a)->instance()->board()['canEdit'])->toBeTrue();
    });
});

describe('two clients', function () {
    beforeEach(function () {
        $this->theirs = inContract($this->b, function () {
            $by = builderStaff();
            $made = asStaff($by, function () use ($by) {
                $parts = app(ContractParts::class);
                $parts->saveMany(['ordering' => [[bpBlock('Their list', [[...bpList('Code'), 'ref' => 'tmp:2']]) + ['ref' => 'tmp:1'], bpBlock('Their sizes', [bpField('Size')]) + ['ref' => 'tmp:3']], $parts->token(ContractPartName::Ordering)]], ['tmp:1' => ['x' => 9, 'y' => 9], 'tmp:3' => ['x' => 99, 'y' => 99]], $by);
            });

            return collect(ContractPart::query()->where('part', 'ordering')->sole()->blocks);
        });
        $this->list = $this->theirs->firstWhere('data.name', 'Their list');
        $this->sizes = $this->theirs->firstWhere('data.name', 'Their sizes');
        signedIn($this->editor);
        $this->page = blueprintPage($this->a);
        $this->mine = boardCard(canvasCall($this->page, 'addCard', 'Mine', 40, 40)['board'], 'Mine');
        $this->snapshot = fn (): string => inContract($this->b, fn () => json_encode([ContractPart::query()->get()->map->blocks, app(CanvasLayout::class)->read()]));
    });

    it('cannot see, change, move or remove another contract’s card by its key', function (string $method, array $args) {
        $before = ($this->snapshot)();
        $args = array_map(fn (mixed $arg): mixed => $arg === '@theirs' ? $this->sizes['key'] : $arg, $args);
        $result = canvasCall($this->page, $method, ...$args);

        expect($result['ok'])->toBeFalse()->and($result['message'])->toContain('isn’t in this contract')
            ->and(($this->snapshot)())->toBe($before)->and(array_column($result['board']['cards'], 'name'))->toBe(['Mine']);
    })->with([
        'add a field' => ['saveField', ['@theirs', null, ['type' => 'text', 'label' => 'Sneaky']]],
        'change a field' => ['saveField', ['@theirs', 'x', ['type' => 'text', 'label' => 'Sneaky']]],
        'remove a field' => ['removeField', ['@theirs', 'x']],
        'remove the card' => ['removeCard', ['@theirs']],
        'move the card' => ['moveCard', ['@theirs', 1, 1]],
    ]);

    it('cannot point an answer at another contract’s field', function () {
        $before = ($this->snapshot)();
        $result = canvasCall($this->page, 'saveField', $this->mine['id'], null, ['type' => 'choice', 'label' => 'Stolen', 'mode' => 'from', 'source' => ['card' => $this->list['key'], 'field' => $this->list['data']['fields'][0]['key']]]);

        expect($result['ok'])->toBeFalse()->and($result['message'])->toContain('isn’t in this contract')
            ->and(storedCardNamed('Mine')['data']['fields'])->toBe([])->and(($this->snapshot)())->toBe($before);

        $vary = canvasCall($this->page, 'saveField', $this->mine['id'], null, ['type' => 'number', 'label' => 'Stolen', 'mode' => 'vary', 'source' => ['card' => $this->list['key'], 'field' => $this->list['data']['fields'][0]['key']]]);

        expect($vary['ok'])->toBeFalse()->and(storedCardNamed('Mine')['data']['fields'])->toBe([]);
    });

    it('never shows another contract’s cards or places', function () {
        expect(array_column(canvasCall($this->page, 'reload')['board']['cards'], 'name'))->toBe(['Mine'])
            ->and(array_keys(app(CanvasLayout::class)->read()))->toBe([$this->mine['id']]);
    });

    it('answers 404 for another contract’s slug when the staff member may only see one', function () {
        signedIn(limitedStaff(['ViewAny:Contract', 'Update:Contract'], [$this->a]));

        $this->get("/admin/contracts/{$this->b->slug}/blueprint")->assertNotFound();
    });
});

describe('what the page shows', function () {
    it('shows a label with markup as text, in the page source and on the board', function () {
        signedIn($this->editor);
        $page = blueprintPage($this->a);
        $payload = '<script>alert(1)</script>';
        $card = boardCard(canvasCall($page, 'addCard', $payload)['board'], $payload);
        canvasCall($page, 'saveField', $card['id'], null, ['type' => 'text', 'label' => '<img src=x onerror=alert(2)>']);

        $this->get("/admin/contracts/{$this->a->slug}/blueprint")->assertOk()
            ->assertDontSee($payload, false)->assertDontSee('<img src=x onerror=alert(2)>', false);
    });

    it('shows help only behind information icons, and none of the old developer words', function () {
        signedIn($this->viewer);
        $html = $this->get("/admin/contracts/{$this->a->slug}/blueprint")->assertOk()->getContent();
        $visible = strip_tags(preg_replace('/<script.*?<\/script>|<style.*?<\/style>/s', '', $html));

        expect($html)->toContain('class="tip"')->and($visible)->not->toContain('relation')->not->toContain('1→∞')->not->toContain('Block library')->not->toContain('engine');
    });

    it('keeps the Components tab as a disabled place holder until it is built', function () {
        signedIn($this->viewer);

        $this->get("/admin/contracts/{$this->a->slug}/blueprint")->assertSee('aria-disabled="true"', false)->assertSee('Coming later');
    });

    it('lets the keyboard add, move and open: every card, field and palette item is a button that takes a key', function () {
        signedIn($this->editor);
        $html = $this->get("/admin/contracts/{$this->a->slug}/blueprint")->getContent();

        expect($html)->toContain('@keydown.enter.prevent="addComponent(p.key)"')->toContain('@keydown="cardKey($event, c)"')
            ->toContain('@keydown.enter.prevent="openField(c, f)"')->toContain('@click="addFieldTo(c, null)"')->toContain('prefers-reduced-motion');
    });
});
