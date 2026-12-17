<?php

use App\Auth\StaffRoles;
use App\ContractEngine\Blocks\ApprovalBlock;
use App\ContractEngine\Blocks\DeliveryBlock;
use App\ContractEngine\Blocks\StructureLimitsBlock;
use App\ContractEngine\Blocks\WhoPaysBlock;
use App\ContractEngine\Components\GoLiveChecklist;
use App\ContractEngine\ContractParts;
use App\ContractEngine\Guided\GuidedContract;
use App\ContractEngine\Guided\GuidedTree;
use App\ContractEngine\Guided\NotesStaffOnly;
use App\ContractEngine\Guided\SetupChoices;
use App\Enums\ContractPartName;
use App\Enums\DeliveryDestination;
use App\Filament\Staff\Pages\ContractBlueprint;
use App\Models\Contract;
use App\Models\ContractPart;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Lunar\Admin\Models\Staff;

/*
 * One source of choices: the questionnaire (GuidedTree), the Details cards, Structure and the summaries read SetupChoices. Settings kept from
 * before that are not a current choice are never changed silently: Details says "Choose one of", and Go live is blocked.
 */

beforeEach(function () {
    app(StaffRoles::class)->seedRoles();
    usePanel('lunar');
});

function setupBy(): Staff
{
    return signedIn(staffWith(['ViewAny:Contract', 'Create:Contract', 'Update:Contract', 'Publish:Contract']));
}

/** @return array<string, mixed> */
function employerAnswers(array $more = []): array
{
    return ['name' => 'Echo Co', 'org' => 'one', 'who' => 'both', 'pays' => 'employer', 'appr' => 'none', ...$more];
}

/** Rewrites the data of one engine block of a contract, straight through the engine's own save (as an older contract would hold it). */
function holdBlock(Contract $contract, string $type, array $data, Staff $by): void
{
    inContract($contract, function () use ($type, $data, $by): void {
        $parts = app(ContractParts::class);

        foreach ($parts->all() as $name => $part) {
            foreach ($part->blocks as $at => $block) {
                if ($block['type'] === $type) {
                    $blocks = $part->blocks;
                    $blocks[$at]['data'] = $data;
                    $part = ContractPartName::from($name);
                    asStaff($by, fn () => $parts->save($part, $blocks, $by, $parts->token($part)));

                    return;
                }
            }
        }

        $name = ContractPartName::from(['approval' => 'ordering', 'who_pays' => 'payments', 'delivery' => 'delivery', 'allowance' => 'ordering'][$type]);
        $blocks = [...($parts->all()[$name->value]->blocks ?? []), ['type' => $type, 'key' => null, 'data' => $data]];
        asStaff($by, fn () => $parts->save($name, $blocks, $by, $parts->token($name)));
    });
}

function checklistOf(Contract $contract): array
{
    return inContract($contract, fn (): array => app(GoLiveChecklist::class)->items());
}

describe('the approval question', function () {
    it('is asked only when the company pays for everything', function () {
        $base = ['name' => 'X', 'org' => 'one', 'who' => 'both'];

        expect(GuidedTree::order([...$base, 'pays' => 'employer']))->toContain('appr')
            ->and(GuidedTree::order([...$base, 'pays' => 'allowance']))->not->toContain('appr')
            ->and(GuidedTree::order([...$base, 'pays' => 'person']))->not->toContain('appr')
            ->and(fn () => GuidedTree::accept([...$base, 'pays' => 'allowance', 'unit' => ['items'], 'above' => 'card', 'diff' => 'same'], 'appr', 'su'))->toThrow(ValidationException::class)
            ->and(array_keys(GuidedTree::question('appr', [...$base, 'pays' => 'employer'])['choices']))->toBe(['none', 'client_admin', 'su']);

        foreach (GuidedTree::question('appr', [...$base, 'pays' => 'employer'])['choices'] as $choice) {
            expect($choice['tip'])->not->toBe('');
        }

        expect(GuidedTree::ack('appr', [...$base, 'pays' => 'employer', 'appr' => 'su']))->toContain('Southern Uniforms');
    });

    it('builds the approval the answer names, with no approver kept for every-order modes', function () {
        $by = setupBy();

        foreach (['none', 'client_admin', 'su'] as $mode) {
            $contract = app(GuidedContract::class)->build(employerAnswers(['name' => "Echo {$mode}", 'appr' => $mode]), $by);
            $approval = inContract($contract, fn (): array => SetupChoices::storedData()['approval']);

            expect($approval['mode'])->toBe($mode)->and($approval['over_allocation_approver'])->toBeNull();
        }
    });

    it('refuses an approval answer that was not asked, or is not one of the choices', function () {
        $answers = ['name' => 'X', 'org' => 'one', 'who' => 'both', 'pays' => 'employer'];

        expect(fn () => GuidedTree::accept($answers, 'appr', 'both'))->toThrow(ValidationException::class)
            ->and(fn () => GuidedTree::accept($answers, 'appr', 'over_allocation_only'))->toThrow(ValidationException::class)
            ->and(fn () => GuidedTree::validate($answers))->toThrow(ValidationException::class)
            ->and(fn () => GuidedTree::validate([...$answers, 'appr' => 'none', 'above' => 'su']))->toThrow(ValidationException::class);
    });
});

describe('over the limit', function () {
    it('offers Southern Uniforms approves it and maps each choice to the engine', function () {
        $by = setupBy();
        $limit = ['name' => 'Foxtrot', 'org' => 'one', 'who' => 'both', 'pays' => 'allowance', 'unit' => ['items'], 'diff' => 'same'];
        $expect = [
            'card' => ['none', null, true],
            'refuse' => ['none', null, false],
            'client_admin' => ['over_allocation_only', 'client_admin', false],
            'su' => ['over_allocation_only', 'su', false],
        ];

        expect(array_keys(GuidedTree::question('above', $limit)['choices']))->toBe(['card', 'client_admin', 'su', 'refuse']);

        foreach ($expect as $above => [$mode, $approver, $card]) {
            $contract = app(GuidedContract::class)->build([...$limit, 'name' => "Foxtrot {$above}", 'above' => $above], $by);
            $data = inContract($contract, fn (): array => SetupChoices::storedData());

            expect($data['approval']['mode'])->toBe($mode)->and($data['approval']['over_allocation_approver'])->toBe($approver)
                ->and($data['who_pays']['card_extras_allowed'])->toBe($card);
        }
    });
});

describe('where orders go', function () {
    it('takes tick boxes from the engine destinations and asks which is offered first only with two or more', function () {
        $by = setupBy();
        $sites = ['name' => 'Golf', 'org' => 'sites', 'who' => 'both', 'pays' => 'person'];

        expect(GuidedTree::question('goes', $sites)['kind'])->toBe('many')
            ->and(array_keys(GuidedTree::question('goes', $sites)['choices']))->toBe(['branch', 'sub_agent', 'person', 'dates', 'head'])
            ->and(GuidedTree::order([...$sites, 'goes' => ['branch']]))->not->toContain('first')
            ->and(GuidedTree::order([...$sites, 'goes' => ['branch', 'person']]))->toContain('first')
            ->and(array_keys(GuidedTree::question('first', [...$sites, 'goes' => ['branch', 'person']])['choices']))->toBe(['branch', 'person'])
            ->and(fn () => GuidedTree::accept($sites, 'goes', []))->toThrow(ValidationException::class)
            ->and(fn () => GuidedTree::accept($sites, 'goes', ['branch', 'nowhere']))->toThrow(ValidationException::class)
            ->and(fn () => GuidedTree::accept([...$sites, 'goes' => ['branch']], 'first', 'branch'))->toThrow(ValidationException::class)
            ->and(fn () => GuidedTree::accept([...$sites, 'goes' => ['branch', 'person']], 'first', 'sub_agent'))->toThrow(ValidationException::class);

        $contract = app(GuidedContract::class)->build([...$sites, 'goes' => ['branch', 'person'], 'first' => 'person'], $by);
        $delivery = inContract($contract, fn (): array => SetupChoices::storedData()['delivery']);

        expect($delivery['destinations'])->toBe(['person', 'branch'])->and($delivery['default_destination'])->toBe('person');
    });

    it('keeps the honest Notes line for a place the engine does not have, and never offers it as an engine place', function () {
        $by = setupBy();
        $contract = app(GuidedContract::class)->build(['name' => 'Hotel', 'org' => 'sites', 'who' => 'both', 'pays' => 'person', 'goes' => ['branch', 'dates'], 'first' => 'dates'], $by);
        $data = inContract($contract, fn (): array => SetupChoices::storedData());

        expect($data['delivery']['destinations'])->toBe(['branch'])
            ->and(GuidedContract::gaps(['goes' => ['branch', 'dates'], 'first' => 'dates']))->toHaveCount(2);
    });

    it('does not offer home delivery when only managers sign in', function () {
        expect(array_keys(GuidedTree::question('goes', ['who' => 'others'])['choices']))->not->toContain('person');
    });
});

describe('one source of choices', function () {
    it('gives Details, Structure, the questionnaire and the client screens the same choices and words', function () {
        $answers = ['name' => 'X', 'org' => 'one', 'who' => 'both'];
        $labels = fn (string $key, array $more = []): array => array_map(fn (array $choice): string => $choice['label'], GuidedTree::question($key, [...$answers, ...$more])['choices']);

        expect(WhoPaysBlock::MODELS)->toBe(SetupChoices::PAYS)->and($labels('pays'))->toBe(SetupChoices::PAYS)
            ->and(StructureLimitsBlock::WHO_SIGNS_IN)->toBe(SetupChoices::WHO)->and($labels('who'))->toBe(SetupChoices::WHO)
            ->and($labels('org'))->toBe(SetupChoices::ORG)
            ->and($labels('unit'))->toBe(SetupChoices::UNIT)
            ->and($labels('appr', ['pays' => 'employer']))->toBe(SetupChoices::APPROVAL)
            ->and(ApprovalBlock::MODES)->toMatchArray(SetupChoices::APPROVAL)
            ->and(ApprovalBlock::APPROVER_TIPS)->toBe(SetupChoices::OVER_APPROVER_TIPS)
            ->and($labels('inv', ['org' => 'branches']))->toBe(SetupChoices::INV)
            ->and(DeliveryDestination::options())->toBe(SetupChoices::DELIVERY)->and(DeliveryBlock::TIPS)->toBe(SetupChoices::DELIVERY_TIPS)
            ->and(array_intersect_key($labels('goes'), SetupChoices::DELIVERY))->toBe(SetupChoices::DELIVERY);

        $over = $labels('above', ['pays' => 'allowance']);
        expect($over['card'])->toBe(SetupChoices::CARD)->and($over['refuse'])->toBe(SetupChoices::REFUSE)
            ->and([$over['client_admin'], $over['su']])->toBe(array_values(SetupChoices::OVER_APPROVER));
    });

    it('says the same thing in the contract summaries and on the order screens', function () {
        expect(SetupChoices::approvalLine('su', null))->toBe('Southern Uniforms approves every order.')
            ->and(SetupChoices::approvalLine('client_admin', null))->toBe('The main admin approves every order.')
            ->and(SetupChoices::approvalLine('over_allocation_only', 'client_admin'))->toBe('An order over the limit waits until the main admin approves it.')
            ->and(SetupChoices::payerLine('allowance', true))->toBe('The company pays up to each person’s limit. They pay the extra by card.')
            ->and(SetupChoices::payerLine('allowance', false))->toBe('The company pays up to each person’s limit. An order over the limit isn’t allowed.')
            ->and(SetupChoices::approverIn('client_admin'))->toBe('the main admin');
    });
});

describe('settings that are not a current choice', function () {
    it('give a To do reason in Details and stop go-live, and are never changed', function () {
        $by = setupBy();
        $contract = app(GuidedContract::class)->build(['name' => 'India', 'org' => 'one', 'who' => 'both', 'pays' => 'allowance', 'unit' => ['items'], 'above' => 'card', 'diff' => 'same'], $by);

        // A limit with an allowance: the approval "Southern Uniforms approves every order" is not one of the choices.
        holdBlock($contract, 'allowance', ['period_months' => 12, 'reset_basis' => 'anniversary', 'fixed_reset_date' => null, 'cover_days' => 60], $by);
        inContract($contract, fn () => allowanceGroup('Shirts'));
        holdBlock($contract, 'approval', ['mode' => 'su', 'over_allocation_approver' => null, 'expiry_days' => 14], $by);
        $items = collect(checklistOf($contract))->where('group', 'Approval');

        expect($items->pluck('text')->all())->toBe(['choose one of: No; Only orders over the limit need approval']);

        $page = Livewire::withQueryParams(['step' => 'approval'])->test(ContractBlueprint::class, ['contract' => $contract->slug]);
        $steps = collect((new ReflectionMethod($page->instance(), 'detailSteps'))->invoke($page->instance()));

        expect($steps->firstWhere('key', 'approval')['done'])->toBeFalse()
            ->and(collect($steps->firstWhere('key', 'approval')['reasons'])->pluck('text')->all())->toContain('Choose one of: No; Only orders over the limit need approval');
        $page->assertSee('Choose one of: No; Only orders over the limit need approval')->assertSee('Southern Uniforms approves every order (not a current choice)');

        $stored = inContract($contract, fn (): array => SetupChoices::storedData()['approval']);
        expect($stored['mode'])->toBe('su');
    });

    it('name the older "both" approval and a card plus approval together', function () {
        $by = setupBy();
        $contract = app(GuidedContract::class)->build(employerAnswers(['name' => 'Juliet']), $by);
        holdBlock($contract, 'approval', ['mode' => 'both', 'over_allocation_approver' => null, 'expiry_days' => 14], $by);

        expect(collect(checklistOf($contract))->where('group', 'Approval')->pluck('text')->all())->toBe(['choose one of: No; The main admin approves every order; Southern Uniforms approves every order']);

        $limit = app(GuidedContract::class)->build(['name' => 'Kilo', 'org' => 'one', 'who' => 'both', 'pays' => 'allowance', 'unit' => ['items'], 'above' => 'card', 'diff' => 'same'], $by);
        holdBlock($limit, 'allowance', ['period_months' => 12, 'reset_basis' => 'anniversary', 'fixed_reset_date' => null, 'cover_days' => 60], $by);
        inContract($limit, fn () => allowanceGroup('Shirts'));
        holdBlock($limit, 'approval', ['mode' => 'over_allocation_only', 'over_allocation_approver' => 'su', 'expiry_days' => 14], $by);

        expect(collect(checklistOf($limit))->where('group', 'Who pays')->pluck('text')->all())->toBe(['choose one of: They pay the extra by card; The main admin approves it; Southern Uniforms approves it; It isn’t allowed']);
    });

    it('stop go-live from the Go live button until a choice is made', function () {
        $by = setupBy();
        $contract = app(GuidedContract::class)->build(employerAnswers(['name' => 'Lima']), $by);
        holdBlock($contract, 'approval', ['mode' => 'over_allocation_only', 'over_allocation_approver' => 'su', 'expiry_days' => 14], $by);

        $page = Livewire::test(ContractBlueprint::class, ['contract' => $contract->slug])->call('goLive');

        expect($page->get('requiredOpen'))->toBeTrue()->and(collect(checklistOf($contract))->pluck('text')->implode(' '))->toContain('choose one of: No; The main admin approves every order');

        holdBlock($contract, 'approval', ['mode' => 'none', 'over_allocation_approver' => null, 'expiry_days' => 14], $by);
        expect(collect(checklistOf($contract))->where('group', 'Approval')->all())->toBe([]);
    });

    it('does not complain about settings that are a choice', function () {
        $by = setupBy();
        $contract = app(GuidedContract::class)->build(employerAnswers(['name' => 'Mike', 'appr' => 'su']), $by);

        expect(collect(checklistOf($contract))->whereIn('group', ['Approval', 'Who pays', 'Delivery'])->all())->toBe([]);
    });

    it('reports a limit with no allowance set, and clears once the allowance is saved', function () {
        $by = setupBy();
        $contract = app(GuidedContract::class)->build(['name' => 'November', 'org' => 'one', 'who' => 'both', 'pays' => 'allowance', 'unit' => ['items'], 'above' => 'card', 'diff' => 'same'], $by);

        expect(collect(checklistOf($contract))->where('group', 'Who pays')->pluck('text')->all())->toBe(['set the limit, or change who pays']);

        // The allowance block alone is not a limit: someone must give people a quantity (an allowance rule).
        holdBlock($contract, 'allowance', ['period_months' => 12, 'reset_basis' => 'anniversary', 'fixed_reset_date' => null, 'cover_days' => 60], $by);
        expect(collect(checklistOf($contract))->where('group', 'Who pays')->pluck('text')->all())->toBe(['set the limit, or change who pays']);

        inContract($contract, fn () => allowanceGroup('Shirts'));
        expect(collect(checklistOf($contract))->where('group', 'Who pays')->all())->toBe([]);
    });

    it('name home delivery when only managers sign in', function () {
        $problems = SetupChoices::problems(['structure_limits' => ['who_orders' => 'others'], 'delivery' => ['destinations' => ['branch', 'person']]], true);

        expect($problems)->toBe([['component' => 'delivery', 'text' => 'choose one of: Each person’s site; The sub-agent’s own address']]);
    });
});

describe('the Notes field group', function () {
    it('is for staff only when the assistant makes it, and an older one is fixed once when opened, audited', function () {
        $by = setupBy();
        $contract = app(GuidedContract::class)->build(['name' => 'Oscar', 'org' => 'branches', 'who' => 'others', 'pays' => 'employer', 'appr' => 'none', 'inv' => 'branch', 'goes' => ['dates']], $by);
        $notes = fn (): array => inContract($contract, fn (): array => collect(ContractPart::query()->get()->flatMap(fn (ContractPart $part): array => $part->blocks))->firstWhere('data.name', GuidedContract::NOTES));

        expect($notes()['data']['fields'][0]['shows_on'])->toBe([]);

        // A contract made by the first version showed it on the order form.
        inContract($contract, function () use ($by, $notes): void {
            $parts = app(ContractParts::class);
            $blocks = $parts->all()['ordering']->blocks;
            $at = array_search(GuidedContract::NOTES, array_map(fn (array $block): mixed => $block['data']['name'] ?? null, $blocks), true);
            $blocks[$at]['data']['fields'][0]['shows_on'] = ['order_form'];
            asStaff($by, fn () => $parts->save(ContractPartName::Ordering, $blocks, $by, $parts->token(ContractPartName::Ordering), blueprint: true));
            expect($notes()['data']['fields'][0]['shows_on'])->toBe(['order_form']);
        });

        $before = DB::table('audits')->where('contract_id', $contract->id)->count();
        expect(inContract($contract, fn (): bool => asStaff($by, fn (): bool => app(NotesStaffOnly::class)->move($by))))->toBeTrue()
            ->and($notes()['data']['fields'][0]['shows_on'])->toBe([])
            ->and(DB::table('audits')->where('contract_id', $contract->id)->count())->toBeGreaterThan($before);

        $after = DB::table('audits')->where('contract_id', $contract->id)->count();
        expect(inContract($contract, fn (): bool => asStaff($by, fn (): bool => app(NotesStaffOnly::class)->move($by))))->toBeFalse()
            ->and(DB::table('audits')->where('contract_id', $contract->id)->count())->toBe($after);
    });

    it('is fixed by opening the contract as an editor, and left alone for someone who may only look', function () {
        $by = setupBy();
        $contract = app(GuidedContract::class)->build(['name' => 'Papa', 'org' => 'branches', 'who' => 'others', 'pays' => 'employer', 'appr' => 'none', 'inv' => 'branch', 'goes' => ['dates']], $by);
        $shown = function () use ($contract): array {
            return inContract($contract, fn (): array => collect(ContractPart::query()->get()->flatMap(fn (ContractPart $part): array => $part->blocks))->firstWhere('data.name', GuidedContract::NOTES)['data']['fields'][0]['shows_on']);
        };
        $show = function () use ($contract, $by): void {
            inContract($contract, function () use ($by): void {
                $parts = app(ContractParts::class);
                $blocks = $parts->all()['ordering']->blocks;
                $at = array_search(GuidedContract::NOTES, array_map(fn (array $block): mixed => $block['data']['name'] ?? null, $blocks), true);
                $blocks[$at]['data']['fields'][0]['shows_on'] = ['order_form'];
                asStaff($by, fn () => $parts->save(ContractPartName::Ordering, $blocks, $by, $parts->token(ContractPartName::Ordering), blueprint: true));
            });
        };

        $show();
        $this->flushSession();
        signedIn(staffWith(['ViewAny:Contract']));
        Livewire::test(ContractBlueprint::class, ['contract' => $contract->slug]);
        expect($shown())->toBe(['order_form']);

        $this->flushSession();
        signedIn($by);
        Livewire::test(ContractBlueprint::class, ['contract' => $contract->slug]);
        expect($shown())->toBe([]);
    });
});
