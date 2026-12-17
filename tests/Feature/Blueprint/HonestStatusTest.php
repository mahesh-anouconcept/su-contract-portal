<?php

use App\Auth\StaffRoles;
use App\ContractEngine\Components\ComponentCatalogue;
use App\ContractEngine\Components\GoLiveChecklist;
use App\ContractEngine\Components\RequiredFieldGroups;
use App\ContractEngine\ContractPublisher;
use App\Enums\ContractStatus;
use App\Filament\Staff\Pages\ContractBlueprint;
use App\Models\Contract;
use App\Models\ContractPart;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

beforeEach(function () {
    app(StaffRoles::class)->seedRoles();
    Filament::setCurrentPanel(Filament::getPanel('lunar'));
    $this->admin = staffWith(['ViewAny:Contract', 'Update:Contract', 'Create:Contract', 'Publish:Contract']);
    $this->viewer = staffWith(['ViewAny:Contract']);
    $this->draft = Contract::factory()->create(['name' => 'Delta Aged Care', 'status' => ContractStatus::Draft]);
});

function partCount(Contract $contract): int
{
    return inContract($contract, fn () => ContractPart::query()->count());
}

function lacking(Contract $contract): array
{
    return inContract($contract, fn () => app(RequiredFieldGroups::class)->missing());
}

function honestStepsOf(object $page): array
{
    return (new ReflectionMethod($page->instance(), 'detailSteps'))->invoke($page->instance());
}

function auditCount(Contract $contract): int
{
    return DB::table('audits')->where('contract_id', $contract->id)->count();
}

describe('honest status', function () {
    it('shows the reason under a To do step, none under a Done step, and Done flips after the fix is saved', function () {
        inContract($this->draft, fn () => asStaff($this->admin, fn () => app(RequiredFieldGroups::class)->ensure($this->admin)));
        signedIn($this->admin);

        $page = Livewire::test(ContractBlueprint::class, ['contract' => $this->draft->slug])
            ->assertSee('Enter Client name')
            ->assertSee('Choose the main admin: invite them or add them to a head office')
            ->assertSee('Add at least one product to this contract’s catalogue')
            ->assertSee('Not saved yet');

        $before = substr_count($page->html(), 'data-test="step-reason"');

        $page->set('data.client_details.client_name', 'Delta Aged Care Pty Ltd')->call('saveDetails', 'client_details')->assertNotified('Client details saved')
            ->assertDontSee('Enter Client name');

        expect(substr_count($page->html(), 'data-test="step-reason"'))->toBe($before - 1);
        $steps = honestStepsOf($page);
        $client = collect($steps)->firstWhere('key', 'client_details');

        expect($client['done'])->toBeTrue()->and($client['reasons'])->toBe([]);
    });

    it('lets Staff details be Done when the contract uses no department, job title or employment type', function () {
        inContract($this->draft, fn () => asStaff($this->admin, fn () => app(RequiredFieldGroups::class)->ensure($this->admin)));
        signedIn($this->admin);

        $groups = inContract($this->draft, fn () => collect(app(GoLiveChecklist::class)->items())->pluck('group')->all());
        expect($groups)->not->toContain('Staff details');

        $page = Livewire::test(ContractBlueprint::class, ['contract' => $this->draft->slug]);
        $page->call('saveDetails', 'staff_details')->assertNotified('Staff details saved');

        $step = collect(honestStepsOf($page))->firstWhere('key', 'staff_details');
        $publisher = inContract($this->draft, fn () => array_keys(app(ContractPublisher::class)->missing()));

        expect($step['done'])->toBeTrue()->and($step['reasons'])->toBe([])->and(json_encode($publisher))->not->toContain('Staff details');
    });
});

describe('older contracts get the required field groups', function () {
    beforeEach(fn () => config(['ops.add_required_groups_on_open' => true])); // off by default: the owner decides when it runs on real data

    it('adds them when a staff member who may edit opens the contract, once, audited as that person', function () {
        $other = Contract::factory()->create(['status' => ContractStatus::Draft]);
        $otherAudits = auditCount($other);
        signedIn($this->admin);

        expect(lacking($this->draft))->not->toBeEmpty();
        Livewire::test(ContractBlueprint::class, ['contract' => $this->draft->slug]);

        $count = partCount($this->draft);
        $audits = auditCount($this->draft);
        $names = collect(Livewire::test(ContractBlueprint::class, ['contract' => $this->draft->slug])->instance()->board()['cards'])->pluck('name')->all();

        expect(lacking($this->draft))->toBe([])->and($audits)->toBeGreaterThan(0)->and($names)->toContain('Client details', 'Main admin', 'Who can order', 'Who pays', 'Returns', 'Invoices')
            ->and(auditCount($this->draft))->toBe($audits)->and(partCount($this->draft))->toBe($count)
            ->and(DB::table('audits')->where('contract_id', $this->draft->id)->where('user_id', $this->admin->getKey())->exists())->toBeTrue()
            ->and(lacking($other))->not->toBeEmpty()->and(auditCount($other))->toBe($otherAudits);
    });

    it('puts the added field groups in their natural order, not at the end', function () {
        signedIn($this->admin);
        Livewire::test(ContractBlueprint::class, ['contract' => $this->draft->slug]);

        $names = collect(Livewire::test(ContractBlueprint::class, ['contract' => $this->draft->slug])->instance()->board()['cards'])->pluck('name')->all();
        // Catalogue order, except that a card inside another (Sites inside People and places) follows it straight after.
        $natural = collect(ComponentCatalogue::all())->reject(fn (array $component): bool => isset($component['within']))
            ->flatMap(fn (array $component, string $key): array => [$component['label'], ...collect(ComponentCatalogue::all())->filter(fn (array $inner): bool => ($inner['within'] ?? null) === $key)->pluck('label')->all()])
            ->filter(fn (string $label): bool => in_array($label, $names, true))->values()->all();

        expect($names)->toBe($natural)->and($names[0])->toBe('Client details')->and(array_slice($names, array_search('People and places', $names, true), 2))->toBe(['People and places', 'Sites']);
    });

    it('adds nothing when a person who may only look opens the contract', function () {
        signedIn($this->viewer);

        $audits = auditCount($this->draft);
        Livewire::test(ContractBlueprint::class, ['contract' => $this->draft->slug]);

        expect(lacking($this->draft))->not->toBeEmpty()->and(auditCount($this->draft))->toBe($audits);
    });

    it('leaves a live contract alone when its draft could not stay complete, and the page still opens', function () {
        $live = Contract::factory()->create(['status' => ContractStatus::Live]);
        $audits = auditCount($live);
        $versions = fn (): int => DB::table('contract_versions')->where('contract_id', $live->id)->count();
        $before = $versions();
        signedIn($this->admin);

        Livewire::test(ContractBlueprint::class, ['contract' => $live->slug])->assertOk();

        expect(auditCount($live))->toBe($audits)->and($versions())->toBe($before);
    });

    it('is only reported by the command’s dry run, and written by --apply, once', function () {
        $other = Contract::factory()->create(['status' => ContractStatus::Draft]);
        $parts = partCount($this->draft);
        $audits = auditCount($this->draft);
        $otherAudits = auditCount($other);

        Artisan::call('contracts:ensure-required-groups', ['--contract' => $this->draft->slug]);
        expect(Artisan::output())->toContain($this->draft->slug.': would add')->and(partCount($this->draft))->toBe($parts)->and(auditCount($this->draft))->toBe($audits);

        expect(Artisan::call('contracts:ensure-required-groups', ['--apply' => true, '--contract' => $this->draft->slug]))->toBe(1)
            ->and(auditCount($this->draft))->toBe($audits);

        Artisan::call('contracts:ensure-required-groups', ['--apply' => true, '--as' => $this->admin->email, '--contract' => $this->draft->slug]);
        $count = partCount($this->draft);
        expect(Artisan::output())->toContain($this->draft->slug.': added')->and(lacking($this->draft))->toBe([])->and(auditCount($this->draft))->toBeGreaterThan($audits)
            ->and(lacking($other))->not->toBeEmpty()->and(auditCount($other))->toBe($otherAudits);

        Artisan::call('contracts:ensure-required-groups', ['--apply' => true, '--as' => $this->admin->email, '--contract' => $this->draft->slug]);
        expect(Artisan::output())->toContain('nothing to add')->and(partCount($this->draft))->toBe($count);
    });

    it('never touches another contract when it ensures one', function () {
        $other = Contract::factory()->create(['status' => ContractStatus::Draft]);
        $otherAudits = auditCount($other);
        signedIn($this->admin);

        inContract($this->draft, fn () => app(RequiredFieldGroups::class)->ensure($this->admin));

        expect(lacking($this->draft))->toBe([])->and(lacking($other))->toEqual(RequiredFieldGroups::keys())->and(auditCount($other))->toBe($otherAudits);
    });
});
