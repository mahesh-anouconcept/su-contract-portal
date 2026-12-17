<?php

use App\Auth\PeopleCsvImport;
use App\Auth\StaffRoles;
use App\ContractEngine\Components\BuiltInFields;
use App\ContractEngine\Components\GoLiveChecklist;
use App\ContractEngine\ContractParts;
use App\ContractEngine\ContractPublisher;
use App\ContractEngine\ContractRulesRefused;
use App\Enums\AllowanceMode;
use App\Enums\ContractStatus;
use App\Filament\Staff\Pages\ContractBlueprint;
use App\Filament\Staff\Pages\PersonRecord;
use App\Models\Account;
use App\Models\ClientRole;
use App\Models\Contract;
use App\Models\ContractPart;
use App\Models\Membership;
use App\People\StaffDetailLists;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * Piece 3 of the contract builder plan: built-in fields work like Strapi's built-in User fields. A contract can rename one, hide one it does
 * not use, require an optional one and give it a help tip. It cannot delete one or change its type.
 */

beforeEach(function () {
    Notification::fake();
    app(StaffRoles::class)->seedRoles();
    usePanel('lunar');
    config(['ops.add_required_groups_on_open' => true]);
    $this->admin = staffWith(['ViewAny:Contract', 'Update:Contract', 'Create:Contract', 'Publish:Contract', 'ViewAny:Membership', 'Create:Membership', 'ViewAny:Account', 'ViewAny:Audit']);
    $this->viewer = staffWith(['ViewAny:Contract', 'ViewAny:Membership']);
    $this->a = Contract::factory()->create(['name' => 'Alpha', 'status' => ContractStatus::Draft]);
    $this->b = Contract::factory()->create(['name' => 'Bravo', 'status' => ContractStatus::Draft]);

    foreach ([$this->a, $this->b] as $contract) {
        inContract($contract, function (): void {
            completeContract($this->admin, ['people_accounts' => [
                ['type' => 'staff_details', 'data' => ['departments' => ['Kitchen', 'Front of house'], 'job_titles' => ['Chef'], 'employment_types' => ['Casual']]],
                ['type' => 'branches', 'data' => ['label' => 'Branch']],
            ]]);
            Account::factory()->create(['name' => 'Head office']);
            ClientRole::factory()->create(['name' => 'User', 'level' => 10]);
        });
    }
});

/** The Contract builder page of a contract, opened by the given staff member (opening adds any missing required field group). */
function bfPage(Contract $contract, ?string $step = null): Testable
{
    $page = $step === null ? Livewire::test(ContractBlueprint::class, ['contract' => $contract->slug]) : Livewire::withQueryParams(['tab' => 'details', 'step' => $step])->test(ContractBlueprint::class, ['contract' => $contract->slug]);

    return $page;
}

/**
 * Saves a built-in field the way the field dialog does, and returns what the browser gets back.
 *
 * @param  array<string, mixed>  $input
 * @return array<string, mixed>
 */
function bfSave(Testable $page, string $card, string $field, array $input): array
{
    $cards = $page->instance()->board()['cards'];
    $at = collect($cards)->firstWhere('name', $card);
    $row = collect($at['fields'])->firstWhere('label', $field) ?? collect($at['fields'])->firstWhere('original', $field);
    $result = [];
    $page->call('saveField', $at['id'], $row['id'], ['type' => $row['type'], 'label' => $row['label'], ...$input])->assertReturned(function (array $returned) use (&$result): bool {
        $result = $returned;

        return true;
    });

    return $result;
}

function bfStoredField(Contract $contract, string $component, string $engine): array
{
    return inContract($contract, function () use ($component, $engine): array {
        foreach (ContractPart::query()->get() as $part) {
            foreach ($part->blocks as $block) {
                if (($block['data']['component'] ?? null) === $component) {
                    return collect($block['data']['fields'])->firstWhere('engine', $engine);
                }
            }
        }

        return [];
    });
}

function bfDetailsHtml(Contract $contract, string $step): string
{
    return test()->get(ContractBlueprint::urlFor($contract->slug).'?tab=details&step='.$step)->assertOk()->getContent();
}

function bfSteps(Contract $contract, string $key): array
{
    $page = bfPage($contract, $key);

    return collect((new ReflectionMethod($page->instance(), 'detailSteps'))->invoke($page->instance()))->firstWhere('key', $key);
}

describe('rename', function () {
    it('shows the new name on Details, on the person record and in the import, and still accepts the old column name', function () {
        signedIn($this->admin);
        $result = bfSave(bfPage($this->a), 'Staff details', 'Department', ['label' => 'Section']);

        expect($result['ok'])->toBeTrue()
            ->and(bfStoredField($this->a, 'staff_details', 'department')['label'])->toBe('Section');
        expect(bfDetailsHtml($this->a, 'staff_details'))->toContain('Section');

        $person = inContract($this->a, fn () => seat(Account::query()->where('name', 'Head office')->first()));
        $page = Livewire::withQueryParams(['membership' => $person->id])->test(PersonRecord::class);
        $inputs = (new ReflectionMethod($page->instance(), 'staffDetailInputs'))->invoke($page->instance());
        expect($inputs[0]->getLabel())->toBe('Section');

        fakeBreachCheck();
        $report = app(PeopleCsvImport::class)->import($this->a, "name,email,account,role,section\nAnn Lee,ann@example.test,Head office,User,Kitchen\n", false, $this->admin);
        $old = app(PeopleCsvImport::class)->import($this->a, "name,email,account,role,department\nBob Ray,bob@example.test,Head office,User,front of house\n", false, $this->admin);
        $ann = inContract($this->a, fn () => Membership::query()->whereHas('user', fn ($user) => $user->where('email', 'ann@example.test'))->first());
        $bob = inContract($this->a, fn () => Membership::query()->whereHas('user', fn ($user) => $user->where('email', 'bob@example.test'))->first());

        expect($report['errors'])->toBe([])->and($old['errors'])->toBe([])
            ->and($ann->department)->toBe('Kitchen')->and($bob->department)->toBe('Front of house');
    });

    it('goes back to the built-in name when the name is cleared', function () {
        signedIn($this->admin);
        bfSave(bfPage($this->a), 'Staff details', 'Department', ['label' => 'Section']);
        bfSave(bfPage($this->a), 'Staff details', 'Section', ['label' => '']);

        expect(bfStoredField($this->a, 'staff_details', 'department')['label'])->toBe('Department');
    });
});

describe('hide', function () {
    it('removes the field from Details, the person record and the import, and Done ignores it', function () {
        signedIn($this->admin);
        // Required but empty: the step is not done until the field is hidden.
        inContract($this->a, fn () => asStaff($this->admin, function (): void {
            $blocks = ContractPart::query()->where('part', 'people_accounts')->first()->blocks;

            foreach ($blocks as $at => $block) {
                $block['type'] === 'staff_details' && $blocks[$at]['data']['employment_types'] = [];
            }

            saveBuilderPart('people_accounts', $blocks, $this->admin);
        }));
        bfSave(bfPage($this->a), 'Staff details', 'Employment type', ['required' => true]);

        expect(bfSteps($this->a, 'staff_details')['done'])->toBeFalse();

        expect(bfSave(bfPage($this->a), 'Staff details', 'Employment type', ['hidden' => true])['ok'])->toBeTrue();

        expect(bfSteps($this->a, 'staff_details')['done'])->toBeTrue()
            ->and(bfDetailsHtml($this->a, 'staff_details'))->not->toContain('Employment types')->toContain('Departments');

        $lists = inContract($this->a, fn () => app(StaffDetailLists::class)->lists());
        expect(array_keys($lists))->toBe(['department', 'job_role']);

        $person = inContract($this->a, fn () => seat(Account::query()->where('name', 'Head office')->first()));
        $page = Livewire::withQueryParams(['membership' => $person->id])->test(PersonRecord::class);
        expect(array_map(fn ($input) => $input->getName(), (new ReflectionMethod($page->instance(), 'staffDetailInputs'))->invoke($page->instance())))->toBe(['staff.department', 'staff.job_role']);

        fakeBreachCheck();
        $report = app(PeopleCsvImport::class)->import($this->a, "name,email,account,role,employment type\nCat Moe,cat@example.test,Head office,User,Casual\n", false, $this->admin);
        $cat = inContract($this->a, fn () => Membership::query()->whereHas('user', fn ($user) => $user->where('email', 'cat@example.test'))->first());

        expect($report['errors'])->toBe([])->and($report['created'])->toBe(1)->and($cat->employment_type)->toBeNull();

        // Showing it again brings it back everywhere.
        bfSave(bfPage($this->a), 'Staff details', 'Employment type', ['hidden' => false]);
        expect(bfDetailsHtml($this->a, 'staff_details'))->toContain('Employment types');
    });

    it('refuses to hide a field the engine cannot run without, on the screen and on the server, and says why', function () {
        signedIn($this->admin);
        $page = bfPage($this->a);
        $payer = collect($page->instance()->board()['cards'])->firstWhere('name', 'Who pays')['fields'][0];
        $department = collect(collect($page->instance()->board()['cards'])->firstWhere('name', 'Staff details')['fields'])->firstWhere('label', 'Department');

        expect($payer['hideWhy'])->toBe(BuiltInFields::ESSENTIAL)->and($department['hideWhy'])->toBeNull();

        $result = bfSave($page, 'Who pays', 'Who pays', ['hidden' => true]);
        expect($result['ok'])->toBeFalse()->and($result['message'])->toContain('can’t be hidden')
            ->and(bfStoredField($this->a, 'who_pays', 'payer')['hidden'] ?? false)->toBeFalse();

        // A crafted save that sets `hidden` on the stored card is refused by the block itself.
        $part = inContract($this->a, fn () => ContractPart::query()->where('part', 'payments')->first());
        $blocks = $part->blocks;

        foreach ($blocks as $at => $block) {
            isset($block['data']['component']) && $blocks[$at]['data']['fields'][0]['hidden'] = true;
        }

        expect(fn () => inContract($this->a, fn () => saveBlueprintPart('payments', $blocks, $this->admin)))->toThrow(ContractRulesRefused::class, 'can’t be hidden');
    });

    it('refuses to hide a list another field is different for each of', function () {
        signedIn($this->admin);
        $page = bfPage($this->a);
        $cards = $page->instance()->board()['cards'];
        $staff = collect($cards)->firstWhere('name', 'Staff details');
        $allowance = bfSave($page, 'Staff details', 'Department', []);
        expect($allowance['ok'])->toBeTrue();

        // An Allowance card whose Items per year is different for each Department.
        $page->call('addComponent', 'c:allowance');
        $cards = bfPage($this->a)->instance()->board()['cards'];
        $items = collect(collect($cards)->firstWhere('name', 'Allowance')['fields'])->firstWhere('label', 'Items per year');
        $department = collect($staff['fields'])->firstWhere('label', 'Department');
        $saved = [];
        bfPage($this->a)->call('saveField', collect($cards)->firstWhere('name', 'Allowance')['id'], $items['id'], ['type' => 'number', 'label' => 'Items per year', 'mode' => 'vary', 'source' => ['card' => $staff['id'], 'field' => $department['id']]])->assertReturned(function (array $returned) use (&$saved): bool {
            $saved = $returned;

            return true;
        });
        expect($saved['ok'])->toBeTrue();

        $result = bfSave(bfPage($this->a), 'Staff details', 'Department', ['hidden' => true]);
        expect($result['ok'])->toBeFalse()->and($result['message'])->toContain('is different for each of them');
    });
});

describe('require', function () {
    it('makes Done and Go live need a value, and stops needing it when it is hidden', function () {
        signedIn($this->admin);
        $phone = fn () => bfSteps($this->a, 'client_details');

        expect($phone()['done'])->toBeTrue();
        expect(bfSave(bfPage($this->a), 'Client details', 'Contact phone', ['required' => true])['ok'])->toBeTrue();

        $step = $phone();
        expect($step['done'])->toBeFalse()->and(collect($step['reasons'])->pluck('text')->all())->toContain('Fill in Contact phone');

        $items = inContract($this->a, fn () => app(GoLiveChecklist::class)->items());
        expect(collect($items)->contains(fn (array $item): bool => $item['group'] === 'Client details' && $item['text'] === 'fill in Contact phone'))->toBeTrue();

        // Another contract is not affected.
        expect(bfSteps($this->b, 'client_details')['done'])->toBeTrue();

        // Hidden means not asked, so it no longer blocks.
        bfSave(bfPage($this->a), 'Client details', 'Contact phone', ['hidden' => true]);
        expect($phone()['done'])->toBeTrue();
        bfSave(bfPage($this->a), 'Client details', 'Contact phone', ['hidden' => false]);

        // Filling it in makes the step Done.
        inContract($this->a, function (): void {
            $blocks = ContractPart::query()->where('part', 'basic_info')->first()->blocks;

            foreach ($blocks as $at => $block) {
                $block['type'] === 'client_details' && $blocks[$at]['data']['contact_phone'] = '0400 000 000';
            }

            saveBuilderPart('basic_info', $blocks, $this->admin);
        });
        expect($phone()['done'])->toBeTrue();
    });

    it('ignores Require on a field the engine always needs', function () {
        signedIn($this->admin);
        bfSave(bfPage($this->a), 'Who pays', 'Who pays', ['required' => true]);

        expect(bfStoredField($this->a, 'who_pays', 'payer')['required'])->toBeFalse();
    });
});

describe('help tip', function () {
    it('shows plain text as the field’s (i), escaped', function () {
        signedIn($this->admin);
        $tip = '<script>alert(1)</script> Use the roster name';
        expect(bfSave(bfPage($this->a), 'Staff details', 'Department', ['tip' => $tip])['ok'])->toBeTrue()
            ->and(bfStoredField($this->a, 'staff_details', 'department')['tip'])->toBe($tip);

        $html = bfDetailsHtml($this->a, 'staff_details');
        expect($html)->not->toContain('<script>alert(1)</script>')->toContain('Use the roster name');
    });

    it('refuses a tip over 300 characters', function () {
        signedIn($this->admin);
        $result = bfSave(bfPage($this->a), 'Staff details', 'Department', ['tip' => str_repeat('a', 301)]);

        expect($result['ok'])->toBeFalse()->and(bfStoredField($this->a, 'staff_details', 'department'))->not->toHaveKey('tip');
        expect(bfSave(bfPage($this->a), 'Staff details', 'Department', ['tip' => str_repeat('a', 300)])['ok'])->toBeTrue();
    });
});

describe('they are still built in', function () {
    it('can’t be removed, and keeps its type when the dialog sends another', function () {
        signedIn($this->admin);
        $page = bfPage($this->a);
        $card = collect($page->instance()->board()['cards'])->firstWhere('name', 'Staff details');
        $field = collect($card['fields'])->firstWhere('label', 'Department');
        $removed = [];
        $page->call('removeField', $card['id'], $field['id'])->assertReturned(function (array $returned) use (&$removed): bool {
            $removed = $returned;

            return true;
        });

        expect($removed['ok'])->toBeFalse();
        bfSave(bfPage($this->a), 'Staff details', 'Department', ['type' => 'number', 'label' => 'Section']);
        expect(bfStoredField($this->a, 'staff_details', 'department')['type'])->toBe('choice');
    });
});

describe('who may change them, and where', function () {
    it('refuses a viewer on the server and changes nothing', function () {
        signedIn($this->admin);
        bfPage($this->a);
        signedIn($this->viewer);
        $page = bfPage($this->a);
        $card = collect($page->instance()->board()['cards'])->firstWhere('name', 'Staff details');
        $field = collect($card['fields'])->firstWhere('label', 'Department');

        $page->call('saveField', $card['id'], $field['id'], ['type' => 'choice', 'label' => 'Section', 'hidden' => true])->assertForbidden();

        expect(bfStoredField($this->a, 'staff_details', 'department')['label'])->toBe('Department');
    });

    it('never touches another contract’s fields', function () {
        signedIn($this->admin);
        bfPage($this->b);
        bfSave(bfPage($this->a), 'Staff details', 'Department', ['label' => 'Section', 'hidden' => true, 'tip' => 'Alpha only']);
        bfSave(bfPage($this->a), 'Client details', 'Contact phone', ['required' => true]);

        $b = bfStoredField($this->b, 'staff_details', 'department');
        expect($b['label'])->toBe('Department')->and($b)->not->toHaveKey('hidden')->and($b)->not->toHaveKey('tip')
            ->and(bfStoredField($this->b, 'client_details', 'contact_phone')['required'])->toBeFalse();
        expect(bfDetailsHtml($this->b, 'staff_details'))->toContain('Departments')->not->toContain('Alpha only');
        expect(array_keys(inContract($this->b, fn () => app(StaffDetailLists::class)->lists())))->toBe(['department', 'job_role', 'employment_type']);
    });

    it('is audited, and on a live contract changes the draft only until the next publish carries it', function () {
        signedIn($this->admin);
        $version = inContract($this->a, fn () => publishContractVersion(by: $this->admin));
        $before = $version->snapshot;

        bfSave(bfPage($this->a), 'Staff details', 'Department', ['label' => 'Section', 'hidden' => true, 'tip' => 'Roster name']);

        expect(bfStoredField($this->a, 'staff_details', 'department'))->toMatchArray(['label' => 'Section', 'hidden' => true, 'tip' => 'Roster name'])
            ->and($version->fresh()->snapshot)->toEqual($before)
            ->and(DB::table('audits')->where('auditable_type', ContractPart::class)->where('event', 'updated')->exists())->toBeTrue();

        $next = inContract($this->a, fn () => asStaff($this->admin, fn () => app(ContractPublisher::class)->publish(now('Australia/Sydney')->addDay()->toDateString(), AllowanceMode::NextReset, $this->admin, app(ContractParts::class)->stateToken())));
        $held = collect($next->snapshot['parts']['people_accounts'])->first(fn (array $block): bool => ($block['data']['component'] ?? null) === 'staff_details');
        $field = collect($held['data']['fields'])->firstWhere('engine', 'department');

        expect($field)->toMatchArray(['label' => 'Section', 'hidden' => true, 'tip' => 'Roster name']);
    });
});
