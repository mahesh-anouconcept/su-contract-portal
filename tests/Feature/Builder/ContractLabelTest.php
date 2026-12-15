<?php

use App\Auth\StaffRoles;
use App\ContractEngine\ContractLabel;
use App\ContractEngine\ContractRulesRefused;
use App\Enums\ContractStatus;
use App\Filament\Staff\Pages\ContractEditor;
use App\Filament\Staff\Pages\ContractList;
use App\Models\Audit;
use App\Models\Contract;
use App\Models\ContractPart;
use App\Support\ContractContext;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
 * CB1 C3: the internal label is unique ignoring case and spaces, staff only, audited, and the slug never moves.
 * A new contract starts with its defaults and opens at group 1.
 */

beforeEach(function () {
    app(StaffRoles::class)->seedRoles();
    Filament::setCurrentPanel(Filament::getPanel('lunar'));
    $this->a = Contract::factory()->create(['name' => 'Bayside Schools · 2027', 'status' => ContractStatus::Draft]);
    $this->b = Contract::factory()->create(['name' => 'Harbour Council', 'status' => ContractStatus::Draft]);
    app(ContractContext::class)->set($this->a);
    $this->by = builderStaff();
});

function renameAs(Contract $contract, string $label, $by): Contract
{
    return asStaff($by, fn () => app(ContractLabel::class)->rename($contract, $label, $by));
}

describe('the label', function () {
    it('is unique ignoring case and spaces, and the refusal never names the other contract', function () {
        expect(app(ContractLabel::class)->isTaken('  harbour   council '))->toBeTrue()
            ->and(app(ContractLabel::class)->isTaken('Harbour Council', $this->b->id))->toBeFalse()
            ->and(app(ContractLabel::class)->isTaken('Harbour'))->toBeFalse()
            ->and(app(ContractLabel::class)->isTaken('%'))->toBeFalse();

        try {
            renameAs($this->a, 'HARBOUR COUNCIL', $this->by);
            $this->fail('A taken label should be refused.');
        } catch (ContractRulesRefused $refused) {
            expect($refused->getMessage())->toBe(ContractLabel::TAKEN)->not->toContain('Harbour');
        }

        expect($this->a->fresh()->name)->toBe('Bayside Schools · 2027');
    });

    it('is refused by the database too when two contracts are written at once', function () {
        expect(fn () => DB::table('contracts')->insert(['name' => 'harbour council', 'slug' => 'other', 'status' => 'draft', 'created_at' => now(), 'updated_at' => now()]))
            ->toThrow(QueryException::class);
    });

    it('renames, audits the change before and after, and leaves the slug alone', function () {
        $slug = $this->a->slug;
        renameAs($this->a, '  Bayside   Schools 2028 ', $this->by);

        $audit = Audit::query()->where('auditable_type', $this->a->getMorphClass())->where('event', 'updated')->latest('id')->firstOrFail();
        expect($this->a->fresh()->name)->toBe('Bayside Schools 2028')->and($this->a->fresh()->slug)->toBe($slug)
            ->and($audit->old_values['name'])->toBe('Bayside Schools · 2027')->and($audit->new_values['name'])->toBe('Bayside Schools 2028');
    });

    it('refuses an empty label, an archived contract and staff without Update contracts', function () {
        expect(fn () => renameAs($this->a, '   ', $this->by))->toThrow(ContractRulesRefused::class)
            ->and(fn () => renameAs($this->a, 'New label', staffWith(['ViewAny:Contract'])))->toThrow(AuthorizationException::class);

        $this->a->forceFill(['status' => ContractStatus::Archived])->save();
        expect(fn () => renameAs($this->a, 'New label', $this->by))->toThrow(ContractRulesRefused::class, 'archived');
    });

    it('refuses a contract that is not the open one', function () {
        expect(fn () => renameAs($this->b, 'Anything else', $this->by))->toThrow(ContractRulesRefused::class);
    });

    it('lets two contracts made at once with the same slug both be saved, inside one transaction', function () {
        DB::transaction(function () {
            foreach (['Twin one', 'Twin two'] as $name) {
                $contract = new Contract(['name' => $name, 'status' => ContractStatus::Draft]);
                $contract->setAttribute('slug', 'twin');
                $contract->save();
            }
        });

        expect(Contract::query()->whereIn('name', ['Twin one', 'Twin two'])->pluck('slug')->unique()->count())->toBe(2);
    });
});

describe('the migration', function () {
    it('renames duplicates in id order with an audit row each, then adds the index', function () {
        DB::statement('drop index contracts_name_lower_unique');
        DB::table('contracts')->insert([
            ['name' => 'Dup Co', 'slug' => 'dup-one', 'status' => 'live', 'created_at' => now(), 'updated_at' => now()],
            ['name' => ' dup  co', 'slug' => 'dup-two', 'status' => 'live', 'created_at' => now(), 'updated_at' => now()],
            ['name' => 'DUP CO', 'slug' => 'dup-three', 'status' => 'archived', 'created_at' => now(), 'updated_at' => now()],
        ]);

        (require database_path('migrations/2026_12_28_090000_make_contract_labels_unique.php'))->up();

        expect(Contract::query()->whereIn('slug', ['dup-one', 'dup-two', 'dup-three'])->orderBy('id')->pluck('name')->all())->toBe(['Dup Co', 'dup co (2)', 'DUP CO (3)'])
            ->and(DB::table('audits')->where('auditable_type', (new Contract)->getMorphClass())->where('event', 'updated')->count())->toBeGreaterThanOrEqual(2)
            ->and(fn () => DB::table('contracts')->insert(['name' => 'DUP co', 'slug' => 'dup-four', 'status' => 'live', 'created_at' => now(), 'updated_at' => now()]))->toThrow(QueryException::class);
    });
});

describe('creating a contract', function () {
    it('asks for a legal name and a label, seeds the defaults and opens group 1', function () {
        signedIn(staffWith(['ViewAny:Contract', 'Create:Contract', 'Update:Contract']));

        Livewire::test(ContractList::class)->callAction('create', ['client_name' => 'Coastal Care Health Pty Ltd', 'name' => 'Coastal Care 2027'])
            ->assertRedirect(ContractEditor::getUrl(['contract' => 'coastal-care-2027', 'group' => 'client']));

        $made = Contract::query()->where('name', 'Coastal Care 2027')->firstOrFail();
        app(ContractContext::class)->set($made);
        $blocks = ContractPart::query()->get()->keyBy(fn ($part) => $part->part->value);

        expect($made->status)->toBe(ContractStatus::Draft)->and($made->client_name)->toBe('Coastal Care Health Pty Ltd')
            ->and(collect($blocks['basic_info']->blocks)->firstWhere('type', 'client_details')['data']['client_name'])->toBe('Coastal Care Health Pty Ltd')
            ->and(collect($blocks['basic_info']->blocks)->firstWhere('type', 'help_contact')['data']['use_business_details'])->toBeTrue()
            ->and($blocks['invoices']->blocks[0]['data']['billing_cycle_days'])->toBe(30)
            ->and($blocks['invoices']->blocks[0]['data']['recipient_email'] ?? null)->toBeNull()->and($blocks['invoices']->blocks[0]['data']['payment_terms_days'] ?? null)->toBeNull();
    });

    it('refuses a taken label with the generic message and creates nothing', function () {
        signedIn(staffWith(['ViewAny:Contract', 'Create:Contract']));
        $count = Contract::query()->count();

        Livewire::test(ContractList::class)->callAction('create', ['client_name' => 'Someone', 'name' => 'harbour council'])->assertHasActionErrors(['name']);

        expect(Contract::query()->count())->toBe($count);
    });

    it('refuses staff without Create contracts', function () {
        signedIn(staffWith(['ViewAny:Contract']));

        Livewire::test(ContractList::class)->assertActionHidden('create');
    });
});
