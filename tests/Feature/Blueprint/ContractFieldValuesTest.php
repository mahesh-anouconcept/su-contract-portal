<?php

use App\Auth\PeopleCsvImport;
use App\Auth\StaffRoles;
use App\Enums\ContractStatus;
use App\Filament\Staff\Pages\ContractBlueprint;
use App\Filament\Staff\Pages\PersonRecord;
use App\Models\Account;
use App\Models\ClientRole;
use App\Models\Contract;
use App\Models\ContractPart;
use App\Models\Membership;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

beforeEach(function () {
    Notification::fake();
    app(StaffRoles::class)->seedRoles();
    Filament::setCurrentPanel(Filament::getPanel('lunar'));
    $this->a = Contract::factory()->create(['name' => 'Alpha', 'status' => ContractStatus::Draft]);
    $this->b = Contract::factory()->create(['name' => 'Bravo', 'status' => ContractStatus::Draft]);
    $this->admin = staffWith(['ViewAny:Contract', 'Update:Contract', 'ViewAny:Membership', 'Create:Membership', 'ViewAny:Account']);
    $this->viewer = staffWith(['ViewAny:Contract', 'ViewAny:Membership']);
    $this->keys = [];

    foreach ([$this->a, $this->b] as $contract) {
        inContract($contract, function () use ($contract) {
            completeContract($this->admin);
            $card = addComponent('staff_details', $this->admin);
            $part = ContractPart::query()->where('part', 'people_accounts')->first()->blocks;
            $at = collect($part)->search(fn ($block) => ($block['key'] ?? null) === $card['key']);
            $part[$at]['data']['fields'][] = bpField('Signed contract', 'yes_no', ['filled_by' => 'client_admin']);
            $part[$at]['data']['fields'][] = bpField('Badge number', 'text', ['filled_by' => 'southern_uniforms']);
            saveBlueprintPart('people_accounts', $part, $this->admin);
            addBlueprintBlock('delivery', 'Gate rules', [
                bpField('Gate code', 'text', ['filled_by' => 'southern_uniforms', 'required' => true]),
                bpField('Budget', 'number', ['filled_by' => 'southern_uniforms', 'unit' => 'cents']),
                bpField('Order note', 'text', ['filled_by' => 'orderer']),
                bpField('Contract file', 'file', ['filled_by' => 'southern_uniforms', 'settings' => ['types' => ['pdf']]]),
            ], $this->admin);
            $this->keys[$contract->id] = [
                'group' => collect(ContractPart::query()->where('part', 'delivery')->first()->blocks)->firstWhere('data.name', 'Gate rules')['key'],
                'fields' => collect(ContractPart::query()->where('part', 'delivery')->first()->blocks)->firstWhere('data.name', 'Gate rules')['data']['fields'],
            ];
        });
    }
});

function cfStep(Contract $contract, string $step)
{
    return Livewire::withQueryParams(['tab' => 'details', 'step' => $step])->test(ContractBlueprint::class, ['contract' => $contract->slug]);
}

function cfField(Contract $contract, string $label): string
{
    return collect(test()->keys[$contract->id]['fields'])->firstWhere('label', $label)['key'];
}

function cfPerson(Contract $contract, string $email = 'p@example.test'): Membership
{
    return inContract($contract, function () use ($email) {
        $account = Account::factory()->create();
        $person = seat($account);
        $person->user->forceFill(['email' => $email])->save();

        return $person;
    });
}

function cfValues(Contract $contract): array
{
    return inContract($contract, fn () => collect(ContractPart::query()->where('part', 'delivery')->first()->blocks)->firstWhere('data.name', 'Gate rules')['data']['values'] ?? []);
}

describe('values of added fields on Details', function () {
    it('shows a custom field group as its own step, with inputs, lines for the other homes, and saves a value', function () {
        signedIn($this->admin);
        $key = $this->keys[$this->a->id]['group'];
        $gate = cfField($this->a, 'Gate code');

        cfStep($this->a, $key)->assertSee('Gate rules')->assertSee('Gate code')->assertSee('Order note')->assertSee('Asked on the order form, so people fill it in when they order.')
            ->assertSee('File fields are added in a later step')
            ->set("data.values.$key.$gate", 'A-1234')->call('saveStep')->assertNotified('Gate rules saved');

        expect(cfValues($this->a))->toBe([$gate => 'A-1234'])->and(cfValues($this->b))->toBe([]);
        expect(DB::table('audits')->where('auditable_type', ContractPart::class)->where('contract_id', $this->a->id)->where('event', 'updated')->exists())->toBeTrue();
    });

    it('keeps the field definitions exactly as they were', function () {
        signedIn($this->admin);
        $key = $this->keys[$this->a->id]['group'];
        $before = inContract($this->a, fn () => collect(ContractPart::query()->where('part', 'delivery')->first()->blocks)->firstWhere('key', $key)['data']['fields']);

        cfStep($this->a, $key)->set("data.values.$key.".cfField($this->a, 'Gate code'), 'X1')->call('saveStep');

        $after = inContract($this->a, fn () => collect(ContractPart::query()->where('part', 'delivery')->first()->blocks)->firstWhere('key', $key)['data']['fields']);
        expect(json_encode($after))->toBe(json_encode($before));
    });

    it('puts a type error on the field and stores nothing, and a required field must be filled', function () {
        signedIn($this->admin);
        $key = $this->keys[$this->a->id]['group'];
        $gate = cfField($this->a, 'Gate code');
        $budget = cfField($this->a, 'Budget');

        cfStep($this->a, $key)->set("data.values.$key.$gate", 'ok')->set("data.values.$key.$budget", 'abc')->call('saveStep')
            ->assertHasErrors(["data.values.$key.$budget"]);
        cfStep($this->a, $key)->call('saveStep')->assertHasErrors(["data.values.$key.$gate"]);

        expect(cfValues($this->a))->toBe([]);
    });

    it('stores money as integer cents', function () {
        signedIn($this->admin);
        $key = $this->keys[$this->a->id]['group'];

        cfStep($this->a, $key)->set("data.values.$key.".cfField($this->a, 'Gate code'), 'g')->set("data.values.$key.".cfField($this->a, 'Budget'), '12.50')->call('saveStep');

        expect(cfValues($this->a)[cfField($this->a, 'Budget')])->toBe(1250);
    });

    it('refuses a stale token', function () {
        signedIn($this->admin);
        $key = $this->keys[$this->a->id]['group'];
        $page = cfStep($this->a, $key);

        inContract($this->a, fn () => addBlueprintBlock('delivery', 'Other', [bpField('Extra')], $this->admin));
        $page->set("data.values.$key.".cfField($this->a, 'Gate code'), 'g')->call('saveStep')->assertNotified('Not changed');

        expect(cfValues($this->a))->toBe([]);
    });

    it('is read only for a viewer, and a save returns 403', function () {
        signedIn($this->viewer);
        $key = $this->keys[$this->a->id]['group'];

        cfStep($this->a, $key)->assertSee('Gate code')->call('saveStep')->assertForbidden();
        expect(cfValues($this->a))->toBe([]);
    });

    it('says where people are added when the contract has none yet, naming the import column', function () {
        signedIn($this->admin);

        cfStep($this->a, 'staff_details')->assertSee('Badge number')->assertSee('a box appears here for each of them')
            ->assertDontSee('Go to People and sites'); // no Details step sends you to another tab (piece 4)
    });

    it('lists each person on the Staff details step with a box per field, and Save and continue stores it on the person', function () {
        $person = cfPerson($this->a);
        $badge = cfField2($this->a, 'Badge number');
        $card = inContract($this->a, fn () => collect(ContractPart::query()->where('part', 'people_accounts')->first()->blocks)
            ->first(fn ($block) => $block['type'] === 'blueprint_block' && collect($block['data']['fields'])->contains('key', $badge))['key']);

        signedIn($this->admin);
        cfStep($this->a, 'staff_details')->assertSee('Badge number')->assertSee($person->user->name)
            ->set("data.values.$card.people.{$person->id}.$badge", 'B-9')->call('saveStep')->assertHasNoErrors();

        expect(inContract($this->a, fn () => Membership::query()->find($person->id)->field_values[$badge] ?? null))->toBe('B-9');
    });
});

describe('values of added fields for each person', function () {
    it('saves on the People record, audits it, and refuses a staff member limited to the other contract', function () {
        $person = cfPerson($this->a);
        $other = cfPerson($this->b, 'q@example.test');
        $badge = cfField2($this->a, 'Badge number');

        signedIn($this->admin);
        Livewire::withQueryParams(['membership' => $person->id])->test(PersonRecord::class)->callAction('editDetails', ['Badge' => null] + [$badge => 'B-7']);
        expect(inContract($this->a, fn () => Membership::query()->find($person->id)->field_values))->toBe([cfField2($this->a, 'Signed contract') => false, $badge => 'B-7']);
        expect(DB::table('audits')->where('auditable_type', Membership::class)->where('auditable_id', $person->id)->where('event', 'updated')->exists())->toBeTrue();

        signedIn(limitedStaff(['ViewAny:Membership', 'Update:Contract'], [$this->a]));
        $this->get(PersonRecord::getUrl(['membership' => $other->id]))->assertNotFound();
        expect(inContract($this->b, fn () => Membership::query()->find($other->id)->field_values))->toBe([]);
    });

    it('refuses an invalid value and a viewer', function () {
        $person = cfPerson($this->a);
        $badge = cfField2($this->a, 'Badge number');

        signedIn($this->viewer);
        Livewire::withQueryParams(['membership' => $person->id])->test(PersonRecord::class)->assertActionHidden('editDetails');

        signedIn($this->admin);
        Livewire::withQueryParams(['membership' => $person->id])->test(PersonRecord::class)->callAction('editDetails', [$badge => str_repeat('x', 300)])->assertHasActionErrors();
        expect(inContract($this->a, fn () => Membership::query()->find($person->id)->field_values))->toBe([]);
    });

    it('accepts an import column named by the field label', function () {
        $head = inContract($this->a, fn () => Account::factory()->create(['name' => 'Head office']));
        inContract($this->a, fn () => ClientRole::factory()->create(['name' => 'User', 'level' => 10]));
        signedIn($this->admin);
        fakeBreachCheck();
        $badge = cfField2($this->a, 'Badge number');

        $result = app(PeopleCsvImport::class)->import($this->a, "name,email,account,role,Badge number\nAnn Lee,ann@example.test,Head office,User,B-9\nBob Ray,bob@example.test,Head office,User,".str_repeat('x', 300)."\n", false, $this->admin);

        expect($result['created'])->toBe(1)->and($result['errors'])->toHaveCount(1);
        expect(inContract($this->a, fn () => Membership::query()->whereHas('user', fn ($q) => $q->where('email', 'ann@example.test'))->first()->field_values))->toBe([$badge => 'B-9']);
    });
});

function cfField2(Contract $contract, string $label): string
{
    return inContract($contract, fn () => collect(ContractPart::query()->where('part', 'people_accounts')->first()->blocks)
        ->flatMap(fn ($block) => $block['type'] === 'blueprint_block' ? $block['data']['fields'] : [])->firstWhere('label', $label)['key']);
}
