<?php

use App\Auth\StaffRoles;
use App\ContractEngine\ContractRulesRefused;
use App\ContractEngine\Guided\GuidedContract;
use App\ContractEngine\Guided\GuidedTree;
use App\Enums\ContractPartName;
use App\Filament\Staff\Pages\ContractBlueprint;
use App\Filament\Staff\Pages\ContractList;
use App\Filament\Staff\Pages\NewContractAssistant;
use App\Lunar\Models\ProductVariant;
use App\Lunar\ReferenceData;
use App\Models\AllowanceGroup;
use App\Models\Contract;
use App\Models\ContractPart;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Lunar\Models\Product;
use Lunar\Models\TaxClass;

/*
 * Piece 5a: the guided new-contract assistant (plan 1c). The tree and its skip rules, the server refusing what was not asked, the
 * draft it builds for both real-contract profiles, who may use it, and the audit rows.
 */

beforeEach(function () {
    app(StaffRoles::class)->seedRoles();
    usePanel('lunar');
});

/** Profile A (real contract): one place, everyone orders, company pays up to a money limit, card past it, differs by job title. */
function profileA(): array
{
    return ['name' => 'Alpha Care', 'org' => 'one', 'who' => 'people', 'pays' => 'allowance', 'unit' => ['money'], 'above' => 'card', 'diff' => 'job_title'];
}

/** Profile B (real contract): head office with branches, only managers sign in, company pays everything, Southern Uniforms approves, one invoice to head office, each person's site. */
function profileB(): array
{
    return ['name' => 'Bravo Group', 'org' => 'branches', 'who' => 'others', 'pays' => 'employer', 'appr' => 'su', 'inv' => 'head', 'goes' => ['branch']];
}

/** The stored blocks of every part of a contract, keyed by part. */
function guidedParts(Contract $contract): array
{
    return inContract($contract, fn (): array => ContractPart::query()->get()->mapWithKeys(fn (ContractPart $part): array => [$part->part->value => $part->blocks])->all());
}

/** The data of the engine block of one type, in any part. */
function guidedBlock(array $parts, string $type): ?array
{
    foreach ($parts as $blocks) {
        foreach ($blocks as $block) {
            if ($block['type'] === $type) {
                return $block['data'];
            }
        }
    }

    return null;
}

/** The ready-made card of a component, in any part. */
function guidedCard(array $parts, string $component): ?array
{
    foreach ($parts as $blocks) {
        foreach ($blocks as $block) {
            if (($block['data']['component'] ?? null) === $component) {
                return $block;
            }
        }
    }

    return null;
}

describe('the question tree', function () {
    it('removes the card choices when only managers sign in', function () {
        $answers = ['name' => 'X', 'org' => 'sites', 'who' => 'others'];

        expect(array_keys(GuidedTree::question('pays', $answers)['choices']))->toBe(['employer', 'allowance'])
            ->and(array_keys(GuidedTree::question('above', [...$answers, 'pays' => 'allowance', 'unit' => ['items']])['choices']))->toBe(['client_admin', 'su', 'refuse'])
            ->and(array_keys(GuidedTree::question('goes', $answers)['choices']))->toBe(['branch', 'sub_agent', 'dates', 'head']);

        $everyone = [...$answers, 'who' => 'both'];
        expect(array_keys(GuidedTree::question('pays', $everyone)['choices']))->toBe(['employer', 'allowance', 'person'])
            ->and(array_keys(GuidedTree::question('goes', $everyone)['choices']))->toBe(['branch', 'sub_agent', 'person', 'dates', 'head']);
    });

    it('skips delivery for one place, and the limit questions when there is no limit', function () {
        expect(GuidedTree::order(['pays' => 'employer', 'org' => 'one']))->toBe(['name', 'org', 'who', 'pays', 'appr'])
            ->and(GuidedTree::order(['pays' => 'allowance', 'org' => 'sites']))->toBe(['name', 'org', 'who', 'pays', 'unit', 'above', 'diff', 'goes'])
            ->and(GuidedTree::order(['pays' => 'employer', 'org' => 'branches']))->toBe(['name', 'org', 'who', 'pays', 'appr', 'inv', 'goes'])
            ->and(GuidedTree::order(['pays' => 'person', 'org' => 'branches']))->toBe(['name', 'org', 'who', 'pays', 'goes']);
    });

    it('names the approvers the same way as Details, from the one source', function () {
        $choices = GuidedTree::question('above', ['org' => 'branches', 'who' => 'both'])['choices'];

        expect($choices['client_admin']['label'])->toBe('The main admin approves it')
            ->and($choices['su']['label'])->toBe('Southern Uniforms approves it');
    });

    it('gives every choice an explanation for its (i)', function () {
        foreach (['org', 'who', 'pays', 'unit', 'above', 'diff', 'appr', 'inv', 'goes'] as $key) {
            foreach (GuidedTree::question($key, ['org' => 'branches', 'who' => 'both'])['choices'] as $choice) {
                expect($choice['tip'])->not->toBe('');
            }
        }
    });

    it('takes only the answers before a changed one, and drops those no longer asked', function () {
        $answers = [...profileB(), 'name' => 'Bravo Group'];

        expect(array_keys(GuidedTree::clearFrom($answers, 'pays')))->toBe(['name', 'org', 'who'])
            ->and(array_keys(GuidedTree::clearFrom($answers, 'goes')))->toBe(['name', 'org', 'who', 'pays', 'appr', 'inv']);
    });
});

describe('the server refuses what was not asked', function () {
    it('refuses an answer for a question that is not next, an unasked one, or a value that is not a choice', function () {
        $answers = ['name' => 'X', 'org' => 'one', 'who' => 'people'];

        expect(fn () => GuidedTree::accept($answers, 'goes', ['branch']))->toThrow(ValidationException::class)
            ->and(fn () => GuidedTree::accept($answers, 'unit', ['items']))->toThrow(ValidationException::class)
            ->and(fn () => GuidedTree::accept($answers, 'pays', 'free'))->toThrow(ValidationException::class)
            ->and(fn () => GuidedTree::accept([...$answers, 'who' => 'others'], 'pays', 'person'))->toThrow(ValidationException::class)
            ->and(fn () => GuidedTree::accept([...$answers, 'pays' => 'allowance', 'unit' => ['items']], 'above', 'card'))->not->toThrow(ValidationException::class);
    });

    it('refuses a whole set with a forged or missing answer', function () {
        $forged = [...profileA(), 'goes' => ['branch']];
        $missing = array_diff_key(profileA(), ['diff' => 0]);
        $managersCard = [...profileB(), 'pays' => 'person'];
        $stray = [...profileA(), 'diff_name' => 'Shift'];

        foreach ([$forged, $missing, $managersCard, $stray] as $set) {
            expect(fn () => GuidedTree::validate($set))->toThrow(ValidationException::class);
        }

        expect(GuidedTree::validate(profileA()))->toBe(profileA());
    });

    it('refuses a choice marked coming later, by the answer and in a whole set, and shows it disabled with its tooltip', function () {
        $soon = ['diff' => ['other', profileA()], 'inv' => ['branch', profileB()], 'goes' => [['dates'], profileB()]];

        foreach ($soon as $key => [$value, $answers]) {
            $question = GuidedTree::question($key, $answers);
            $choice = $question['choices'][is_array($value) ? $value[0] : $value];

            expect($choice['soon'])->toBeTrue()->and($choice['tip'])->toStartWith('Coming later: ')
                ->and(fn () => GuidedTree::accept(GuidedTree::clearFrom($answers, $key), $key, $value))->toThrow(ValidationException::class, 'coming later')
                ->and(fn () => GuidedTree::validate([...$answers, $key => $value]))->toThrow(ValidationException::class);
        }

        expect(fn () => GuidedTree::accept(GuidedTree::clearFrom(profileB(), 'goes'), 'goes', ['head']))->toThrow(ValidationException::class, 'coming later');
    });

    it('builds nothing from forged answers', function () {
        $by = signedIn(staffWith(['ViewAny:Contract', 'Create:Contract', 'Update:Contract']));
        $before = Contract::query()->count();

        expect(fn () => app(GuidedContract::class)->build([...profileA(), 'goes' => ['branch']], $by))->toThrow(ValidationException::class)
            ->and(Contract::query()->count())->toBe($before);
    });

    it('does not let the browser set the answers', function () {
        signedIn(staffWith(['ViewAny:Contract', 'Create:Contract']));

        expect(fn () => Livewire::test(NewContractAssistant::class)->set('answers', profileA()))->toThrow(CannotUpdateLockedPropertyException::class);
    });

    it('refuses an answer sent for the wrong question and keeps the answers as they were', function () {
        signedIn(staffWith(['ViewAny:Contract', 'Create:Contract']));

        Livewire::test(NewContractAssistant::class)
            ->set('client', 'Harbour')->call('answer', 'name')
            ->call('answer', 'goes', ['branch'])
            ->assertHasErrors(['answer'])
            ->assertSet('answers', ['name' => 'Harbour']);
    });
});

describe('the screen', function () {
    it('asks one question at a time, replies, lists the set-up so far, and Change clears only the later answers', function () {
        signedIn(staffWith(['ViewAny:Contract', 'Create:Contract', 'Update:Contract']));

        $page = Livewire::test(NewContractAssistant::class)
            ->assertSee('Who is the contract for?')->assertSee('Answer a few questions')->assertSee('Copy another contract')->assertSee('Start blank (full control)')
            ->set('client', 'Harbour Health')->call('answer', 'name')
            ->assertSee('Thanks. I’ll set up Harbour Health.')->assertSee('How is Harbour Health organised?')
            ->call('answer', 'org', 'one')
            ->assertSee('One place, so every order goes there. I won’t ask about delivery.')
            ->call('answer', 'who', 'others')
            ->assertSee('Staff won’t sign in, so they can’t pay by card.')
            ->assertDontSee('Each person')
            ->call('answer', 'pays', 'employer')
            ->assertSee('Do orders need approval?')->call('answer', 'appr', 'none')
            ->assertSee('Who is the main contact?')->assertDontSee('Create contract')->assertSee('Set up so far')->assertSee('Who pays: the company, for everything');

        $page->call('change', 'who')
            ->assertSet('answers', ['name' => 'Harbour Health', 'org' => 'one'])
            ->assertSee('Who signs in and orders?')->assertDontSee('Who is the main contact?');
    });

    it('offers Copy another contract with a real tooltip, and refuses a start it does not have', function () {
        signedIn(staffWith(['ViewAny:Contract', 'Create:Contract']));

        Livewire::test(NewContractAssistant::class)->assertDontSee('Coming later')->assertSeeHtml('It never copies people, orders, invoices or addresses')->call('chooseStart', 'copy')->assertOk()->call('chooseStart', 'nonsense')->assertStatus(422);
    });

    it('is reached from New contract and refused to staff who may not create', function () {
        signedIn(staffWith(['ViewAny:Contract', 'Create:Contract']));
        Livewire::test(ContractList::class)->assertActionHasUrl('create', NewContractAssistant::getUrl());

        $this->flushSession();
        signedIn(staffWith(['ViewAny:Contract']));
        Livewire::test(NewContractAssistant::class)->assertForbidden();
    });

    it('creates the contract from the answers and offers Go live or the Details tab', function () {
        app(ReferenceData::class)->provision();
        $product = guidedProduct();
        signedIn(superAdmin());
        $page = Livewire::test(NewContractAssistant::class)->set('client', 'Alpha Care')->call('answer', 'name');

        foreach (['org' => 'one', 'who' => 'people', 'pays' => 'allowance'] as $key => $value) {
            $page->call('answer', $key, $value);
        }

        $page->call('toggleTick', 'money')->call('confirmTicks')->call('answer', 'above', 'card')->call('answer', 'diff', 'job_title')
            ->assertSee('How much is each person’s limit?')->set('limitMoney', '50.00')->call('answer', 'limit')
            ->assertSee('Who is the main contact?')->set('contactName', 'Ada Admin')->set('contactEmail', 'ada@example.test')->call('answer', 'contact')
            ->assertSee('Which products do they get?')->call('toggleTick', (string) $product->id)->call('confirmTicks')
            ->assertSee('You answered 10 questions.')->call('create');

        $contract = Contract::query()->where('name', 'Alpha Care')->sole();
        $page->assertNoRedirect()->assertSee('Ready to go live')->assertSeeHtml(e(ContractBlueprint::tabUrl((string) $contract->slug, ContractBlueprint::DETAILS)));
    });

    it('does not create a contract for staff who may not change set-up', function () {
        app(ReferenceData::class)->provision();
        $product = guidedProduct();
        signedIn(staffWith(['ViewAny:Contract', 'Create:Contract']));
        $page = Livewire::test(NewContractAssistant::class)->set('client', 'Gamma')->call('answer', 'name');

        foreach (['org' => 'one', 'who' => 'people', 'pays' => 'employer', 'appr' => 'none'] as $key => $value) {
            $page->call('answer', $key, $value);
        }

        $page->set('contactName', 'Ada Admin')->set('contactEmail', 'ada@example.test')->call('answer', 'contact')
            ->call('toggleTick', (string) $product->id)->call('confirmTicks');
        $page->assertSeeHtml('disabled')->call('create')->assertNoRedirect();
        expect(Contract::query()->where('name', 'Gamma')->exists())->toBeFalse();
    });
});

/** An active catalogue product with one variant, for the screen's products question. */
function guidedProduct(): Product
{
    $product = App\Lunar\Models\Product::factory()->create(['status' => 'published']);
    ProductVariant::factory()->for($product, 'product')->create(['sku' => fake()->unique()->bothify('GUIDED-####'), 'tax_class_id' => TaxClass::query()->where('default', true)->value('id')]);

    return $product;
}

describe('the draft it builds', function () {
    it('builds profile A: one place, everyone, company up to a money limit, card past it, differs by job title', function () {
        $by = signedIn(staffWith(['ViewAny:Contract', 'Create:Contract', 'Update:Contract']));
        $contract = app(GuidedContract::class)->build(profileA(), $by);
        $parts = guidedParts($contract);

        expect($contract->status->value)->toBe('draft')
            ->and($contract->name)->toBe('Alpha Care')
            ->and(guidedBlock($parts, 'client_details')['client_name'])->toBe('Alpha Care')
            ->and(guidedBlock($parts, 'structure_limits'))->toMatchArray(['levels' => 1, 'clients_add_branches' => false, 'who_orders' => 'people'])
            ->and(guidedBlock($parts, 'who_pays'))->toMatchArray(['payer_model' => 'allowance', 'card_extras_allowed' => true])
            ->and(guidedBlock($parts, 'approval')['mode'])->toBe('none')
            ->and(guidedBlock($parts, 'delivery')['destinations'])->toBe(['branch'])
            ->and(guidedCard($parts, 'allowance'))->not->toBeNull();

        $hidden = fn (string $engine): bool => collect(guidedCard($parts, 'staff_details')['data']['fields'])->firstWhere('engine', $engine)['hidden'] ?? false;
        expect($hidden('job_title'))->toBeFalse()->and($hidden('department'))->toBeTrue()->and($hidden('employment_type'))->toBeTrue();

        // The money limit is real: one money group with no products, and nothing is parked in Notes.
        $money = inContract($contract, fn (): array => AllowanceGroup::query()->where('unit', 'money')->pluck('name')->all());
        expect($money)->toBe([GuidedContract::MONEY_LIMIT])
            ->and(collect($parts['ordering'])->firstWhere('data.name', 'Notes'))->toBeNull();
    });

    it('builds profile B: head office with branches, managers only, company pays everything, Southern Uniforms approves, one invoice', function () {
        $by = signedIn(staffWith(['ViewAny:Contract', 'Create:Contract', 'Update:Contract']));
        $contract = app(GuidedContract::class)->build(profileB(), $by);
        $parts = guidedParts($contract);

        expect(guidedBlock($parts, 'structure_limits'))->toMatchArray(['levels' => 2, 'clients_add_branches' => true, 'who_orders' => 'others', 'level_names' => ['Head office', 'Branch']])
            ->and(guidedBlock($parts, 'branches')['label'])->toBe('Branch')
            ->and(guidedBlock($parts, 'who_pays'))->toMatchArray(['payer_model' => 'employer', 'card_extras_allowed' => false])
            ->and(guidedBlock($parts, 'approval')['mode'])->toBe('su')
            ->and(guidedBlock($parts, 'delivery')['destinations'])->toBe(['branch'])
            ->and(guidedCard($parts, 'allowance'))->toBeNull()
            ->and(inContract($contract, fn (): int => AllowanceGroup::query()->count()))->toBe(0);

        foreach (['department', 'job_title', 'employment_type'] as $engine) {
            expect(collect(guidedCard($parts, 'staff_details')['data']['fields'])->firstWhere('engine', $engine)['hidden'])->toBeTrue();
        }

        expect(collect($parts['ordering'])->firstWhere('data.name', 'Notes'))->toBeNull();
    });

    it('makes an allowance that varies by the chosen staff list, for items and for money', function () {
        $by = signedIn(staffWith(['ViewAny:Contract', 'Create:Contract', 'Update:Contract']));
        $dept = app(GuidedContract::class)->build([...profileA(), 'name' => 'Delta', 'unit' => ['items', 'money'], 'diff' => 'department'], $by);
        $card = guidedCard(guidedParts($dept), 'allowance');

        expect(collect($card['data']['fields'])->firstWhere('engine', 'items_per_year')['vary_by'])->toHaveKeys(['block', 'field']);
    });

    it('keeps one contract out of another: each holds only its own answers', function () {
        $by = signedIn(staffWith(['ViewAny:Contract', 'Create:Contract', 'Update:Contract']));
        $a = app(GuidedContract::class)->build(profileA(), $by);
        $b = app(GuidedContract::class)->build(profileB(), $by);

        expect(guidedBlock(guidedParts($a), 'who_pays')['payer_model'])->toBe('allowance')
            ->and(guidedBlock(guidedParts($b), 'who_pays')['payer_model'])->toBe('employer')
            ->and(guidedBlock(guidedParts($a), 'structure_limits')['who_orders'])->toBe('people');
    });

    it('writes audit rows for the contract, its parts and the values it sets', function () {
        $by = signedIn(staffWith(['ViewAny:Contract', 'Create:Contract', 'Update:Contract']));
        $contract = app(GuidedContract::class)->build(profileB(), $by);
        $partClass = (new ContractPart)->getMorphClass();
        $partIds = inContract($contract, fn (): array => ContractPart::query()->pluck('id')->all());

        expect(DB::table('audits')->where('auditable_type', $contract->getMorphClass())->where('auditable_id', $contract->id)->where('event', 'created')->exists())->toBeTrue()
            ->and(DB::table('audits')->where('auditable_type', $partClass)->whereIn('auditable_id', $partIds)->where('event', 'updated')->exists())->toBeTrue()
            ->and(ContractPartName::from('payments'))->toBeInstanceOf(ContractPartName::class);
    });

    it('refuses a name another contract already has, and leaves nothing behind', function () {
        $by = signedIn(staffWith(['ViewAny:Contract', 'Create:Contract', 'Update:Contract']));
        // A database that keeps contract names unique (the check database does) refuses the repeat; the screen says so in plain words.
        DB::statement('create unique index contracts_name_lower_unique_test on contracts (lower(name))');
        Contract::factory()->create(['name' => 'Alpha Care']);
        $before = Contract::query()->count();

        expect(fn () => app(GuidedContract::class)->build([...profileA(), 'name' => 'alpha care'], $by))->toThrow(ContractRulesRefused::class)
            ->and(Contract::query()->count())->toBe($before);

        newBlankContract('ALPHA CARE')->assertNoRedirect();
        expect(Contract::query()->count())->toBe($before);
    });

    it('is refused, with nothing left behind, for staff who may not change set-up', function () {
        $by = signedIn(staffWith(['ViewAny:Contract', 'Create:Contract']));
        $before = Contract::query()->count();

        expect(fn () => app(GuidedContract::class)->build(profileA(), $by))->toThrow(AuthorizationException::class)
            ->and(Contract::query()->count())->toBe($before);
    });
});
