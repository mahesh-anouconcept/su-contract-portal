<?php

use App\ContractEngine\Blocks\BlockRegistry;
use App\ContractEngine\BlueprintConnections;
use App\ContractEngine\CheckoutFields;
use App\ContractEngine\ContractParts;
use App\ContractEngine\ContractPublisher;
use App\ContractEngine\ContractRulesRefused;
use App\ContractEngine\ContractSnapshot;
use App\Enums\AllowanceMode;
use App\Enums\ContractPartName;
use App\Enums\ContractStatus;
use App\Filament\Staff\Pages\ContractBuilder;
use App\Filament\Staff\Pages\ContractSetup;
use App\Models\Contract;
use App\Models\ContractPart;
use App\Models\ContractVersion;
use App\Support\ContractContext;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    $this->a = Contract::factory()->create(['name' => 'Alpha', 'status' => ContractStatus::Draft]);
    $this->b = Contract::factory()->create(['name' => 'Bravo', 'status' => ContractStatus::Draft]);
    app(ContractContext::class)->set($this->a);
    $this->by = builderStaff();
});

describe('the block and its fields', function () {
    it('saves a blueprint block in any part, and the server issues keys for the block and each field', function (string $part) {
        $block = addBlueprintBlock($part, 'Cost centre', [bpField('Code'), bpField('Site')], $this->by);

        expect($block['key'])->toHaveLength(26)
            ->and(array_column($block['data']['fields'], 'key'))->each->toHaveLength(26)
            ->and($block['data']['fields'][0]['key'])->not->toBe($block['data']['fields'][1]['key'])
            ->and($block['data']['name'])->toBe('Cost centre');
    })->with(array_column(ContractPartName::cases(), 'value'));

    it('keeps a stored key on a later save and refuses a key the part does not hold', function () {
        $block = addBlueprintBlock('invoices', 'Cost centre', null, $this->by);
        $again = saveBlueprintPart('invoices', [$block], $this->by);

        expect($again->blocks[0]['key'])->toBe($block['key'])
            ->and($again->blocks[0]['data']['fields'][0]['key'])->toBe($block['data']['fields'][0]['key']);

        expect(fn () => saveBlueprintPart('invoices', [$block, bpBlock('Forged', null, '01JZZZZZZZZZZZZZZZZZZZZZZZ')], $this->by))->toThrow(ContractRulesRefused::class, 'doesn’t know');

        $forgedField = $block;
        $forgedField['data']['fields'][0]['key'] = '01JZZZZZZZZZZZZZZZZZZZZZZZ';
        expect(fn () => saveBlueprintPart('invoices', [$forgedField], $this->by))->toThrow(ContractRulesRefused::class, 'doesn’t know');
    });

    it('stores each field type, and money as a number with unit cents', function () {
        $block = addBlueprintBlock('invoices', 'Everything', [
            bpField('Name', 'text'),
            bpField('Level', 'choice', ['choices' => ['A', 'B']]),
            bpField('Count', 'number'),
            bpField('Budget', 'number', ['unit' => 'cents']),
            bpField('Start', 'date'),
            bpField('Approved', 'yes_no'),
            bpField('Plain text', 'text', ['unit' => 'cents', 'choices' => ['x']]),
        ], $this->by);
        $fields = collect($block['data']['fields'])->keyBy('label');

        expect($fields->map->type->all())->toBe(['Name' => 'text', 'Level' => 'choice', 'Count' => 'number', 'Budget' => 'number', 'Start' => 'date', 'Approved' => 'yes_no', 'Plain text' => 'text'])
            ->and($fields['Level']['choices'])->toBe(['A', 'B'])
            ->and($fields['Budget']['unit'])->toBe('cents')
            ->and($fields['Count'])->not->toHaveKey('unit')
            ->and($fields['Plain text'])->not->toHaveKey('unit')
            ->and($fields['Plain text']['choices'])->toBe([]);
    });

    it('refuses a field the rules do not allow', function (array $field) {
        expect(fn () => saveBlueprintPart('invoices', [bpBlock('Bad', [$field])], $this->by))->toThrow(ValidationException::class);
        expect(ContractPart::query()->count())->toBe(0);
    })->with([
        'a label over 60 characters' => [bpField(str_repeat('x', 61))],
        'an empty label' => [bpField('')],
        'an unknown type' => [bpField('Code', 'password')],
        'a unit that is not cents' => [bpField('Code', 'number', ['unit' => 'dollars'])],
        'more than 50 choices' => [bpField('Code', 'choice', ['choices' => ['c1', 'c2', 'c3', 'c4', 'c5', 'c6', 'c7', 'c8', 'c9', 'c10', 'c11', 'c12', 'c13', 'c14', 'c15', 'c16', 'c17', 'c18', 'c19', 'c20', 'c21', 'c22', 'c23', 'c24', 'c25', 'c26', 'c27', 'c28', 'c29', 'c30', 'c31', 'c32', 'c33', 'c34', 'c35', 'c36', 'c37', 'c38', 'c39', 'c40', 'c41', 'c42', 'c43', 'c44', 'c45', 'c46', 'c47', 'c48', 'c49', 'c50', 'c51']])],
        'an answer with a key it should not have' => [bpField('Pick', 'choice', ['from' => ['block' => 'abc', 'field' => 'def', 'x' => 1]])],
        'a from that is not a key' => [bpField('Pick', 'choice', ['from' => ['block' => 'a b', 'field' => 'def']])],
        'a vary_by that mixes a block and set_in' => [bpField('Items', 'number', ['vary_by' => ['block' => 'abc', 'field' => 'def', 'set_in' => 'allowance_setup']])],
        'a set_in that is not allowance_setup' => [bpField('Items', 'number', ['vary_by' => ['set_in' => 'elsewhere']])],
        'a vary_by with a block and no field' => [bpField('Items', 'number', ['vary_by' => ['block' => 'abc']])],
        'a filled-by that does not exist' => [bpField('Code', 'text', ['filled_by' => 'anyone'])],
    ]);

    it('refuses an empty answer or source instead of failing', function () {
        $emptyFrom = bpBlock('Bad', [bpField('Pick', 'choice', ['from' => []])]);
        $emptySource = bpBlock('Bad', null);
        $emptySource['data']['source'] = [];
        $emptyVary = bpBlock('Bad', [bpField('Items', 'number', ['vary_by' => []])]);

        foreach ([$emptyFrom, $emptySource, $emptyVary] as $block) {
            expect(fn () => saveBlueprintPart('invoices', [$block], $this->by))->toThrow(ValidationException::class);
        }
    });

    it('refuses a block with a bad name or icon, and a field missing who fills it in', function () {
        $noName = bpBlock('', null);
        $badIcon = bpBlock('Ok', null);
        $badIcon['data']['icon'] = 'skull';
        $noFilledBy = bpBlock('Ok', [['label' => 'Code', 'type' => 'text', 'required' => false]]);

        expect(fn () => saveBlueprintPart('invoices', [$noName], $this->by))->toThrow(ValidationException::class)
            ->and(fn () => saveBlueprintPart('invoices', [$badIcon], $this->by))->toThrow(ValidationException::class)
            ->and(fn () => saveBlueprintPart('invoices', [$noFilledBy], $this->by))->toThrow(ValidationException::class, 'filled_by');
    });

    it('refuses a name over 60 characters', function () {
        expect(fn () => saveBlueprintPart('invoices', [bpBlock(str_repeat('n', 61))], $this->by))->toThrow(ValidationException::class);
    });

    it('stores script in a label as plain text that Blade escapes', function () {
        $block = addBlueprintBlock('invoices', '<script>alert(1)</script>', [bpField('<b>x</b>')], $this->by);

        expect($block['data']['name'])->toBe('<script>alert(1)</script>')
            ->and(e($block['data']['name']))->toBe('&lt;script&gt;alert(1)&lt;/script&gt;');
    });

    it('counts blueprint fields and custom fields together against the limit of 30, in the registry and the snapshot', function () {
        $custom = ['type' => 'custom_fields', 'data' => ['fields' => array_map(fn (int $n): array => ['label' => "F{$n}", 'type' => 'text', 'filled_by' => 'orderer'], range(1, 20))]];
        $blueprint = fn (int $count): array => bpBlock('Many', array_map(fn (int $n): array => bpField("B{$n}"), range(1, $count)));

        expect(fn () => saveBlueprintPart('invoices', [$custom, $blueprint(11)], $this->by))->toThrow(ContractRulesRefused::class, 'at most 30 of your own fields')
            ->and(saveBlueprintPart('invoices', [$custom, $blueprint(10)], $this->by)->blocks)->toHaveCount(2)
            ->and(fn () => saveBlueprintPart('invoices', [bpBlock('Thirty-one', array_map(fn (int $n): array => bpField("F{$n}"), range(1, 31)))], $this->by))->toThrow(ValidationException::class);

        $fields = fn (int $count): array => array_map(fn (int $n): array => ['label' => "F{$n}", 'type' => 'text', 'filled_by' => 'orderer', 'shows_on' => [], 'required' => false], range(1, $count));
        $snapshot = fn (int $custom, int $own): array => [
            ...contractParts(),
            'invoices' => [
                ['type' => 'custom_fields', 'data' => ['fields' => $fields($custom)]],
                ['type' => 'blueprint_block', 'data' => ['name' => 'Own', 'icon' => 'tag', 'fields' => $fields($own)]],
            ],
        ];

        expect(fn () => ContractSnapshot::make($snapshot(20, 11)))->toThrow(ContractRulesRefused::class, 'at most 30')
            ->and(ContractSnapshot::make($snapshot(20, 10))['parts']['invoices'])->toHaveCount(2);
    });

    it('is registered for every part, and the old picker does not offer it', function (ContractPartName $part) {
        $registry = app(BlockRegistry::class);

        expect($registry->forPart($part))->toHaveKey('blueprint_block')
            ->and($registry->pickerFor($part))->not->toHaveKey('blueprint_block')
            ->and($registry->pickerFor($part))->toHaveKey('custom_fields')
            ->and(array_keys($registry->forPart($part)))->toEqualCanonicalizing([...array_keys($registry->pickerFor($part)), 'blueprint_block']);
    })->with(ContractPartName::cases());

    it('is not complete until it has a field, and every pick list has a choice', function () {
        $part = ContractPartName::Invoices;
        $registry = app(BlockRegistry::class);
        $saved = saveBlueprintPart('invoices', [bpBlock('Empty', [])], $this->by);

        expect($registry->missing($part, $saved->blocks))->toContain('Finish the “Empty” block.');

        $pick = saveBlueprintPart('invoices', [bpBlock('Pick', [bpField('Level', 'choice')])], $this->by);
        expect($registry->missing($part, $pick->blocks))->toContain('Finish the “Pick” block.');

        $ok = saveBlueprintPart('invoices', [bpBlock('Pick', [bpField('Level', 'choice', ['choices' => ['A']])])], $this->by);
        expect($registry->missing($part, $ok->blocks))->toBe(['Add the “Invoice schedule and recipient” block.']);
    });
});

describe('who may save and read', function () {
    it('refuses staff who cannot update contracts, and staff who may only hold the library permission', function (array $permissions) {
        $other = staffWith($permissions);

        expect(fn () => saveBlueprintPart('invoices', [bpBlock()], $other))->toThrow(AuthorizationException::class)
            ->and(ContractPart::query()->count())->toBe(0);
    })->with([
        'view only' => [['ViewAny:Contract']],
        'library only' => [['Manage:BlockLibrary']],
        'publish only' => [['Publish:Contract']],
    ]);

    it('refuses staff with no multi-factor sign-in', function () {
        $noMfa = staffWith(['Update:Contract'], ['app_authentication_secret' => null]);

        expect(fn () => saveBlueprintPart('invoices', [bpBlock()], $noMfa))->toThrow(AuthorizationException::class);
    });

    it('refuses a save to an archived contract', function () {
        $this->a->forceFill(['status' => ContractStatus::Archived])->save();

        expect(fn () => saveBlueprintPart('invoices', [bpBlock()], $this->by))->toThrow(ContractRulesRefused::class, 'archived');
    });

    it('refuses a stale token', function () {
        $first = app(ContractParts::class)->token(ContractPartName::Invoices);
        saveBlueprintPart('invoices', [bpBlock()], $this->by);

        expect(fn () => saveBlueprintPart('invoices', [bpBlock('Other')], $this->by, $first))->toThrow(ContractRulesRefused::class, 'Someone else changed');
    });
});

describe('two clients', function () {
    it('keeps contract B out of contract A: reading, saving by key, and answers', function () {
        $keys = app(ContractContext::class)->run($this->b, function () {
            $block = addBlueprintBlock('invoices', 'B secret', [bpList('B field')], builderStaff());

            return ['block' => $block['key'], 'field' => $block['data']['fields'][0]['key']];
        });

        expect(ContractPart::query()->count())->toBe(0);

        $partA = addBlueprintBlock('returns', 'A block', null, $this->by);

        // Saving B's block key into A's part is refused: the part does not hold it.
        expect(fn () => saveBlueprintPart('invoices', [bpBlock('Stolen', null, $keys['block'])], $this->by))->toThrow(ContractRulesRefused::class, 'doesn’t know');

        // An answer that points at B's card and field is refused: the target is not in contract A (both answers).
        foreach ([bpFrom('Link', $keys['block'], $keys['field']), bpVary('Amount', $keys['block'], $keys['field'])] as $answer) {
            expect(fn () => saveBlueprintPart('invoices', [bpBlock('Linker', [$answer])], $this->by))->toThrow(ContractRulesRefused::class, 'isn’t in this contract');
        }

        // Contract B is untouched.
        $b = app(ContractContext::class)->run($this->b, fn () => ContractPart::query()->sole()->blocks);
        expect($b)->toHaveCount(1)->and($b[0]['data']['name'])->toBe('B secret')
            ->and(ContractPart::query()->sole()->blocks[0]['key'])->toBe($partA['key']);
    });
});

describe('answers between cards', function () {
    beforeEach(function () {
        $this->target = addBlueprintBlock('invoices', 'Site', [bpList('Name')], $this->by);
        $this->targetField = $this->target['data']['fields'][0]['key'];
    });

    it('stores a valid from and vary_by that point at a pick list in another part, and the server keeps the keys', function () {
        $saved = saveBlueprintPart('returns', [bpBlock('Person', [bpField('Code'), bpFrom('Works at', $this->target['key'], $this->targetField), bpVary('Budget', $this->target['key'], $this->targetField, 'yes_no')])], $this->by);

        expect($saved->blocks[0]['data']['fields'][1]['from'])->toBe(['block' => $this->target['key'], 'field' => $this->targetField])
            ->and($saved->blocks[0]['data']['fields'][1]['choices'])->toBe([])
            ->and($saved->blocks[0]['data']['fields'][2]['vary_by'])->toBe(['block' => $this->target['key'], 'field' => $this->targetField]);
    });

    it('refuses an answer on a type that cannot have it', function (array $field) {
        expect(fn () => saveBlueprintPart('returns', [bpBlock('Person', [$field])], $this->by))->toThrow(ContractRulesRefused::class);
    })->with([
        'from on a number' => [bpField('X', 'number', ['from' => ['block' => 'a', 'field' => 'b']])],
        'vary_by on a pick list' => [bpField('X', 'choice', ['choices' => ['A'], 'vary_by' => ['block' => 'a', 'field' => 'b']])],
        'vary_by on text' => [bpField('X', 'text', ['vary_by' => ['block' => 'a', 'field' => 'b']])],
        'from with choices of its own' => [bpField('X', 'choice', ['choices' => ['A'], 'from' => ['block' => 'a', 'field' => 'b']])],
    ]);

    it('refuses an answer from a card to itself', function () {
        $own = addBlueprintBlock('returns', 'Person', [bpList('Code')], $this->by);
        $stored = $own;
        $stored['data']['fields'][] = bpFrom('Me', $own['key'], $own['data']['fields'][0]['key']);

        expect(fn () => saveBlueprintPart('returns', [$stored], $this->by))->toThrow(ContractRulesRefused::class, 'on its own card');
    });

    it('refuses an answer that points at a card or field that does not exist', function (string $block, string $field) {
        $block = $block === 'real' ? $this->target['key'] : $block;
        $field = $field === 'real' ? $this->targetField : $field;

        expect(fn () => saveBlueprintPart('returns', [bpBlock('Person', [bpFrom('Works at', $block, $field)])], $this->by))->toThrow(ContractRulesRefused::class, 'isn’t in this contract');
    })->with([
        'no such card' => ['01JNOSUCHBLOCK00000000000', 'real'],
        'no such field' => ['real', '01JNOSUCHFIELD00000000000'],
    ]);

    it('refuses a target that is not a pick list or a built-in list', function (string $answer) {
        $text = addBlueprintBlock('delivery', 'Notes', [bpField('Free text')], $this->by);
        $point = $answer === 'from' ? bpFrom('Works at', $text['key'], $text['data']['fields'][0]['key']) : bpVary('Budget', $text['key'], $text['data']['fields'][0]['key']);

        expect(fn () => saveBlueprintPart('returns', [bpBlock('Person', [$point])], $this->by))->toThrow(ContractRulesRefused::class, 'only from a pick list or a list like Sites');
    })->with(['from', 'vary_by']);

    it('refuses a circle of answers', function () {
        $person = saveBlueprintPart('returns', [bpBlock('Person', [bpList('Code'), bpFrom('Works at', $this->target['key'], $this->targetField)])], $this->by)->blocks[0];

        // The site now takes its choices from the person.
        $site = $this->target;
        $site['data']['fields'][] = bpFrom('Staff', $person['key'], $person['data']['fields'][0]['key']);

        expect(fn () => saveBlueprintPart('invoices', [$site], $this->by))->toThrow(ContractRulesRefused::class, 'in a circle')
            ->and(ContractPart::query()->where('part', 'invoices')->sole()->blocks[0]['data']['fields'])->toHaveCount(1);
    });

    it('checks a long chain of diamonds quickly, and finds a circle of three cards', function () {
        // 40 diamonds: each level points at two cards that both point at the next level (2^40 paths).
        $fields = fn (string $key, array $targets): array => array_map(fn (string $target): array => ['key' => "f{$key}{$target}", 'label' => 'Link', 'type' => 'choice', 'required' => false, 'filled_by' => 'orderer', 'shows_on' => [], 'choices' => [], 'from' => ['block' => $target, 'field' => "t{$target}"]], $targets);
        $block = fn (string $key, array $targets): array => ['type' => 'blueprint_block', 'key' => $key, 'data' => ['name' => $key, 'icon' => 'tag', 'fields' => [['key' => "t{$key}", 'label' => 'T', 'type' => 'choice', 'required' => false, 'filled_by' => 'orderer', 'shows_on' => [], 'choices' => ['x']], ...$fields($key, $targets)]]];
        $blocks = [];

        for ($level = 0; $level < 40; $level++) {
            $next = $level + 1;
            $blocks[] = $block("n{$level}", ["l{$next}", "r{$next}"]);
            $blocks[] = $block("l{$level}", ["n{$next}"]);
            $blocks[] = $block("r{$level}", ["n{$next}"]);
        }

        $blocks[] = $block('n40', []);
        $blocks[] = $block('l40', []);
        $blocks[] = $block('r40', []);
        $started = microtime(true);
        BlueprintConnections::check(['invoices' => $blocks]);

        expect(microtime(true) - $started)->toBeLessThan(1.0);

        $ring = [$block('a', ['b']), $block('b', ['c']), $block('c', ['a'])];
        expect(fn () => BlueprintConnections::check(['invoices' => $ring]))->toThrow(ContractRulesRefused::class, 'in a circle');
    });

    it('keeps both changes safe when one save removes a target and another adds an answer that points at it', function () {
        $person = saveBlueprintPart('returns', [bpBlock('Person', [bpField('Code')])], $this->by);
        $returnsToken = app(ContractParts::class)->token(ContractPartName::Returns);
        $invoicesToken = app(ContractParts::class)->token(ContractPartName::Invoices);

        // Save 1 (two tabs open): removes the site. Nothing uses it yet, so it succeeds.
        saveBlueprintPart('invoices', [], $this->by, $invoicesToken);

        // Save 2: adds an answer that points at the site that is now gone. Refused, and the person is unchanged.
        $link = [...$person->blocks[0]];
        $link['data']['fields'][] = bpFrom('Works at', $this->target['key'], $this->targetField);

        expect(fn () => saveBlueprintPart('returns', [$link], $this->by, $returnsToken))->toThrow(ContractRulesRefused::class, 'isn’t in this contract')
            ->and(ContractPart::query()->where('part', 'returns')->sole()->blocks[0]['data']['fields'])->toHaveCount(1)
            ->and(ContractPart::query()->where('part', 'invoices')->sole()->blocks)->toBe([]);
    });

    it('refuses removing a card or field that an answer points at, and names who uses it', function () {
        saveBlueprintPart('returns', [bpBlock('Person', [bpFrom('Works at', $this->target['key'], $this->targetField)])], $this->by);

        $withoutBlock = fn () => saveBlueprintPart('invoices', [], $this->by);
        $withoutField = $this->target;
        $withoutField['data']['fields'] = [bpField('Other')];

        expect($withoutBlock)->toThrow(ContractRulesRefused::class, '“Name” is used by “Person › Works at”. Change that answer first.')
            ->and(fn () => saveBlueprintPart('invoices', [$withoutField], $this->by))->toThrow(ContractRulesRefused::class, 'is used by “Person › Works at”')
            ->and(ContractPart::query()->where('part', 'invoices')->sole()->blocks)->toHaveCount(1);
    });

    it('lets the target go once nothing uses it', function () {
        $person = saveBlueprintPart('returns', [bpBlock('Person', [bpFrom('Works at', $this->target['key'], $this->targetField)])], $this->by);
        saveBlueprintPart('returns', [], $this->by);

        expect(saveBlueprintPart('invoices', [], $this->by)->blocks)->toBe([])
            ->and($person->blocks)->toHaveCount(1);
    });

    it('cannot remove an answer target through the old save path: the stored block is put back', function () {
        saveBlueprintPart('returns', [bpBlock('Person', [bpFrom('Works at', $this->target['key'], $this->targetField)])], $this->by);
        $invoices = collect(builderBlocks()['invoices']);

        // The old path keeps blueprint blocks, so the site stays: nothing is removed...
        expect(saveBuilderPart('invoices', $invoices->all(), $this->by)->blocks)->toHaveCount(2);

        // ...and a payload that leaves the site out cannot drop it either.
        expect(collect(saveBuilderPart('invoices', $invoices->take(1)->all(), $this->by)->blocks)->pluck('type')->all())->toBe(['blueprint_block', 'invoice_schedule']);
    });
});

describe('checkout', function () {
    it('keeps custom fields exactly as before, and adds blueprint fields without unit or answers', function () {
        $custom = ['label' => 'PO number', 'type' => 'text', 'filled_by' => 'orderer', 'shows_on' => ['order_form'], 'required' => true];
        $version = publishSnapshotDirect(['ordering' => [], ...contractParts(), 'invoices' => [
            ['type' => 'custom_fields', 'data' => ['fields' => [$custom]]],
            ['type' => 'blueprint_block', 'key' => 'spend', 'data' => ['name' => 'Spend', 'icon' => 'tag', 'fields' => [
                ['key' => 'level', 'label' => 'Level', 'type' => 'choice', 'filled_by' => 'orderer', 'shows_on' => ['order_form'], 'required' => true, 'choices' => ['A', 'B']],
                ['label' => 'Budget', 'type' => 'number', 'unit' => 'cents', 'filled_by' => 'orderer', 'shows_on' => [], 'required' => false],
                ['label' => 'Note', 'type' => 'text', 'filled_by' => 'southern_uniforms', 'shows_on' => []],
            ]]],
            ['type' => 'blueprint_block', 'data' => ['name' => 'Links', 'icon' => 'tag', 'fields' => [
                ['label' => 'Works at', 'type' => 'choice', 'filled_by' => 'orderer', 'shows_on' => ['order_form'], 'from' => ['block' => 'spend', 'field' => 'level']],
                ['label' => 'Lost', 'type' => 'choice', 'filled_by' => 'orderer', 'shows_on' => ['order_form'], 'from' => ['block' => 'spend', 'field' => 'nothing']],
            ]]],
        ]]);

        $fields = ContractSnapshot::customFields($version->snapshot);

        // "Works at" takes the choices of Spend › Level. "Lost" has no source to take choices from, so it is left out until Fill.
        expect(array_column($fields, 'label'))->toBe(['PO number', 'Level', 'Budget', 'Note', 'Works at'])
            ->and($fields[0])->toBe(['key' => $fields[0]['key'], 'label' => 'PO number', 'type' => 'text', 'filled_by' => 'orderer', 'shows_on' => ['order_form'], 'required' => true, 'choices' => []])
            ->and(array_keys($fields[1]))->toBe(array_keys($fields[0]))
            ->and($fields[1]['choices'])->toBe(['A', 'B'])
            ->and($fields[2]['choices'])->toBe([])
            ->and($fields[4]['choices'])->toBe(['A', 'B'])
            ->and($fields)->each->not->toHaveKeys(['unit', 'from', 'vary_by', 'engine']);

        // The checkout reads only what the orderer fills in.
        expect(array_column(CheckoutFields::forOrderer($version), 'label'))->toBe(['PO number', 'Level', 'Budget', 'Works at'])
            ->and(array_keys(CheckoutFields::rules($version)))->toHaveCount(4);
    });

    it('freezes a blueprint block strictly: unknown settings and bad shapes are refused', function (array $data) {
        $parts = ['invoices' => [['type' => 'blueprint_block', 'data' => $data]]];

        expect(fn () => ContractSnapshot::make($parts))->toThrow(ContractRulesRefused::class);
    })->with([
        'an unknown block key' => [['name' => 'X', 'icon' => 'tag', 'fields' => [], 'extra' => 1]],
        'an unknown icon' => [['name' => 'X', 'icon' => 'skull', 'fields' => []]],
        'a name over 60' => [['name' => 'XXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXX', 'icon' => 'tag', 'fields' => []]],
        'an unknown field key' => [['name' => 'X', 'icon' => 'tag', 'fields' => [['label' => 'L', 'type' => 'text', 'filled_by' => 'orderer', 'shows_on' => [], 'colour' => 'red']]]],
        'an unknown type' => [['name' => 'X', 'icon' => 'tag', 'fields' => [['label' => 'L', 'type' => 'file', 'filled_by' => 'orderer', 'shows_on' => []]]]],
        'a unit on a text field' => [['name' => 'X', 'icon' => 'tag', 'fields' => [['label' => 'L', 'type' => 'text', 'unit' => 'cents', 'filled_by' => 'orderer', 'shows_on' => []]]]],
        'a unit that is not cents' => [['name' => 'X', 'icon' => 'tag', 'fields' => [['label' => 'L', 'type' => 'number', 'unit' => 'dollars', 'filled_by' => 'orderer', 'shows_on' => []]]]],
        'a pick list with no choice' => [['name' => 'X', 'icon' => 'tag', 'fields' => [['label' => 'L', 'type' => 'choice', 'filled_by' => 'orderer', 'shows_on' => []]]]],
        'the old relation type' => [['name' => 'X', 'icon' => 'tag', 'fields' => [['label' => 'L', 'type' => 'relation', 'relation' => ['block' => 'a', 'field' => 'b', 'kind' => 'one']]]]],
        'a from on a number' => [['name' => 'X', 'icon' => 'tag', 'fields' => [['label' => 'L', 'type' => 'number', 'filled_by' => 'orderer', 'shows_on' => [], 'from' => ['block' => 'a', 'field' => 'b']]]]],
        'a vary_by on a pick list' => [['name' => 'X', 'icon' => 'tag', 'fields' => [['label' => 'L', 'type' => 'choice', 'choices' => ['A'], 'filled_by' => 'orderer', 'shows_on' => [], 'vary_by' => ['block' => 'a', 'field' => 'b']]]]],
        'an answer with an unknown key' => [['name' => 'X', 'icon' => 'tag', 'fields' => [['label' => 'L', 'type' => 'choice', 'filled_by' => 'orderer', 'shows_on' => [], 'from' => ['block' => 'a', 'field' => 'b', 'x' => 1]]]]],
        'an answer that names a temporary reference' => [['name' => 'X', 'icon' => 'tag', 'fields' => [['label' => 'L', 'type' => 'choice', 'filled_by' => 'orderer', 'shows_on' => [], 'from' => ['block' => 'tmp:1', 'field' => 'b']]]]],
        'a set_in that is not allowance_setup' => [['name' => 'X', 'icon' => 'tag', 'fields' => [['label' => 'L', 'type' => 'number', 'filled_by' => 'orderer', 'shows_on' => [], 'vary_by' => ['set_in' => 'elsewhere']]]]],
        'an engine field on a card with no component' => [['name' => 'X', 'icon' => 'tag', 'fields' => [['label' => 'L', 'type' => 'text', 'filled_by' => 'orderer', 'shows_on' => [], 'engine' => 'items_per_year']]]],
        'a component that is not in the catalogue' => [['name' => 'X', 'icon' => 'tag', 'component' => 'no_such_component', 'fields' => []]],
        'a bad source' => [['name' => 'X', 'icon' => 'tag', 'source' => ['library_block_id' => 'x', 'version' => 1], 'fields' => []]],
    ]);

    it('keeps every block and field key unique across the snapshot', function () {
        $parts = ['invoices' => [
            ['type' => 'blueprint_block', 'key' => 'same', 'data' => ['name' => 'X', 'icon' => 'tag', 'fields' => []]],
            ['type' => 'blueprint_block', 'key' => 'same', 'data' => ['name' => 'Y', 'icon' => 'tag', 'fields' => []]],
        ]];

        expect(fn () => ContractSnapshot::make($parts))->toThrow(ContractRulesRefused::class, 'its own key');
    });
});

describe('the old save path', function () {
    beforeEach(function () {
        $this->bp = ['type' => 'blueprint_block', 'key' => null, 'data' => bpBlock('Cost centre')['data']];
        $this->custom = ['type' => 'custom_fields', 'data' => ['fields' => [['label' => 'PO', 'type' => 'text', 'filled_by' => 'orderer']]]];
        $this->schedule = ['type' => 'invoice_schedule', 'data' => builderBlocks()['invoices'][0]['data']];
        $stored = saveBlueprintPart('invoices', [$this->custom, $this->bp, $this->schedule], $this->by)->blocks;
        $this->stored = $stored;
        $this->blueprint = $stored[1];
    });

    it('keeps a blueprint block at its stored index when the old page reorders or deletes blocks around it', function () {
        $reordered = saveBuilderPart('invoices', [$this->schedule, $this->custom], $this->by);
        expect(array_column($reordered->blocks, 'type'))->toBe(['invoice_schedule', 'blueprint_block', 'custom_fields']);

        $one = saveBuilderPart('invoices', [$this->schedule], $this->by);
        expect(array_column($one->blocks, 'type'))->toBe(['invoice_schedule', 'blueprint_block']);

        expect($one->blocks[1])->toEqual($this->blueprint);
    });

    it('ignores blueprint blocks in the payload, even edited copies with the stored key', function () {
        $edited = $this->blueprint;
        $edited['data']['name'] = 'Changed';
        $new = bpBlock('Smuggled');

        $saved = saveBuilderPart('invoices', [$this->schedule, $edited, $new], $this->by);

        expect(array_column($saved->blocks, 'type'))->toBe(['invoice_schedule', 'blueprint_block'])
            ->and($saved->blocks[1])->toEqual($this->blueprint);
    });

    it('still checks the stale token before restoring anything', function () {
        $stale = app(ContractParts::class)->token(ContractPartName::Invoices);
        saveBuilderPart('invoices', [$this->schedule], $this->by);

        expect(fn () => saveBuilderPart('invoices', [], $this->by, $stale))->toThrow(ContractRulesRefused::class, 'Someone else changed');
    });

    it('names the blueprint blocks when they make the part full', function () {
        $many = array_fill(0, 20, $this->custom);

        expect(fn () => saveBuilderPart('invoices', $many, $this->by))->toThrow(ContractRulesRefused::class, '“Cost centre”');
    });

    it('names the blueprint blocks when their fields make the part go over 30 fields', function () {
        $fields = array_map(fn (int $n): array => ['label' => "F{$n}", 'type' => 'text', 'filled_by' => 'orderer'], range(1, 30));

        expect(fn () => saveBuilderPart('invoices', [['type' => 'custom_fields', 'data' => ['fields' => $fields]], $this->schedule], $this->by))->toThrow(ContractRulesRefused::class, '“Cost centre”');
    });

    it('is the default: the old page and set-up do not pass the blueprint argument', function () {
        $param = (new ReflectionMethod(ContractParts::class, 'save'))->getParameters()[4];

        expect($param->getName())->toBe('blueprint')->and($param->getDefaultValue())->toBeFalse();
    });

    it('keeps blueprint blocks when the old builder page saves a tab, and never loads them into its form', function () {
        Filament::setCurrentPanel(Filament::getPanel('lunar'));
        signedIn($this->by);

        $page = Livewire::test(ContractBuilder::class, ['contract' => $this->a->slug]);
        $types = array_column((array) $page->get('data.invoices'), 'type');
        expect($types)->toBe(['custom_fields', 'invoice_schedule']);

        $page->call('savePart', 'invoices');
        $after = ContractPart::query()->where('part', 'invoices')->sole()->blocks;

        expect(array_column($after, 'type'))->toBe(['custom_fields', 'blueprint_block', 'invoice_schedule'])
            ->and($after[1])->toEqual($this->blueprint);
    });

    it('keeps blueprint blocks in Basic info when set-up saves the client step', function () {
        Filament::setCurrentPanel(Filament::getPanel('lunar'));
        signedIn($this->by);
        $client = ['type' => 'client_details', 'data' => ['client_name' => 'Alpha Ltd']];
        saveBlueprintPart('basic_info', [$client, bpBlock('Extras'), ['type' => 'contract_dates', 'data' => ['ends_on' => null]]], $this->by);
        $before = ContractPart::query()->where('part', 'basic_info')->sole()->blocks;

        Livewire::withQueryParams(['step' => 'client'])->test(ContractSetup::class, ['contract' => $this->a->slug])
            ->fillForm(['client_name' => 'Alpha Schools Ltd', 'ends_on' => null])->call('saveClient')->assertNotified('Client saved');

        $after = ContractPart::query()->where('part', 'basic_info')->sole()->blocks;
        expect(array_column($after, 'type'))->toBe(['client_details', 'blueprint_block', 'contract_dates'])
            ->and($after[1])->toEqual($before[1])
            ->and($after[0]['data']['client_name'])->toBe('Alpha Schools Ltd');
    });
});

describe('publish and rollback', function () {
    function publishNow(Contract $contract, $by): ContractVersion
    {
        ensurePublishable();

        return asStaff($by, fn () => app(ContractPublisher::class)->publish(now('Australia/Sydney')->toDateString(), AllowanceMode::NextReset, $by, app(ContractParts::class)->stateToken()));
    }

    it('saves, publishes and rolls back a contract that holds a blueprint block', function () {
        $by = staffWith(['ViewAny:Contract', 'Update:Contract', 'Publish:Contract', 'RollBack:Contract', 'ViewAny:ContractVersion']);
        completeContract($by);
        $block = addBlueprintBlock('invoices', 'Cost centre', [bpField('Code', 'text', ['required' => true]), bpField('Level', 'choice', ['choices' => ['A', 'B']])], $by);

        $v1 = publishNow($this->a, $by);
        $frozen = collect($v1->snapshot['parts']['invoices'])->firstWhere('type', 'blueprint_block');
        expect($frozen['key'])->toBe($block['key'])
            ->and($frozen['data']['fields'][0]['key'])->toBe($block['data']['fields'][0]['key'])
            ->and($frozen['data']['name'])->toBe('Cost centre');

        $renamed = $block;
        $renamed['data']['name'] = 'Renamed';
        saveBlueprintPart('invoices', [collect(ContractPart::query()->where('part', 'invoices')->sole()->blocks)->firstWhere('type', 'invoice_schedule'), $renamed], $by);
        $v2 = publishNow($this->a, $by);
        expect(collect($v2->snapshot['parts']['invoices'])->firstWhere('type', 'blueprint_block')['data']['name'])->toBe('Renamed');

        $v3 = asStaff($by, fn () => app(ContractPublisher::class)->rollBack($v1, now('Australia/Sydney')->toDateString(), $by));
        expect(collect($v3->snapshot['parts']['invoices'])->firstWhere('type', 'blueprint_block')['data']['name'])->toBe('Cost centre');
    });

    it('refuses to publish when a stored answer has lost its target', function () {
        $by = staffWith(['ViewAny:Contract', 'Update:Contract', 'Publish:Contract']);
        completeContract($by);
        $target = addBlueprintBlock('ordering', 'Site', [bpList('Name')], $by);
        addBlueprintBlock('invoices', 'Person', [bpFrom('Works at', $target['key'], $target['data']['fields'][0]['key'])], $by);

        // Something below the builder removes the target (a bad import, a manual database edit).
        $ordering = ContractPart::query()->where('part', 'ordering')->sole();
        DB::table('contract_parts')->where('id', $ordering->id)->update(['blocks' => json_encode(array_values(array_filter($ordering->blocks, fn (array $block): bool => $block['type'] !== 'blueprint_block')))]);

        expect(fn () => publishNow($this->a, $by))->toThrow(ContractRulesRefused::class, '“Person › Works at”')
            ->and(ContractVersion::query()->count())->toBe(0);
    });

    it('refuses a rollback to a version whose answer points nowhere', function () {
        $by = staffWith(['ViewAny:Contract', 'Update:Contract', 'Publish:Contract', 'RollBack:Contract']);
        $parts = [...contractParts(), 'invoices' => [['type' => 'blueprint_block', 'key' => 'person', 'data' => ['name' => 'Person', 'icon' => 'tag', 'fields' => [
            ['key' => 'link', 'label' => 'Works at', 'type' => 'choice', 'required' => false, 'filled_by' => 'orderer', 'shows_on' => [], 'choices' => [], 'from' => ['block' => 'nothere', 'field' => 'nofield']],
        ]]]]];
        $stale = publishSnapshotDirect($parts);
        publishSnapshotDirect(contractParts());

        expect(fn () => asStaff($by, fn () => app(ContractPublisher::class)->rollBack($stale, now('Australia/Sydney')->toDateString(), $by)))
            ->toThrow(ContractRulesRefused::class, '“Person › Works at”');
    });
});
