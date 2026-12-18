<?php

use App\ContractEngine\CanvasLayout;
use App\ContractEngine\ContractParts;
use App\ContractEngine\ContractRulesRefused;
use App\Enums\ContractPartName;
use App\Enums\ContractStatus;
use App\Models\Contract;
use App\Models\ContractCanvasLayout;
use App\Models\ContractPart;
use App\Support\ContractContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->a = Contract::factory()->create(['name' => 'Alpha', 'status' => ContractStatus::Draft]);
    $this->b = Contract::factory()->create(['name' => 'Bravo', 'status' => ContractStatus::Draft]);
    app(ContractContext::class)->set($this->a);
    $this->by = builderStaff();
    $this->audits = fn (): int => DB::table('audits')->whereIn('auditable_type', [(new ContractPart)->getMorphClass(), (new ContractCanvasLayout)->getMorphClass()])->count();
    $this->ref = fn (string $ref, array $block): array => [...$block, 'ref' => $ref];
});

describe('saveMany: several parts in one save', function () {
    it('saves several parts and the layout together, and audits each', function () {
        $before = ($this->audits)();
        $saved = saveManyParts([
            'returns' => [($this->ref)('tmp:1', bpBlock('Person', [bpField('Code')]))],
            'invoices' => [($this->ref)('tmp:2', bpBlock('Site', [bpField('Name')]))],
        ], ['tmp:1' => ['x' => 40, 'y' => 40], 'tmp:2' => ['x' => 360, 'y' => 40]], $this->by);

        $person = $saved['returns']->blocks[0];
        $site = $saved['invoices']->blocks[0];

        expect(ContractPart::query()->count())->toBe(2)
            ->and($person['key'])->toHaveLength(26)->and($site['key'])->toHaveLength(26)
            ->and(ContractCanvasLayout::query()->sole()->cards)->toEqualCanonicalizing([$person['key'] => ['x' => 40, 'y' => 40], $site['key'] => ['x' => 360, 'y' => 40]])
            ->and(($this->audits)() - $before)->toBe(3);
    });

    it('turns tmp references in from, vary_by and the layout into the minted keys, and never stores a ref', function () {
        $list = ($this->ref)('tmp:1', bpBlock('Site', [[...bpList('Name'), 'ref' => 'tmp:2']]));
        $person = ($this->ref)('tmp:3', bpBlock('Person', [
            bpFrom('Works at', 'tmp:1', 'tmp:2'),
            bpVary('Budget', 'tmp:1', 'tmp:2', 'yes_no'),
        ]));

        $saved = saveManyParts(['invoices' => [$list], 'returns' => [$person]], ['tmp:1' => ['x' => 1, 'y' => 2], 'tmp:3' => ['x' => 3, 'y' => 4]], $this->by);
        $site = $saved['invoices']->blocks[0];
        $stored = $saved['returns']->blocks[0]['data']['fields'];

        expect($stored[0]['from'])->toBe(['block' => $site['key'], 'field' => $site['data']['fields'][0]['key']])
            ->and($stored[1]['vary_by'])->toBe(['block' => $site['key'], 'field' => $site['data']['fields'][0]['key']])
            ->and(array_keys(ContractCanvasLayout::query()->sole()->cards))->toEqualCanonicalizing([$site['key'], $saved['returns']->blocks[0]['key']])
            ->and(json_encode(ContractPart::query()->get()->map->blocks))->not->toContain('tmp:')->not->toContain('"ref"')
            ->and(json_encode(DB::table('audits')->get()))->not->toContain('tmp:')->not->toContain('\"ref\"');
    });

    it('refuses a reference that is used and never defined, defined twice, or badly written, and changes nothing', function (array $returns, array $invoices, string $message) {
        $before = ($this->audits)();

        expect(fn () => saveManyParts(['returns' => $returns, 'invoices' => $invoices], [], $this->by))->toThrow(ContractRulesRefused::class, $message)
            ->and(ContractPart::query()->count())->toBe(0)->and(ContractCanvasLayout::query()->count())->toBe(0)->and(($this->audits)())->toBe($before);
    })->with([
        'used, never defined' => [[bpBlock('Person', [bpFrom('Works at', 'tmp:9', 'tmp:8')])], [], 'before it is defined'],
        'defined twice in one part' => [[[...bpBlock('A'), 'ref' => 'tmp:1'], [...bpBlock('B'), 'ref' => 'tmp:1']], [], 'its own temporary reference'],
        'defined twice across parts' => [[[...bpBlock('A'), 'ref' => 'tmp:1']], [[...bpBlock('B'), 'ref' => 'tmp:1']], 'its own temporary reference'],
        'no number' => [[[...bpBlock('A'), 'ref' => 'tmp:x']], [], 'from 1 to 500'],
        'number 0' => [[[...bpBlock('A'), 'ref' => 'tmp:0']], [], 'from 1 to 500'],
        'number 501' => [[[...bpBlock('A'), 'ref' => 'tmp:501']], [], 'from 1 to 500'],
        'not a string' => [[[...bpBlock('A'), 'ref' => 7]], [], 'from 1 to 500'],
        'together with a key' => [[[...bpBlock('A', null, '01JZZZZZZZZZZZZZZZZZZZZZZZ'), 'ref' => 'tmp:1']], [], 'can’t come with a key'],
    ]);

    it('refuses a layout entry that names an undefined reference', function () {
        expect(fn () => saveManyParts(['returns' => [bpBlock('A')]], ['tmp:4' => ['x' => 1, 'y' => 1]], $this->by))->toThrow(ContractRulesRefused::class, 'before it is defined')
            ->and(ContractPart::query()->count())->toBe(0);
    });

    it('refuses a tmp reference in the single-part save, in a ref, a key, from or vary_by', function (array $block) {
        expect(fn () => saveBlueprintPart('returns', [$block], $this->by))->toThrow(ContractRulesRefused::class, 'several parts are saved together')
            ->and(ContractPart::query()->count())->toBe(0);
    })->with([
        'a ref on a card' => [[...bpBlock('A'), 'ref' => 'tmp:1']],
        'a tmp key on a card' => [bpBlock('A', null, 'tmp:1')],
        'a ref on a field' => [bpBlock('A', [[...bpField('X'), 'ref' => 'tmp:1']])],
        'a tmp from' => [bpBlock('A', [bpFrom('X', 'tmp:1', 'tmp:2')])],
        'a tmp vary_by' => [bpBlock('A', [bpVary('X', 'tmp:1', 'tmp:2')])],
    ]);

    it('refuses everything when one token among several is stale: no part, layout or audit row changes', function () {
        $first = addBlueprintBlock('returns', 'Person', null, $this->by);
        addBlueprintBlock('invoices', 'Site', null, $this->by);
        $stale = app(ContractParts::class)->token(ContractPartName::Invoices);
        addBlueprintBlock('invoices', 'Someone else added this', null, $this->by);
        $before = ($this->audits)();
        $snapshot = ContractPart::query()->orderBy('part')->get()->map->blocks->all();

        $renamed = $first;
        $renamed['data']['name'] = 'Renamed';

        expect(fn () => saveManyParts(['returns' => [$renamed], 'invoices' => []], [$first['key'] => ['x' => 5, 'y' => 5]], $this->by, ['invoices' => $stale]))
            ->toThrow(ContractRulesRefused::class, 'Someone else changed this. Reload to see their change.')
            ->and(ContractPart::query()->orderBy('part')->get()->map->blocks->all())->toEqual($snapshot)
            ->and(ContractCanvasLayout::query()->count())->toBe(0)
            ->and(($this->audits)())->toBe($before);
    });

    it('is all or nothing: a refusal in the last part rolls back the first, and its audit rows', function () {
        $before = ($this->audits)();

        expect(fn () => saveManyParts([
            'returns' => [bpBlock('Fine')],
            'invoices' => [bpBlock('Bad', [bpField('')])],
        ], [], $this->by))->toThrow(ValidationException::class)
            ->and(ContractPart::query()->count())->toBe(0)->and(($this->audits)())->toBe($before);

        // A refused answer after the parts were written also rolls everything back.
        expect(fn () => saveManyParts(['returns' => [bpBlock('Fine')], 'invoices' => [bpBlock('Bad', [bpFrom('X', 'nothere', 'nofield')])]], [], $this->by))->toThrow(ContractRulesRefused::class, 'isn’t in this contract')
            ->and(ContractPart::query()->count())->toBe(0)->and(($this->audits)())->toBe($before);
    });

    it('re-reads the permission: staff without Update contracts are refused, with and without contract access', function () {
        $viewer = staffWith(['ViewAny:Contract']);
        $limited = limitedStaff(['Update:Contract'], [$this->b]);

        foreach ([$viewer, $limited] as $staff) {
            expect(fn () => saveManyParts(['returns' => [bpBlock('A')]], [], $staff))->toThrow(AuthorizationException::class);
        }

        expect(ContractPart::query()->count())->toBe(0)
            ->and(saveManyParts(['returns' => [bpBlock('A')]], [], $this->by))->toHaveCount(1);
    });

    it('refuses an archived contract, an unknown part and a change with no token', function () {
        expect(fn () => asStaff($this->by, fn () => app(ContractParts::class)->saveMany(['nonsense' => [[], 'x']], [], $this->by)))->toThrow(ContractRulesRefused::class, 'part the portal doesn’t know')
            ->and(fn () => asStaff($this->by, fn () => app(ContractParts::class)->saveMany(['returns' => [[]]], [], $this->by)))->toThrow(ContractRulesRefused::class, 'needs its blocks and the token')
            ->and(fn () => asStaff($this->by, fn () => app(ContractParts::class)->saveMany(['returns' => [1 => 'x']], [], $this->by)))->toThrow(ContractRulesRefused::class, 'needs its blocks and the token');

        $this->a->forceFill(['status' => ContractStatus::Archived])->save();
        expect(fn () => saveManyParts(['returns' => [bpBlock('A')]], [], $this->by))->toThrow(ContractRulesRefused::class, 'archived');
    });

    it('keeps contract B out: B’s keys in the blocks, in from and vary_by, and in the layout are refused', function () {
        $keys = app(ContractContext::class)->run($this->b, function () {
            $block = addBlueprintBlock('invoices', 'B secret', [bpList('B field')], builderStaff());

            return ['block' => $block['key'], 'field' => $block['data']['fields'][0]['key']];
        });
        $bBefore = app(ContractContext::class)->run($this->b, fn () => ContractPart::query()->sole()->blocks);

        // B's card key in A's part: the part does not hold it.
        expect(fn () => saveManyParts(['invoices' => [bpBlock('Stolen', null, $keys['block'])]], [], $this->by))->toThrow(ContractRulesRefused::class, 'doesn’t know');

        // Answers that point at B's card and field.
        foreach ([bpFrom('X', $keys['block'], $keys['field']), bpVary('Y', $keys['block'], $keys['field'])] as $answer) {
            expect(fn () => saveManyParts(['returns' => [bpBlock('Person', [$answer])]], [], $this->by))->toThrow(ContractRulesRefused::class, 'isn’t in this contract');
        }

        // A layout entry for B's card, alone and next to a real card.
        $own = addBlueprintBlock('returns', 'Mine', null, $this->by);
        expect(fn () => saveManyParts(['returns' => [$own]], [$keys['block'] => ['x' => 1, 'y' => 1]], $this->by))->toThrow(ContractRulesRefused::class, 'isn’t in this contract')
            ->and(fn () => asStaff($this->by, fn () => app(CanvasLayout::class)->move([$own['key'] => ['x' => 1, 'y' => 1], $keys['block'] => ['x' => 1, 'y' => 1]], $this->by)))->toThrow(ContractRulesRefused::class);

        expect(ContractCanvasLayout::query()->count())->toBe(0)
            ->and(app(ContractContext::class)->run($this->b, fn () => ContractPart::query()->sole()->blocks))->toEqual($bBefore);
    });

    it('lets save() work exactly as before for one part', function () {
        $block = addBlueprintBlock('invoices', 'Cost centre', null, $this->by);

        expect(ContractPart::query()->sole()->blocks[0]['key'])->toBe($block['key']);
    });
});

describe('the canvas layout', function () {
    beforeEach(function () {
        $this->one = addBlueprintBlock('returns', 'One', null, $this->by);
        $this->two = addBlueprintBlock('invoices', 'Two', null, $this->by);
        $this->layout = app(CanvasLayout::class);
    });

    it('merges moves per card, so two editors who move different cards never overwrite each other', function () {
        asStaff($this->by, fn () => $this->layout->move([$this->one['key'] => ['x' => 10, 'y' => 10]], $this->by));
        asStaff($this->by, fn () => $this->layout->move([$this->two['key'] => ['x' => 20, 'y' => 30]], $this->by));

        expect(ContractCanvasLayout::query()->sole()->cards)->toEqualCanonicalizing([$this->one['key'] => ['x' => 10, 'y' => 10], $this->two['key'] => ['x' => 20, 'y' => 30]]);

        asStaff($this->by, fn () => $this->layout->move([$this->one['key'] => ['x' => 11, 'y' => 12]], $this->by));
        expect(ContractCanvasLayout::query()->sole()->cards[$this->two['key']])->toBe(['x' => 20, 'y' => 30])
            ->and($this->layout->read()[$this->one['key']])->toBe(['x' => 11, 'y' => 12]);
    });

    it('never changes a part’s token: a layout is not contract behaviour', function () {
        $tokens = fn (): array => array_map(fn (ContractPartName $name): string => app(ContractParts::class)->token($name), ContractPartName::cases());
        $before = $tokens();

        asStaff($this->by, fn () => $this->layout->move([$this->one['key'] => ['x' => 1, 'y' => 1]], $this->by));

        expect($tokens())->toBe($before)->and(app(ContractParts::class)->stateToken())->toBe(sha1(implode('|', $before)));
    });

    it('drops the position of a removed card on read, and on the next write', function () {
        asStaff($this->by, fn () => $this->layout->move([$this->one['key'] => ['x' => 1, 'y' => 1], $this->two['key'] => ['x' => 2, 'y' => 2]], $this->by));
        saveBlueprintPart('invoices', [], $this->by);

        expect(array_keys($this->layout->read()))->toBe([$this->one['key']])
            ->and(array_keys(ContractCanvasLayout::query()->sole()->cards))->toHaveCount(2);

        asStaff($this->by, fn () => $this->layout->move([$this->one['key'] => ['x' => 3, 'y' => 3]], $this->by));
        expect(array_keys(ContractCanvasLayout::query()->sole()->cards))->toBe([$this->one['key']]);
    });

    it('refuses coordinates and entries that are out of range, and keeps the stored layout', function (mixed $entry) {
        asStaff($this->by, fn () => $this->layout->move([$this->one['key'] => ['x' => 5, 'y' => 5]], $this->by));

        expect(fn () => asStaff($this->by, fn () => $this->layout->move([$this->one['key'] => $entry], $this->by)))->toThrow(ContractRulesRefused::class)
            ->and(ContractCanvasLayout::query()->sole()->cards)->toBe([$this->one['key'] => ['x' => 5, 'y' => 5]]);
    })->with([
        'negative x' => [['x' => -1, 'y' => 0]],
        'x over 20000' => [['x' => 20001, 'y' => 0]],
        'y over 20000' => [['x' => 0, 'y' => 20001]],
        'a fraction' => [['x' => 1.5, 'y' => 0]],
        'text' => [['x' => 'left', 'y' => 0]],
        'a missing y' => [['x' => 1]],
        'an extra key' => [['x' => 1, 'y' => 1, 'z' => 1]],
        'not an array' => ['1,1'],
    ]);

    it('accepts the edges of the range', function () {
        asStaff($this->by, fn () => $this->layout->move([$this->one['key'] => ['x' => 0, 'y' => 20000]], $this->by));

        expect($this->layout->read()[$this->one['key']])->toBe(['x' => 0, 'y' => 20000]);
    });

    it('refuses an unknown card key instead of dropping it', function () {
        expect(fn () => asStaff($this->by, fn () => $this->layout->move(['01JNOSUCHCARD000000000000' => ['x' => 1, 'y' => 1]], $this->by)))->toThrow(ContractRulesRefused::class, 'isn’t in this contract')
            ->and(ContractCanvasLayout::query()->count())->toBe(0);
    });

    it('refuses more than 200 entries in one write', function () {
        $entries = [];

        for ($n = 0; $n < 201; $n++) {
            $entries["card{$n}"] = ['x' => 1, 'y' => 1];
        }

        expect(fn () => asStaff($this->by, fn () => $this->layout->move($entries, $this->by)))->toThrow(ContractRulesRefused::class, 'at most 200');
    });

    it('needs Update contracts and access to the contract to move a card', function () {
        $viewer = staffWith(['ViewAny:Contract']);
        $limited = limitedStaff(['Update:Contract'], [$this->b]);

        foreach ([$viewer, $limited] as $staff) {
            expect(fn () => asStaff($staff, fn () => $this->layout->move([$this->one['key'] => ['x' => 1, 'y' => 1]], $staff)))->toThrow(AuthorizationException::class);
        }

        expect(ContractCanvasLayout::query()->count())->toBe(0);
    });

    it('keeps one layout row per contract, scoped to the contract, and audited', function () {
        asStaff($this->by, fn () => $this->layout->move([$this->one['key'] => ['x' => 1, 'y' => 1]], $this->by));
        asStaff($this->by, fn () => $this->layout->move([$this->one['key'] => ['x' => 2, 'y' => 2]], $this->by));

        $audits = DB::table('audits')->where('auditable_type', (new ContractCanvasLayout)->getMorphClass())->orderBy('id')->get();

        expect(DB::table('contract_canvas_layouts')->count())->toBe(1)
            ->and($audits->pluck('event')->all())->toBe(['created', 'updated'])
            ->and($audits->pluck('contract_id')->unique()->all())->toBe([$this->a->id])
            ->and(app(ContractContext::class)->run($this->b, fn () => ContractCanvasLayout::query()->count()))->toBe(0)
            ->and((new ContractCanvasLayout)->getFillable())->toBe([]);

        expect(fn () => DB::table('contract_canvas_layouts')->insert(['contract_id' => $this->a->id, 'cards' => '{}', 'created_at' => now(), 'updated_at' => now()]))->toThrow(QueryException::class);
    });

    it('orders a component: one past the highest order, and a default by stage for one with none', function () {
        expect(CanvasLayout::nextOrder([]))->toBe(0)
            ->and(CanvasLayout::nextOrder(['a' => ['x' => 0, 'y' => 0], 'b' => ['x' => 0, 'y' => 7]]))->toBe(8)
            ->and(CanvasLayout::nextOrder(['a' => ['x' => 0, 'y' => CanvasLayout::MAX_COORDINATE]]))->toBe(CanvasLayout::MAX_COORDINATE)
            ->and(CanvasLayout::defaultOrder(2, 1))->toBeGreaterThan(CanvasLayout::defaultOrder(1, 9));
    });
});
