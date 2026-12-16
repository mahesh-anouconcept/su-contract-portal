<?php

use App\ContractEngine\CheckoutFields;
use App\ContractEngine\Components\ComponentCatalogue;
use App\ContractEngine\Components\DerivedCards;
use App\ContractEngine\ContractParts;
use App\ContractEngine\ContractPublisher;
use App\ContractEngine\ContractRulesRefused;
use App\ContractEngine\ContractSnapshot;
use App\Enums\AllowanceMode;
use App\Enums\ContractPartName;
use App\Enums\ContractStatus;
use App\Models\AllowanceRule;
use App\Models\Contract;
use App\Models\ContractCanvasLayout;
use App\Models\ContractPart;
use App\Models\ContractVersion;
use App\Support\ContractContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->a = Contract::factory()->create(['name' => 'Alpha', 'status' => ContractStatus::Draft]);
    $this->b = Contract::factory()->create(['name' => 'Bravo', 'status' => ContractStatus::Draft]);
    app(ContractContext::class)->set($this->a);
    $this->by = staffWith(['ViewAny:Contract', 'Update:Contract', 'Publish:Contract', 'RollBack:Contract', 'ViewAny:ContractVersion']);
    $this->engine = fn (string $part, string $type): array => collect(ContractPart::query()->where('part', $part)->sole()->blocks)->firstWhere('type', $type)['data'];
    $this->publish = function (): ContractVersion {
        ensurePublishable();

        return asStaff($this->by, fn () => app(ContractPublisher::class)->publish(now('Australia/Sydney')->toDateString(), AllowanceMode::NextReset, $this->by, app(ContractParts::class)->stateToken()));
    };
});

describe('the catalogue', function () {
    it('maps every ready-made component to its engine block and built-in fields', function () {
        expect(array_keys(ComponentCatalogue::all()))->toBe(['client_details', 'contract_period', 'main_admin', 'account_structure', 'staff_details', 'sites', 'allowance', 'who_pays', 'approval', 'who_can_order', 'delivery', 'returns', 'invoices', 'embroidery', 'cost_centre'])
            ->and(ComponentCatalogue::find('staff_details')['block'])->toBe('staff_details')
            ->and(ComponentCatalogue::find('sites')['block'])->toBe('branches')
            ->and(array_keys(ComponentCatalogue::engineFields('allowance')))->toBe(['items_per_year', 'money_per_year'])
            ->and(ComponentCatalogue::engineFields('allowance')['money_per_year']['reserved'])->toBeTrue()
            ->and(ComponentCatalogue::find('cost_centre')['block'])->toBeNull()
            ->and(ComponentCatalogue::forBlockType('invoice_schedule'))->toBe('invoices')
            ->and(ComponentCatalogue::forBlockType('decoration'))->toBeNull();
    });

    it('does not let Embroidery be placed, and never stores the reserved Money field', function () {
        expect(fn () => ComponentCatalogue::card('embroidery'))->toThrow(InvalidArgumentException::class)
            ->and(ComponentCatalogue::placeableKeys())->not->toContain('embroidery');

        $fields = ComponentCatalogue::card('allowance')['data']['fields'];
        expect(array_column($fields, 'label'))->toBe(['Items per year'])
            ->and($fields[0]['engine'])->toBe('items_per_year');

        // A card that names it is stored as an ordinary card: the server drops the component.
        $saved = saveBlueprintPart('products_prices', [[...bpBlock('Embroidery'), 'data' => [...bpBlock('Embroidery')['data'], 'component' => 'embroidery']]], $this->by);
        expect($saved->blocks[0]['data'])->not->toHaveKey('component');
    });

    it('gives each engine block defaults that pass its own rules, except Invoices which needs a real recipient', function () {
        foreach (array_keys(ComponentCatalogue::all()) as $key) {
            $engine = ComponentCatalogue::engineBlock($key);

            if ($engine === null) {
                expect(in_array($key, ['client_details', 'main_admin', 'invoices', 'embroidery', 'cost_centre'], true))->toBeTrue();

                continue;
            }

            $definition = ComponentCatalogue::find($key);
            $part = $definition['part']->value;
            $stored = ContractPart::query()->where('part', $part)->first()?->blocks ?? [];
            $saved = saveBlueprintPart($part, [...$stored, $engine], $this->by);
            expect(collect($saved->blocks)->pluck('type')->all())->toContain($definition['block']);
        }
    });

    it('places every ready-made card, and its engine block, through the real save', function (string $component) {
        $card = addComponent($component, $this->by);

        expect($card['data']['component'])->toBe($component)
            ->and(array_column($card['data']['fields'], 'engine'))->toBe(array_values(array_filter(array_map(fn (array $field): ?string => ($field['reserved'] ?? false) ? null : $field['key'], ComponentCatalogue::find($component)['fields']))));
    })->with(array_values(array_diff(ComponentCatalogue::placeableKeys(), ['invoices', 'client_details', 'main_admin'])));

    it('places Client details and Main admin once the contract holds their engine blocks (they have no safe default)', function (string $component) {
        completeContract($this->by);
        $card = addComponent($component, $this->by);

        expect($card['data']['component'])->toBe($component)
            ->and(array_column($card['data']['fields'], 'engine'))->toBe(array_column(ComponentCatalogue::find($component)['fields'], 'key'));
    })->with(['client_details', 'main_admin']);

    it('binds the four one-component-set components to the existing engine blocks', function () {
        expect(ComponentCatalogue::find('client_details')['block'])->toBe('client_details')
            ->and(ComponentCatalogue::find('contract_period')['block'])->toBe('contract_dates')
            ->and(ComponentCatalogue::find('main_admin')['block'])->toBe('access_ceiling')
            ->and(ComponentCatalogue::find('account_structure')['block'])->toBe('structure_limits')
            ->and(ComponentCatalogue::find('client_details')['part'])->toBe(ContractPartName::BasicInfo)
            ->and(ComponentCatalogue::find('main_admin')['part'])->toBe(ContractPartName::ClientAccess)
            ->and(ComponentCatalogue::find('account_structure')['part'])->toBe(ContractPartName::PeopleAccounts)
            ->and(ComponentCatalogue::stageOf('main_admin'))->toBe('admin');
    });
});

describe('one card per component', function () {
    it('refuses a second card for the same engine block on save, saveMany and publish', function () {
        completeContract($this->by);
        $first = addComponent('staff_details', $this->by);
        $second = ComponentCatalogue::card('staff_details');
        $stored = ContractPart::query()->where('part', 'people_accounts')->sole()->blocks;

        expect(fn () => saveBlueprintPart('people_accounts', [...$stored, $second], $this->by))->toThrow(ContractRulesRefused::class, 'only one “Staff details” card')
            ->and(fn () => saveManyParts(['people_accounts' => [...$stored, [...$second, 'ref' => 'tmp:1']]], [], $this->by))->toThrow(ContractRulesRefused::class, 'only one “Staff details” card')
            ->and(ContractPart::query()->where('part', 'people_accounts')->sole()->blocks)->toHaveCount(count($stored));

        // A duplicate that got in below the builder (a manual edit) cannot publish.
        $dup = [...$first, 'key' => '01JDUPLICATE000000000000000'];
        DB::table('contract_parts')->where('part', 'people_accounts')->update(['blocks' => json_encode([...$stored, $dup])]);

        expect(fn () => ($this->publish)())->toThrow(ContractRulesRefused::class, 'only one “Staff details” card');
    });

    it('lets components with no engine block repeat', function () {
        addComponent('cost_centre', $this->by);
        $stored = ContractPart::query()->where('part', 'ordering')->sole()->blocks;

        expect(saveBlueprintPart('ordering', [...$stored, ComponentCatalogue::card('cost_centre')], $this->by)->blocks)->toHaveCount(2);
    });
});

describe('rollback and the catalogue', function () {
    it('never refuses a frozen snapshot because the catalogue changed later', function () {
        completeContract($this->by);
        $staff = addComponent('staff_details', $this->by);
        addComponent('allowance', $this->by);
        $v1 = ($this->publish)();
        expect(collect($v1->snapshot['parts']['people_accounts'])->where('type', 'blueprint_block'))->toHaveCount(1);

        $catalogue = new ReflectionProperty(ComponentCatalogue::class, 'all');
        $original = ComponentCatalogue::all();
        $changed = $original;
        $changed['staff_details']['fields'][] = ['key' => 'new_field', 'label' => 'New field', 'type' => 'text'];
        unset($changed['allowance']);
        $catalogue->setValue(null, $changed);

        try {
            $v2 = asStaff($this->by, fn () => app(ContractPublisher::class)->rollBack($v1, now('Australia/Sydney')->toDateString(), $this->by));
        } finally {
            $catalogue->setValue(null, $original);
        }

        expect($v2->snapshot['parts'])->toEqual($v1->snapshot['parts'])->and($staff['key'])->not->toBeNull();
    });
});

describe('what the browser may not set', function () {
    beforeEach(function () {
        $this->staff = addComponent('staff_details', $this->by);
    });

    it('ignores a forged engine on a custom field, and on a new field of a ready-made card', function () {
        $custom = addBlueprintBlock('ordering', 'Custom', [bpField('Code', 'text', ['engine' => 'items_per_year'])], $this->by);

        $card = $this->staff;
        $card['data']['fields'][] = bpField('Extra', 'text', ['engine' => 'department']);
        $saved = saveBlueprintPart('people_accounts', [...ContractPart::query()->where('part', 'people_accounts')->sole()->blocks, ...[]], $this->by);
        $stored = collect($saved->blocks)->firstWhere('key', $card['key']);
        $stored['data']['fields'][] = bpField('Extra', 'text', ['engine' => 'department']);
        $saved = saveBlueprintPart('people_accounts', collect($saved->blocks)->map(fn (array $block): array => $block['key'] === $card['key'] ? $stored : $block)->all(), $this->by);

        expect($custom['data']['fields'][0])->not->toHaveKey('engine')
            ->and(collect($saved->blocks)->firstWhere('key', $card['key'])['data']['fields'][3])->not->toHaveKey('engine')->and(collect($saved->blocks)->firstWhere('key', $card['key'])['data']['fields'][3]['own'])->toBeTrue();
    });

    it('keeps the stored component and engine keys, whatever the browser sends', function () {
        $stored = storedCard('people_accounts', $this->staff['key']);
        $forged = $stored;
        $forged['data']['component'] = 'allowance';
        $forged['data']['fields'][0]['engine'] = 'job_title';
        $forged['data']['fields'][1]['engine'] = null;
        unset($forged['data']['fields'][2]['engine']);

        $after = collect(saveBlueprintPart('people_accounts', collect(ContractPart::query()->where('part', 'people_accounts')->sole()->blocks)->map(fn (array $block): array => $block['key'] === $stored['key'] ? $forged : $block)->all(), $this->by)->blocks)->firstWhere('key', $stored['key']);

        expect($after['data']['component'])->toBe('staff_details')
            ->and(array_column($after['data']['fields'], 'engine'))->toBe(['department', 'job_title', 'employment_type']);
    });

    it('refuses a new card that claims a component but lacks its built-in fields', function () {
        $stored = ContractPart::query()->where('part', 'ordering')->get()->flatMap->blocks->all();
        $forged = bpBlock('Allowance');
        $forged['data']['component'] = 'allowance';

        expect(fn () => saveBlueprintPart('ordering', [...$stored, ComponentCatalogue::engineBlock('allowance'), $forged], $this->by))->toThrow(ContractRulesRefused::class, 'built in, so it can’t be removed');
    });

    it('refuses a built-in field that is removed or retyped, and a card whose engine block has gone', function () {
        $stored = storedCard('people_accounts', $this->staff['key']);
        $all = fn (array $card): array => collect(ContractPart::query()->where('part', 'people_accounts')->sole()->blocks)->map(fn (array $block): array => $block['key'] === $card['key'] ? $card : $block)->all();

        $removed = $stored;
        array_shift($removed['data']['fields']);
        expect(fn () => saveBlueprintPart('people_accounts', $all($removed), $this->by))->toThrow(ContractRulesRefused::class, '“Staff details › Department” is built in');

        $retyped = $stored;
        $retyped['data']['fields'][0]['type'] = 'text';
        expect(fn () => saveBlueprintPart('people_accounts', $all($retyped), $this->by))->toThrow(ContractRulesRefused::class, 'is built in');

        $withoutEngine = array_values(array_filter(ContractPart::query()->where('part', 'people_accounts')->sole()->blocks, fn (array $block): bool => $block['type'] !== 'staff_details'));
        expect(fn () => saveBlueprintPart('people_accounts', $withoutEngine, $this->by))->toThrow(ContractRulesRefused::class, '“Staff details” has lost its settings. Undo, or remove the card.');
    });

    it('stops the old builder removing the engine block a card is bound to', function () {
        $blocks = array_values(array_filter(ContractPart::query()->where('part', 'people_accounts')->sole()->blocks, fn (array $block): bool => $block['type'] !== 'staff_details' && $block['type'] !== 'blueprint_block'));

        expect(fn () => saveBuilderPart('people_accounts', $blocks, $this->by))->toThrow(ContractRulesRefused::class, 'has lost its settings')
            ->and(collect(ContractPart::query()->where('part', 'people_accounts')->sole()->blocks)->pluck('type')->all())->toContain('staff_details');
    });

    it('lets the card go while the engine block stays (one way, card to block)', function () {
        $without = array_values(array_filter(ContractPart::query()->where('part', 'people_accounts')->sole()->blocks, fn (array $block): bool => $block['type'] !== 'blueprint_block'));

        expect(collect(saveBlueprintPart('people_accounts', $without, $this->by)->blocks)->pluck('type')->all())->toBe(['staff_details']);
    });
});

describe('engine sync: choices live in the engine block', function () {
    beforeEach(function () {
        $this->staff = addComponent('staff_details', $this->by);
        $this->setChoices = function (string $label, mixed $choices): array {
            $blocks = ContractPart::query()->where('part', 'people_accounts')->sole()->blocks;
            $blocks = array_map(function (array $block) use ($label, $choices): array {
                if ($block['type'] === 'blueprint_block') {
                    foreach ($block['data']['fields'] as $row => $field) {
                        if ($field['label'] === $label) {
                            $block['data']['fields'][$row]['choices'] = $choices;
                        }
                    }
                }

                return $block;
            }, $blocks);

            return saveBlueprintPart('people_accounts', $blocks, $this->by)->blocks;
        };
    });

    it('writes the Staff details block through its own rules, and keeps no choices on the card', function () {
        $blocks = ($this->setChoices)('Employment type', ['Full time', 'Casual']);

        expect(($this->engine)('people_accounts', 'staff_details')['employment_types'])->toBe(['Full time', 'Casual'])
            ->and(collect($blocks)->firstWhere('type', 'blueprint_block')['data']['fields'][2]['choices'])->toBe([]);
    });

    it('clears a list on an explicit null, and leaves it alone on an empty list', function () {
        ($this->setChoices)('Department', ['Kitchen']);
        ($this->setChoices)('Department', []);
        expect(($this->engine)('people_accounts', 'staff_details')['departments'])->toBe(['Kitchen']);

        ($this->setChoices)('Department', null);
        expect(($this->engine)('people_accounts', 'staff_details')['departments'])->toBe([]);
    });

    it('refuses choices the engine block does not allow: over 50, over 60 characters, duplicates', function (array $choices) {
        expect(fn () => ($this->setChoices)('Job title', $choices))->toThrow(ValidationException::class)
            ->and(($this->engine)('people_accounts', 'staff_details')['job_titles'])->toBe([]);
    })->with([
        'over 50' => [array_map(fn (int $n): string => "T{$n}", range(1, 51))],
        'over 60 characters' => [[str_repeat('x', 61)]],
        'duplicates' => [['Chef', 'chef']],
    ]);

    it('syncs Returns reasons the same way', function () {
        $card = addComponent('returns', $this->by);
        $blocks = array_map(function (array $block): array {
            if ($block['type'] === 'blueprint_block') {
                $block['data']['fields'][1]['choices'] = ['Wrong size', 'Changed my mind'];
            }

            return $block;
        }, ContractPart::query()->where('part', 'returns')->sole()->blocks);
        saveBlueprintPart('returns', $blocks, $this->by);

        expect(($this->engine)('returns', 'returns')['reasons'])->toBe(['Wrong size', 'Changed my mind'])->and($card['data']['component'])->toBe('returns');
    });

    it('never lets built-in fields reach checkout, while an own field does, and a stored card freezes', function () {
        $stored = storedCard('people_accounts', $this->staff['key']);
        $stored['data']['fields'][] = bpField('Badge number');
        $blocks = collect(ContractPart::query()->where('part', 'people_accounts')->sole()->blocks)->map(fn (array $block): array => $block['key'] === $stored['key'] ? $stored : $block)->all();
        ($this->setChoices)('Department', ['Kitchen']);
        saveBlueprintPart('people_accounts', collect(ContractPart::query()->where('part', 'people_accounts')->sole()->blocks)->map(fn (array $block): array => $block['key'] === $stored['key'] ? [...$block, 'data' => [...$block['data'], 'fields' => [...$block['data']['fields'], bpField('Badge number')]]] : $block)->all(), $this->by);
        completeContract($this->by, ['people_accounts' => collect(ContractPart::query()->where('part', 'people_accounts')->sole()->blocks)->map(fn (array $block): array => ['type' => $block['type'], 'key' => $block['key'], 'data' => $block['data']])->all()]);

        $version = ($this->publish)();
        $card = collect($version->snapshot['parts']['people_accounts'])->firstWhere('type', 'blueprint_block');

        expect(array_column($card['data']['fields'], 'engine'))->toBe(['department', 'job_title', 'employment_type'])
            ->and($card['data']['fields'][3]['own'])->toBeTrue()
            ->and(array_column(ContractSnapshot::customFields($version->snapshot), 'label'))->toBe(['Badge number'])
            ->and(array_column(CheckoutFields::forOrderer($version), 'label'))->toBe(['Badge number']);
    });

    it('lets a pick list take the choices of a built-in list in checkout', function () {
        ($this->setChoices)('Department', ['Kitchen', 'Bar']);
        $staff = storedCard('people_accounts', $this->staff['key']);
        addBlueprintBlock('ordering', 'Shift', [bpFrom('Team', $staff['key'], cardField($staff, 'Department')['key'])], $this->by);

        $parts = ContractPart::query()->get()->mapWithKeys(fn (ContractPart $part): array => [$part->part->value => $part->blocks])->all();
        $fields = ContractSnapshot::customFields(['parts' => $parts]);

        expect(array_column($fields, 'label'))->toBe(['Team'])->and($fields[0]['choices'])->toBe(['Kitchen', 'Bar']);
    });
});

describe('what an engine field may vary by', function () {
    beforeEach(function () {
        $this->staff = addComponent('staff_details', $this->by);
        $this->sites = addComponent('sites', $this->by);
        $this->allowance = addComponent('allowance', $this->by);
        $this->vary = function (array $answer, ?string $component = null): array {
            $card = storedCard('ordering', $this->allowance['key']);
            $card['data']['fields'][0]['vary_by'] = $answer;
            $blocks = collect(ContractPart::query()->where('part', 'ordering')->sole()->blocks)->map(fn (array $block): array => $block['key'] === $card['key'] ? $card : $block)->all();

            return saveBlueprintPart('ordering', $blocks, $this->by)->blocks;
        };
    });

    it('allows Allowance to differ for each Department, Job title, Employment type or Site', function (string $card, string $field) {
        $staff = storedCard('people_accounts', $this->staff['key']);
        $target = $card === 'staff' ? $staff : storedCard('people_accounts', $this->sites['key']);
        $blocks = ($this->vary)(['block' => $target['key'], 'field' => cardField($target, $field)['key']]);

        expect(collect($blocks)->firstWhere('type', 'blueprint_block')['data']['fields'][0]['vary_by']['block'])->toBe($target['key']);
    })->with([['staff', 'Department'], ['staff', 'Job title'], ['staff', 'Employment type'], ['sites', 'Site name']]);

    it('refuses any other pick list for Allowance, and names the four', function () {
        $other = addBlueprintBlock('delivery', 'Region', [bpList('Region name')], $this->by);

        expect(fn () => ($this->vary)(['block' => $other['key'], 'field' => $other['data']['fields'][0]['key']]))->toThrow(ContractRulesRefused::class, 'Allowance can be different for each Department, Employment type, Job title or Site only.');
    });

    it('refuses a target that is not a pick list or a built-in list: Sites › Address', function () {
        $sites = storedCard('people_accounts', $this->sites['key']);

        expect(fn () => ($this->vary)(['block' => $sites['key'], 'field' => cardField($sites, 'Address')['key']]))->toThrow(ContractRulesRefused::class, 'only from a pick list or a list like Sites');
    });

    it('allows set_in only on the Allowance engine field, and no other built-in field may vary', function () {
        $blocks = ($this->vary)(['set_in' => 'allowance_setup']);
        expect(collect($blocks)->firstWhere('type', 'blueprint_block')['data']['fields'][0]['vary_by'])->toBe(['set_in' => 'allowance_setup']);

        expect(fn () => saveBlueprintPart('delivery', [bpBlock('Anything', [bpField('Amount', 'number', ['vary_by' => ['set_in' => 'allowance_setup']])])], $this->by))->toThrow(ContractRulesRefused::class, 'can’t be set in Allowance set-up');

        $returns = addComponent('returns', $this->by);
        $staff = storedCard('people_accounts', $this->staff['key']);
        $card = storedCard('returns', $returns['key']);
        $card['data']['fields'][0]['vary_by'] = ['block' => $staff['key'], 'field' => cardField($staff, 'Department')['key']];

        expect(fn () => saveBlueprintPart('returns', collect(ContractPart::query()->where('part', 'returns')->sole()->blocks)->map(fn (array $block): array => $block['key'] === $card['key'] ? $card : $block)->all(), $this->by))->toThrow(ContractRulesRefused::class, 'because it is built in');
    });

    it('lets Staff details point at Sites › Site name with from, and refuses the circle back', function () {
        $sites = storedCard('people_accounts', $this->sites['key']);
        $staff = storedCard('people_accounts', $this->staff['key']);
        $staff['data']['fields'][] = bpFrom('Site', $sites['key'], cardField($sites, 'Site name')['key']);
        $blocks = fn (array $card) => collect(ContractPart::query()->where('part', 'people_accounts')->sole()->blocks)->map(fn (array $block): array => $block['key'] === $card['key'] ? $card : $block)->all();

        expect(saveBlueprintPart('people_accounts', $blocks($staff), $this->by)->blocks)->toHaveCount(4);

        $sites = storedCard('people_accounts', $this->sites['key']);
        $sites['data']['fields'][] = bpFrom('Department again', $staff['key'], cardField($staff, 'Department')['key']);

        expect(fn () => saveBlueprintPart('people_accounts', $blocks($sites), $this->by))->toThrow(ContractRulesRefused::class, 'in a circle');
    });

    it('refuses removing Employment type while the allowance uses it, naming the user', function () {
        $staff = storedCard('people_accounts', $this->staff['key']);
        ($this->vary)(['block' => $staff['key'], 'field' => cardField($staff, 'Employment type')['key']]);

        $without = array_values(array_filter(ContractPart::query()->where('part', 'people_accounts')->sole()->blocks, fn (array $block): bool => $block['key'] !== $staff['key']));

        expect(fn () => saveBlueprintPart('people_accounts', $without, $this->by))->toThrow(ContractRulesRefused::class, '“Employment type” is used by “Allowance › Items per year”. Change that answer first.');
    });
});

describe('cards for existing contracts', function () {
    beforeEach(function () {
        completeContract($this->by);
        $this->parts = fn (): array => ContractPart::query()->get()->mapWithKeys(fn (ContractPart $part): array => [$part->part->value => $part->blocks])->all();
        $this->derive = fn (): array => app(DerivedCards::class)->for(($this->parts)());
    });

    it('derives a card for each engine block that has none, and writes nothing', function () {
        $audits = DB::table('audits')->count();
        $parts = ($this->parts)();

        $derived = ($this->derive)();
        $components = collect($derived['blocks'])->flatten(1)->pluck('data.component')->all();

        expect($components)->toEqualCanonicalizing(['client_details', 'contract_period', 'main_admin', 'staff_details', 'sites', 'who_can_order', 'approval', 'who_pays', 'delivery', 'returns', 'invoices'])
            ->and(DB::table('audits')->count())->toBe($audits)->and(($this->parts)())->toEqual($parts)
            ->and(ContractCanvasLayout::query()->count())->toBe(0)
            ->and(array_keys($derived['layout']))->toHaveCount(11)
            ->and(collect($derived['blocks'])->flatten(1)->every(fn (array $card): bool => str_starts_with($card['ref'], 'tmp:')))->toBeTrue();
    });

    it('stores the derived cards on the first change, with their positions, in one save', function () {
        $derived = ($this->derive)();
        $changes = [];

        foreach ($derived['blocks'] as $part => $cards) {
            $changes[$part] = [...($this->parts)()[$part], ...$cards];
        }

        saveManyParts($changes, $derived['layout'], $this->by);
        $cards = collect(($this->parts)())->flatten(1)->where('type', 'blueprint_block');

        expect($cards)->toHaveCount(11)->and(ContractCanvasLayout::query()->sole()->cards)->toHaveCount(11)
            ->and(json_encode(($this->parts)()))->not->toContain('tmp:')
            ->and(app(DerivedCards::class)->for(($this->parts)())['blocks'])->toBe([]);
    });

    it('derives a Staff details card with no choices as a pick list with none', function () {
        $derived = ($this->derive)();
        $card = collect($derived['blocks']['people_accounts'])->firstWhere('data.component', 'staff_details');

        expect(array_column($card['data']['fields'], 'type'))->toBe(['choice', 'choice', 'choice'])
            ->and(array_column($card['data']['fields'], 'choices'))->toBe([[], [], []]);
    });

    it('publishes and rolls back a contract with engine blocks and no cards', function () {
        $v1 = ($this->publish)();

        expect(collect($v1->snapshot['parts'])->flatten(1)->where('type', 'blueprint_block')->count())->toBe(0);

        $v2 = ($this->publish)();
        $v3 = asStaff($this->by, fn () => app(ContractPublisher::class)->rollBack($v1, now('Australia/Sydney')->toDateString(), $this->by));

        expect($v2->number)->toBe(2)->and($v3->snapshot['parts'])->toEqual($v1->snapshot['parts'])
            ->and(app(DerivedCards::class)->for($v3->snapshot['parts'])['blocks'])->not->toBe([]);
    });

    it('copies the allowance dimension from the live rules into the derived Allowance card', function (array $rules, mixed $expected) {
        saveBuilderPart('ordering', [...builderBlocks()['ordering'], ['type' => 'allowance', 'data' => ['period_months' => 12, 'reset_basis' => 'anniversary', 'fixed_reset_date' => null, 'cover_days' => 60]]], $this->by);
        allowanceGroup('Uniform', [], $rules);

        $derived = ($this->derive)();
        $card = collect($derived['blocks']['ordering'])->firstWhere('data.component', 'allowance');
        $answer = $card['data']['fields'][0]['vary_by'] ?? null;

        if (is_string($expected)) {
            $target = collect($derived['blocks'])->flatten(1)->firstWhere('data.component', $expected[0] === 's' && $expected === 'sites' ? 'sites' : 'staff_details');
            expect($answer['block'])->toBe($target['ref']);
        } else {
            expect($answer)->toBe($expected);
        }
    })->with([
        'no dimension is the same for everyone' => [[['kind' => 'replacement', 'quantity' => 3]], null],
        'one dimension (employment type)' => [[['kind' => 'replacement', 'quantity' => 3, 'employment_type' => 'Casual'], ['kind' => 'starter', 'quantity' => 5, 'employment_type' => 'Full time']], 'staff_details'],
        'two dimensions' => [[['kind' => 'replacement', 'quantity' => 3, 'employment_type' => 'Casual', 'department' => 'Kitchen']], ['set_in' => 'allowance_setup']],
    ]);

    it('points a one-dimension answer at the stored Staff details card when that card is already stored', function () {
        $staff = addComponent('staff_details', $this->by);
        saveBuilderPart('ordering', [...builderBlocks()['ordering'], ['type' => 'allowance', 'data' => ['period_months' => 12, 'reset_basis' => 'anniversary', 'fixed_reset_date' => null, 'cover_days' => 60]]], $this->by);
        allowanceGroup('Uniform', [], [['kind' => 'replacement', 'quantity' => 3, 'department' => 'Kitchen']]);

        $card = collect(($this->derive)()['blocks']['ordering'])->firstWhere('data.component', 'allowance');

        expect($card['data']['fields'][0]['vary_by'])->toBe(['block' => $staff['key'], 'field' => cardField($staff, 'Department')['key']]);
    });

    it('falls back to "set in Allowance set-up" when the dimension’s card has no engine block', function () {
        $blocks = array_values(array_filter(builderBlocks()['people_accounts'], fn (array $block): bool => $block['type'] !== 'staff_details'));
        saveBuilderPart('people_accounts', $blocks, $this->by);
        saveBuilderPart('ordering', [...builderBlocks()['ordering'], ['type' => 'allowance', 'data' => ['period_months' => 12, 'reset_basis' => 'anniversary', 'fixed_reset_date' => null, 'cover_days' => 60]]], $this->by);
        allowanceGroup('Uniform', [], [['kind' => 'replacement', 'quantity' => 3, 'department' => 'Kitchen']]);

        $card = collect(($this->derive)()['blocks']['ordering'])->firstWhere('data.component', 'allowance');

        expect($card['data']['fields'][0]['vary_by'])->toBe(['set_in' => 'allowance_setup']);
    });
});

describe('allowance drift', function () {
    beforeEach(function () {
        completeContract($this->by);
        $this->staff = addComponent('staff_details', $this->by);
        $staffBlocks = collect(ContractPart::query()->where('part', 'people_accounts')->sole()->blocks)->map(function (array $block): array {
            if ($block['type'] === 'staff_details') {
                $block['data']['employment_types'] = ['Full time', 'Casual'];
                $block['data']['departments'] = ['Kitchen'];
            }

            return $block;
        })->all();
        saveBlueprintPart('people_accounts', $staffBlocks, $this->by);
        saveBuilderPart('ordering', [...builderBlocks()['ordering'], ['type' => 'allowance', 'data' => ['period_months' => 12, 'reset_basis' => 'anniversary', 'fixed_reset_date' => null, 'cover_days' => 60]]], $this->by);
        $this->allowance = addComponent('allowance', $this->by);
        $this->setAnswer = function (?array $answer): void {
            $card = storedCard('ordering', $this->allowance['key']);
            unset($card['data']['fields'][0]['vary_by']);

            if ($answer !== null) {
                $card['data']['fields'][0]['vary_by'] = $answer;
            }

            saveBlueprintPart('ordering', collect(ContractPart::query()->where('part', 'ordering')->sole()->blocks)->map(fn (array $block): array => $block['key'] === $card['key'] ? $card : $block)->all(), $this->by);
        };
        $this->byType = fn (string $label): array => ['block' => storedCard('people_accounts', $this->staff['key'])['key'], 'field' => cardField(storedCard('people_accounts', $this->staff['key']), $label)['key']];
        $this->drift = fn (): array => app(ContractPublisher::class)->drift();
    });

    it('refuses "same for everyone" when a rule sets a dimension, and passes when none does', function () {
        ($this->setAnswer)(null);
        allowanceGroup('Uniform', [], [['kind' => 'replacement', 'quantity' => 3]]);
        expect(($this->drift)())->toBe([]);
        expect(($this->publish)()->number)->toBe(1);

        allowanceGroup('Boots', [], [['kind' => 'replacement', 'quantity' => 2, 'employment_type' => 'Casual']]);
        expect(($this->drift)())->toBe(['Allowance is the same for everyone, but Allowance set-up has amounts for each employment type. Change one of them.'])
            ->and(fn () => ($this->publish)())->toThrow(ContractRulesRefused::class, 'Allowance is the same for everyone, but Allowance set-up has amounts for each employment type')
            ->and(ContractVersion::query()->count())->toBe(1);
    });

    it('refuses "different for each employment type" when a rule sets another dimension or a value outside the list', function (array $rule, string $message) {
        ($this->setAnswer)(($this->byType)('Employment type'));
        allowanceGroup('Uniform', [], [$rule]);

        expect(($this->drift)())->toHaveCount(1)->and(($this->drift)()[0])->toContain($message)
            ->and(fn () => ($this->publish)())->toThrow(ContractRulesRefused::class, $message);
    })->with([
        'a department rule' => [['kind' => 'replacement', 'quantity' => 2, 'department' => 'Kitchen'], 'is different for each employment type, but Allowance set-up has amounts for each department'],
        'a value outside the list' => [['kind' => 'replacement', 'quantity' => 2, 'employment_type' => 'Contractor'], 'employment type “Contractor”, which isn’t one of the choices'],
    ]);

    it('passes matching rules, a choice with no rule, and a value in another case', function () {
        ($this->setAnswer)(($this->byType)('Employment type'));
        allowanceGroup('Uniform', [], [['kind' => 'replacement', 'quantity' => 5, 'employment_type' => 'full time']]);

        expect(($this->drift)())->toBe([])->and(($this->publish)()->number)->toBe(1);
    });

    it('does not refuse existing rule values when the Staff details list is empty, and runs only the other-dimension check', function () {
        $blocks = collect(ContractPart::query()->where('part', 'people_accounts')->sole()->blocks)->map(function (array $block): array {
            if ($block['type'] === 'staff_details') {
                $block['data']['employment_types'] = [];
            }

            return $block;
        })->all();
        saveBlueprintPart('people_accounts', $blocks, $this->by);
        ($this->setAnswer)(($this->byType)('Employment type'));
        allowanceGroup('Uniform', [], [['kind' => 'replacement', 'quantity' => 5, 'employment_type' => 'Anything']]);

        expect(($this->drift)())->toBe([]);
    });

    it('runs only the value check for "set in Allowance set-up"', function () {
        ($this->setAnswer)(['set_in' => 'allowance_setup']);
        allowanceGroup('Uniform', [], [['kind' => 'replacement', 'quantity' => 3, 'employment_type' => 'Casual', 'department' => 'Kitchen']]);
        expect(($this->drift)())->toBe([]);

        allowanceGroup('Boots', [], [['kind' => 'replacement', 'quantity' => 3, 'department' => 'Bar']]);
        expect(($this->drift)()[0])->toContain('department “Bar”');
    });

    it('does no drift check without a stored Allowance card, so existing contracts publish as today', function () {
        $without = array_values(array_filter(ContractPart::query()->where('part', 'ordering')->sole()->blocks, fn (array $block): bool => $block['key'] !== $this->allowance['key']));
        saveBlueprintPart('ordering', $without, $this->by);
        allowanceGroup('Uniform', [], [['kind' => 'replacement', 'quantity' => 3, 'employment_type' => 'Whatever', 'department' => 'Anywhere']]);

        expect(($this->drift)())->toBe([])->and(($this->publish)()->number)->toBe(1);
    });

    it('does not check drift on rollback: rules are live data, not part of a snapshot', function () {
        ($this->setAnswer)(null);
        $v1 = ($this->publish)();
        allowanceGroup('Boots', [], [['kind' => 'replacement', 'quantity' => 2, 'employment_type' => 'Casual']]);

        expect(asStaff($this->by, fn () => app(ContractPublisher::class)->rollBack($v1, now('Australia/Sydney')->toDateString(), $this->by))->number)->toBe(2);
    });

    it('leaves saveRules() as it is: a draft answer never blocks live allowance balances', function () {
        ($this->setAnswer)(null);
        $group = allowanceGroup('Uniform', [], [['kind' => 'replacement', 'quantity' => 3]]);

        // A rule that the card does not match saves fine; only publishing is refused.
        $rule = new AllowanceRule;
        $rule->forceFill(['allowance_group_id' => $group->id, 'kind' => 'starter', 'quantity' => 1, 'employment_type' => 'Casual'])->save();

        expect(AllowanceRule::query()->count())->toBe(2)->and(($this->drift)())->not->toBe([]);
    });
});

describe('two clients', function () {
    it('keeps the layout, the cards and the drift check inside the contract', function () {
        app(ContractContext::class)->run($this->b, function () {
            $staff = builderStaff();
            addComponent('staff_details', $staff);
            allowanceGroup('B group', [], [['kind' => 'replacement', 'quantity' => 3, 'department' => 'Secret']]);
        });

        expect(ContractPart::query()->count())->toBe(0)->and(AllowanceRule::query()->count())->toBe(0)
            ->and(app(ContractPublisher::class)->drift())->toBe([])
            ->and(app(DerivedCards::class)->for([])['blocks'])->toBe([]);
    });
});
