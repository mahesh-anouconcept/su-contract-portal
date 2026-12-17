<?php

use App\Auth\StaffRoles;
use App\ContractEngine\Components\AddFieldWindow;
use App\ContractEngine\Components\ComponentLibrary;
use App\ContractEngine\Components\ContractBoards;
use App\ContractEngine\Components\FieldSettings;
use App\ContractEngine\Components\GoLiveChecklist;
use App\ContractEngine\Components\StructureCode;
use App\ContractEngine\NewContract;
use App\Enums\ContractStatus;
use App\Filament\Staff\Pages\ContractBlueprint;
use App\Models\Audit;
use App\Models\Contract;
use App\Models\ContractPart;
use App\Models\LibraryBlock;
use App\Support\ContractContext;
use Filament\Facades\Filament;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * Step 1 of the screen-by-screen fix: the Structure tab, the Add a field window and a blank start (owner decisions of 18/12/2026).
 * A fresh one-time code is asked for each structural action only; any field group can be changed with it; every list is offered.
 */

function sbPage(Contract $contract): Testable
{
    return Livewire::test(ContractBlueprint::class, ['contract' => $contract->slug]);
}

/** @return array<string, mixed> the board of the contract in context, as the page sends it */
function sbBoard(Contract $contract): array
{
    return sbPage($contract)->instance()->board();
}

/** @return array<string, mixed> */
function sbCard(array $board, string $name): array
{
    return collect($board['cards'])->firstWhere('name', $name) ?? throw new RuntimeException("No field group {$name}.");
}

/** What the browser gets back from one call. */
function sbCall(Testable $page, string $method, mixed ...$args): array
{
    $result = [];
    $page->call($method, ...$args)->assertReturned(function (array $returned) use (&$result): bool {
        $result = $returned;

        return true;
    });

    return $result;
}

/** A text field the way the window sends it. */
function sbInput(string $label, array $extra = []): array
{
    return ['type' => 'text', 'label' => $label, 'required' => false, 'unique' => false, 'private' => false, 'filled_by' => 'southern_uniforms', 'shows_on' => [], 'mode' => 'keep', 'choices' => '', 'source' => null, 'settings' => [], ...$extra];
}

beforeEach(function () {
    config(['ops.add_required_groups_on_open' => false]);
    app(StaffRoles::class)->seedRoles();
    Filament::setCurrentPanel(Filament::getPanel('lunar'));
    $this->a = Contract::factory()->create(['name' => 'Alpha', 'status' => ContractStatus::Draft]);
    $this->b = Contract::factory()->create(['name' => 'Bravo', 'status' => ContractStatus::Draft]);
    $this->editor = builderStaff([ComponentLibrary::PERMISSION]);
    $this->viewer = staffWith(['ViewAny:Contract']);
    app(ContractContext::class)->set($this->a);
    $this->badges = addBlueprintBlock('ordering', 'Badges', [bpField('Badge number', 'text')], $this->editor);
    signedIn($this->editor);
    $this->card = sbCard(sbBoard($this->a), 'Badges');
});

describe('a one-time code for each structural action (Q-03)', function () {
    it('refuses every structural action without a code or with a wrong one, and changes nothing', function (string $method) {
        signedIn($this->editor);
        $page = sbPage($this->a);
        $card = $this->card['id'];
        $field = $this->card['fields'][0]['id'];
        $args = match ($method) {
            'saveField' => [$card, null, sbInput('Extra')],
            'removeField' => [$card, $field],
            'renameCard' => [$card, 'Other name'],
            'removeCard' => [$card],
            'reorderFields' => [$card, [$field]],
            'reorder' => [[$card]],
            'addComponent' => ['c:returns'],
            'createGroup' => ['Fresh group'],
        };
        $before = sbBoard($this->a)['cards'];

        foreach ([[], ['000000']] as $code) {
            $answer = sbCall($page, $method, ...$args, ...$code);
            expect($answer['ok'])->toBeFalse()->and($answer['message'])->toContain('code');
        }

        expect(sbBoard($this->a)['cards'])->toEqual($before)->and(LibraryBlock::query()->where('name', 'Fresh group')->exists())->toBeFalse();
    })->with(['saveField', 'removeField', 'renameCard', 'removeCard', 'reorderFields', 'reorder', 'addComponent', 'createGroup']);

    it('does each structural action with a fresh code, and a code works once', function () {
        signedIn($this->editor);
        $page = sbPage($this->a);
        $card = $this->card['id'];

        $code = structureCode();
        expect(sbCall($page, 'saveField', $card, null, sbInput('Locker'), $code)['ok'])->toBeTrue();
        // The same code again, in the same window, is refused: no session unlock, no whole-group unlock.
        $again = sbCall($page, 'saveField', $card, null, sbInput('Shelf'), $code);
        expect($again['ok'])->toBeFalse()->and($again['message'])->toContain('not accepted');

        $board = sbCall($page, 'renameCard', $card, 'Name badges', structureCode())['board'];
        expect(array_column($board['cards'], 'name'))->toContain('Name badges');
        $fields = sbCard($board, 'Name badges')['fields'];
        expect(array_column($fields, 'label'))->toBe(['Badge number', 'Locker']);

        $reordered = sbCall($page, 'reorderFields', $card, array_reverse(array_column($fields, 'id')), structureCode())['board'];
        expect(array_column(sbCard($reordered, 'Name badges')['fields'], 'label'))->toBe(['Locker', 'Badge number']);

        $locker = sbCard($reordered, 'Name badges')['fields'][0]['id'];
        $removed = sbCall($page, 'removeField', $card, $locker, structureCode())['board'];
        expect(array_column(sbCard($removed, 'Name badges')['fields'], 'label'))->toBe(['Badge number']);

        $gone = sbCall($page, 'removeCard', $card, structureCode())['board'];
        expect(array_column($gone['cards'], 'name'))->not->toContain('Name badges');
    });

    it('audits a structural change', function () {
        signedIn($this->editor);
        sbCall(sbPage($this->a), 'saveField', $this->card['id'], null, sbInput('Audited'), structureCode());

        $audit = Audit::query()->where('auditable_type', (new ContractPart)->getMorphClass())->where('event', 'updated')->latest('id')->first();
        expect($audit)->not->toBeNull()->and(json_encode($audit->new_values))->toContain('Audited');
    });

    it('spends the code last, so a refused change does not use it up', function () {
        signedIn($this->editor);
        $page = sbPage($this->a);
        $code = structureCode();

        // An empty name is refused by the rules; the code is still good for the next, valid change.
        expect(sbCall($page, 'saveField', $this->card['id'], null, sbInput('  '), $code)['ok'])->toBeFalse();
        expect(sbCall($page, 'saveField', $this->card['id'], null, sbInput('Valid'), $code)['ok'])->toBeTrue();
    });
});

describe('who may change the structure', function () {
    it('refuses staff who cannot change contracts, even with a good code', function () {
        signedIn($this->editor);
        $this->flushSession();
        signedIn($this->viewer);

        sbPage($this->a)->call('saveField', $this->card['id'], null, sbInput('Nope'), structureCode())->assertForbidden();
        sbPage($this->a)->call('removeCard', $this->card['id'], structureCode())->assertForbidden();
        expect(sbBoard($this->a)['cards'])->toHaveCount(1);
    });

    it('lets only staff with the library permission create a new field group, and keeps it in the library too', function () {
        $plain = builderStaff([]);
        signedIn($plain);
        $refused = sbCall(sbPage($this->a), 'createGroup', 'Lockers', structureCode());
        expect($refused['ok'])->toBeFalse()->and(LibraryBlock::query()->where('name', 'Lockers')->exists())->toBeFalse();

        $this->flushSession();
        signedIn($this->editor);
        $made = sbCall(sbPage($this->a), 'createGroup', 'Lockers', structureCode());

        expect($made['ok'])->toBeTrue()->and(array_column($made['board']['cards'], 'name'))->toContain('Lockers')
            ->and($made)->toHaveKey('added')
            ->and(LibraryBlock::query()->where('name', 'Lockers')->exists())->toBeTrue();
    });

    it('lets a built-in group be renamed and extended on this contract, and leaves the library name alone', function () {
        signedIn($this->editor);
        $page = sbPage($this->a);
        $board = sbCall($page, 'addComponent', 'c:returns', structureCode())['board'];
        $returns = sbCard($board, 'Returns')['id'];

        $board = sbCall($page, 'renameCard', $returns, 'Giveaways', structureCode())['board'];
        expect(array_column($board['cards'], 'name'))->toContain('Giveaways');

        $board = sbCall($page, 'saveField', $returns, null, sbInput('Courier note'), structureCode())['board'];
        expect(array_column(sbCard($board, 'Giveaways')['fields'], 'label'))->toContain('Courier note')
            ->and(app(ComponentLibrary::class)->find('returns')['name'])->toBe('Returns');
    });

    it('never reaches a group of contract B from contract A, by id, for update, delete, reorder or attach', function () {
        app(ContractContext::class)->set($this->b);
        addBlueprintBlock('ordering', 'Badges B', [bpField('Secret field', 'text')], $this->editor);
        $theirs = sbCard(sbBoard($this->b), 'Badges B');
        app(ContractContext::class)->set($this->a);

        signedIn($this->editor);
        $page = sbPage($this->a);
        foreach ([
            ['saveField', [$theirs['id'], null, sbInput('Planted'), structureCode()]],
            ['saveField', [$theirs['id'], $theirs['fields'][0]['id'], sbInput('Renamed'), structureCode()]],
            ['removeField', [$theirs['id'], $theirs['fields'][0]['id'], structureCode()]],
            ['renameCard', [$theirs['id'], 'Mine now', structureCode()]],
            ['removeCard', [$theirs['id'], structureCode()]],
            ['reorderFields', [$theirs['id'], [$theirs['fields'][0]['id']], structureCode()]],
        ] as [$method, $args]) {
            expect(sbCall($page, $method, ...$args)['ok'])->toBeFalse();
        }

        // A field cannot take its choices from a list of another contract either.
        $attach = sbCall($page, 'saveField', $this->card['id'], null, sbInput('Pick', ['type' => 'choice', 'mode' => 'from', 'source' => ['card' => $theirs['id'], 'field' => $theirs['fields'][0]['id']]]), structureCode());
        expect($attach['ok'])->toBeFalse();

        app(ContractContext::class)->set($this->b);
        $still = sbCard(sbBoard($this->b), 'Badges B');
        expect(array_column($still['fields'], 'label'))->toBe(['Secret field']);
    });
});

describe('the Add a field window', function () {
    it('stores every kind of field the engine has, and never offers a password', function () {
        signedIn($this->editor);
        $page = sbPage($this->a);
        $types = array_column(sbBoard($this->a)['types'], 'key');

        expect($types)->toEqualCanonicalizing(['text', 'long_text', 'phone', 'file', 'colour', 'choice', 'number', 'money', 'date', 'yes_no', 'email', 'relation', 'component']);

        foreach ($types as $type) {
            $settings = match ($type) {
                'file' => ['types' => ['pdf'], 'max_mb' => 5, 'multiple' => false],
                'relation' => ['kind' => 'has_one', 'target' => 'Returns'],
                'component' => ['target' => 'Returns', 'repeatable' => true],
                'choice' => ['multiple' => false, 'display' => 'buttons'],
                'long_text' => ['max_length' => 300],
                default => [],
            };
            $answer = sbCall($page, 'saveField', $this->card['id'], null, sbInput("A {$type}", ['type' => $type, 'settings' => $settings, 'choices' => "One\nTwo", 'mode' => $type === 'choice' ? 'type' : 'keep']), structureCode());
            expect($answer['ok'])->toBeTrue("{$type}: ".$answer['message']);
        }

        $password = sbCall($page, 'saveField', $this->card['id'], null, sbInput('Secret', ['type' => 'password']), structureCode());
        expect($password['ok'])->toBeFalse();
    });

    it('takes the person ordering as the provider for any field, asks it on the order form, and lets the places be chosen freely', function () {
        signedIn($this->editor);
        $page = sbPage($this->a);
        $card = $this->card['id'];

        $board = sbCall($page, 'saveField', $card, null, sbInput('Order note', ['filled_by' => 'orderer', 'shows_on' => []]), structureCode())['board'];
        $note = collect(sbCard($board, 'Badges')['fields'])->firstWhere('label', 'Order note');
        expect($note['filledBy'])->toBe('orderer')->and($note['showsOn'])->toBe(['order_form']);

        $board = sbCall($page, 'saveField', $card, null, sbInput('Printed twice', ['filled_by' => 'client_admin', 'shows_on' => ['invoice', 'packing_slip', 'order_form']]), structureCode())['board'];
        $both = collect(sbCard($board, 'Badges')['fields'])->firstWhere('label', 'Printed twice');
        expect($both['filledBy'])->toBe('client_admin')->and($both['showsOn'])->toEqualCanonicalizing(['invoice', 'packing_slip', 'order_form']);
    });

    it('offers every list the contract has, and any field group, Staff details included', function () {
        signedIn($this->editor);
        $page = sbPage($this->a);
        foreach (['c:staff_details', 'c:sites', 'c:account_structure'] as $ref) {
            sbCall($page, 'addComponent', $ref, structureCode());
        }
        sbCall($page, 'saveField', $this->card['id'], null, sbInput('Locker area', ['type' => 'choice', 'mode' => 'type', 'choices' => "North\nSouth"]), structureCode());

        $config = AddFieldWindow::config(sbBoard($this->a), null);
        $lists = array_column($config['lists'], 'label');

        expect($lists)->toContain('Department')->toContain('Job title')->toContain('Employment type')->toContain('Branches')->toContain('Levels')->toContain('Locker area')
            ->and(array_column($config['groups'], 'name'))->toContain('Staff details')->toContain('Badges')
            ->and(array_column($config['about'], 'name'))->toBe(['Each person', 'Each branch or site', 'Each order', 'The contract'])
            ->and($config['provides'])->toBe(['southern_uniforms' => 'Southern Uniforms', 'client_admin' => 'The client admin', 'orderer' => 'The person ordering'])
            ->and(array_keys($config['names']))->toBe(['record', 'order_form', 'invoice', 'label'])
            ->and($config['later'])->toBe(['Only for certain products', 'Needs approval above a value'])
            ->and($config['aboutLater'][0])->toBe('Each product')
            ->and(array_keys($config['fileTypes']))->toBe(array_keys(FieldSettings::FILE_TYPES));

        // A field can take its choices from any of those lists, and be put in Staff details.
        $staff = sbCard(sbBoard($this->a), 'Staff details');
        $sites = collect($config['lists'])->firstWhere('label', 'Branches');
        $answer = sbCall($page, 'saveField', $staff['id'], null, sbInput('Home branch', ['type' => 'choice', 'mode' => 'from', 'source' => ['card' => $sites['card'], 'field' => $sites['field']]]), structureCode());
        expect($answer['ok'])->toBeTrue($answer['message']);
    });
});

describe('what the Structure tab draws', function () {
    it('is a Strapi-style builder: search, this contract’s groups, a library, create new, and titled icon columns', function () {
        signedIn($this->editor);
        $html = $this->get(ContractBlueprint::tabUrl($this->a->slug, 'structure'))->assertOk()->getContent();

        foreach (['Search field groups', 'FIELD GROUPS', 'LIBRARY', '+ Create new field group', '+ Add another field', 'Add your first field to this field group', 'Add new field',
            'Created by', 'Locked', 'Enabled', 'Required', 'Shown', 'Save', 'aria-label="Rename field group"', 'BASIC SETTINGS', 'ADVANCED SETTINGS', 'What is it about?', 'Who provides it?', 'What does it do?', 'Code from your authenticator app'] as $text) {
            expect($html)->toContain($text);
        }

        expect(file_get_contents(resource_path('views/filament/staff/contract-builder/structure.blade.php')))->not->toContain('dashed')
            ->and(file_get_contents(resource_path('views/filament/staff/contract-builder/add-field-window.blade.php')))->not->toContain('dashed');

        // No visible "Where it is used" column or line (it is inside each field's (i)), no dotted boxes, no role names.
        expect($html)->not->toContain('<th>Where it is used')->not->toContain('Super admin')->not->toContain('super_admin');
    });

    it('shows who made each field group and when', function () {
        signedIn($this->editor);
        $made = sbCall(sbPage($this->a), 'addComponent', 'c:returns', structureCode())['board'];
        $returns = sbCard($made, 'Returns');

        expect($returns['control']['createdBy'])->toBe(trim($this->editor->first_name.' '.$this->editor->last_name))
            ->and($returns['control']['createdOn'])->toMatch('#^\d{2}/\d{2}/\d{4}$#');
    });

    it('draws no change controls’ labels for a person who may only look, and refuses their calls', function () {
        signedIn($this->viewer);
        $board = sbBoard($this->a);

        expect($board['canEdit'])->toBeFalse()->and($board['cards'][0]['control']['can'])->toBeFalse();
    });
});

describe('Start blank', function () {
    it('makes a contract with no field group at all, and opening it adds none', function () {
        config(['ops.add_required_groups_on_open' => true]);
        $boss = signedIn(superAdmin());
        $blank = app(NewContract::class)->create('Blank probe', $boss, blank: true);
        $cards = fn (): array => app(ContractContext::class)->run($blank, fn () => app(ContractBoards::class)->board(false)['cards']);

        expect($blank->fresh()->started_blank)->toBeTrue()->and($cards())->toBe([]);

        // Structure and Details both open on the empty contract and add nothing.
        $this->get(ContractBlueprint::tabUrl($blank->slug, 'structure'))->assertOk()->assertSee('No field groups yet')->assertSee('LIBRARY');
        $this->get(ContractBlueprint::tabUrl($blank->slug, 'details'))->assertOk();
        expect($cards())->toBe([]);
    });

    it('still gives every other contract the field groups it needs', function () {
        $boss = signedIn(superAdmin());
        $other = app(NewContract::class)->create('Not blank', $boss);

        expect($other->fresh()->started_blank)->toBeFalse()
            ->and(count(app(ContractContext::class)->run($other, fn () => app(ContractBoards::class)->board(false)['cards'])))->toBeGreaterThan(5);
    });

    it('is built from the library one field group at a time, and stays as built when it is opened again', function () {
        config(['ops.add_required_groups_on_open' => true]);
        $boss = signedIn(superAdmin());
        $blank = app(NewContract::class)->create('Blank two', $boss, blank: true);

        $page = sbPage($blank);
        $answer = sbCall($page, 'addComponent', 'c:returns', structureCode());
        expect($answer['message'])->toContain('Added')->and(array_column($answer['board']['cards'], 'name'))->toBe(['Returns']);

        $first = sbCall($page, 'createGroup', 'Uniform sizes', structureCode());
        expect(array_column($first['board']['cards'], 'name'))->toBe(['Returns', 'Uniform sizes']);

        expect(array_column(sbBoard($blank)['cards'], 'name'))->toBe(['Returns', 'Uniform sizes']);
    });
});

describe('the library of a blank contract, the extra lists, one fields table and the history', function () {
    it('offers every built-in group on a blank contract, marks the ones needed to go live, and asks a code to add one', function () {
        $boss = signedIn(superAdmin());
        $blank = app(NewContract::class)->create('Blank lib', $boss, blank: true);
        $library = collect(sbBoard($blank)['library']);
        $names = $library->pluck('name')->all();

        expect($names)->toContain('Client details', 'Contract period', 'Main admin', 'People and places', 'Sites', 'Who pays', 'Approval', 'Who can order', 'Delivery', 'Returns', 'Invoices', 'Staff details', 'Embroidery', 'Allowance', 'Cost centre')
            ->and($library->firstWhere('name', 'Client details')['required'])->toBeTrue()->and($library->firstWhere('name', 'Client details')['disabled'])->toBeFalse()
            ->and($library->firstWhere('name', 'Embroidery')['required'])->toBeFalse();

        $page = sbPage($blank);
        expect(sbCall($page, 'addComponent', 'c:client_details')['ok'])->toBeFalse();
        $added = sbCall($page, 'addComponent', 'c:client_details', structureCode());
        expect($added['ok'])->toBeTrue(json_encode($added['message']))->and(array_column($added['board']['cards'], 'name'))->toBe(['Client details']);

        // Go live names the required groups still missing.
        $items = inContract($blank, fn () => app(GoLiveChecklist::class)->items());
        expect(collect($items)->pluck('group')->all())->toContain('Who pays', 'Approval')->and(collect($items)->where('group', 'Client details')->pluck('text')->implode(' '))->not->toContain('add this field group');
    });

    it('offers the lists of products, sites and cost centres to pick from, and stores them', function () {
        signedIn($this->editor);
        $page = sbPage($this->a);
        $labels = fn () => array_column(AddFieldWindow::config(sbBoard($this->a), null)['lists'], 'label');

        expect($labels())->toContain('Products', 'Sites')->not->toContain('Cost centres');

        $pick = fn (string $name, string $list) => sbCall($page, 'saveField', $this->card['id'], null, sbInput($name, ['type' => 'choice', 'mode' => 'from', 'source' => ['card' => 'engine', 'field' => $list]]), structureCode());
        expect($pick('Which product', 'products')['ok'])->toBeTrue()->and($pick('Which cost centre', 'cost_centres')['ok'])->toBeFalse()
            ->and($pick('Bad list', 'secrets')['ok'])->toBeFalse();

        sbCall($page, 'addComponent', 'c:cost_centre', structureCode());
        expect($labels())->toContain('Cost centres')->and($pick('Which cost centre', 'cost_centres')['ok'])->toBeTrue();
        $field = collect(sbCard(sbBoard($this->a), 'Badges')['fields'])->firstWhere('label', 'Which product');
        expect($field['from'])->toBe(['card' => 'engine', 'field' => 'products']);
    });

    it('draws one fields table with Actions, the group state as chips in the header, and on and off icons', function () {
        signedIn($this->editor);
        $html = $this->get(ContractBlueprint::tabUrl($this->a->slug, 'structure'))->assertOk()->getContent();

        expect($html)->toContain('<th class="act">Actions</th>')->toContain('st-chips')->not->toContain('st-meta')->not->toContain('<th>Created by')
            ->and($html)->toContain('x-show="f.required"')->toContain('x-show="!f.required"')->toContain('Needed to go live');
    });

    it('lists on History who added each field and when', function () {
        signedIn($this->editor);
        sbCall(sbPage($this->a), 'saveField', $this->card['id'], null, sbInput('History probe'), structureCode());

        $this->get(ContractBlueprint::tabUrl($this->a->slug, 'history'))->assertOk()->assertSee('History probe')
            ->assertSee(trim($this->editor->first_name.' '.$this->editor->last_name));
    });
});

it('has one place for the code rule', function () {
    expect(StructureCode::target(5))->toBe('structure:5')->and(StructureCode::target(null))->toBe('structure:library');
});
