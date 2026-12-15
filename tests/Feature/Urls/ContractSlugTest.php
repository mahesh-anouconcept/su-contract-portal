<?php

use App\Auth\StaffContracts;
use App\Models\Audit;
use App\Models\Contract;
use App\Support\ContractSlug;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

describe('contract slugs', function () {
    it('is made from the name when a contract is created', function () {
        expect(Contract::factory()->create(['name' => 'Harbour Hotels 2027'])->slug)->toBe('harbour-hotels-2027');
    });

    it('is unique, even for the same name', function () {
        $first = Contract::factory()->create(['name' => 'Harbour Hotels']);
        // Labels are unique, so the names differ; they still make the same slug.
        $second = Contract::factory()->create(['name' => 'Harbour  Hotels']);
        $third = Contract::factory()->create(['name' => 'Harbour-Hotels']);

        expect([$first->slug, $second->slug, $third->slug])->toBe(['harbour-hotels', 'harbour-hotels-2', 'harbour-hotels-3']);
    });

    it('always holds a letter, so it is never mistaken for an old id', function () {
        expect(ContractSlug::make('2027', fn () => false))->toBe('contract-2027')
            ->and(ContractSlug::make('!!!', fn () => false))->toBe('contract')
            ->and(ContractSlug::make(str_repeat('a', 200), fn () => false))->toHaveLength(ContractSlug::MAX_LENGTH);
    });

    it('retries once with the next free suffix when two contracts pick the same slug at once', function () {
        Contract::factory()->create(['name' => 'Race Co']);

        // The second contract chose "race-co" before the first was saved: the unique index refuses it.
        $second = new Contract(['name' => 'Race  Co', 'status' => 'draft']);
        $second->forceFill(['slug' => 'race-co']);
        $second->save();

        expect($second->slug)->toBe('race-co-2')->and(Contract::query()->where('slug', 'race-co-2')->count())->toBe(1);
    });

    it('stays the same when the contract is renamed', function () {
        $contract = Contract::factory()->create(['name' => 'Old Name']);
        $contract->update(['name' => 'New Name']);

        expect($contract->fresh()->slug)->toBe('old-name');
    });

    it('is refused by the database when it repeats or is badly formed', function (string $slug) {
        Contract::factory()->create(['name' => 'Taken']);

        expect(fn () => DB::table('contracts')->where('slug', 'taken')->update(['slug' => $slug]))->toThrow(QueryException::class);
    })->with(['12345', 'Upper-Case', 'double--hyphen', '-lead']);

    it('is back-filled for existing contracts by the migration', function () {
        $a = Contract::factory()->create(['name' => 'Alpha Co']);
        $b = Contract::factory()->create(['name' => 'Alpha  Co']);

        DB::statement('alter table contracts drop constraint contracts_slug_format');
        Schema::table('contracts', function ($table) {
            $table->dropUnique(['slug']);
            $table->dropColumn('slug');
        });

        $migration = require database_path('migrations/2026_12_17_090000_add_slug_to_contracts.php');
        $migration->up();

        foreach ([$a, $b] as $contract) {
            $row = Audit::query()->withoutGlobalScopes()->where('auditable_type', $contract->getMorphClass())->where('auditable_id', $contract->id)->where('event', 'slug_backfilled')->sole();
            expect($row->old_values)->toBe(['slug' => null])
                ->and($row->new_values)->toBe(['slug' => DB::table('contracts')->where('id', $contract->id)->value('slug')])
                ->and((int) $row->contract_id)->toBe($contract->id);
        }

        expect(DB::table('contracts')->where('id', $a->id)->value('slug'))->toBe('alpha-co')
            ->and(DB::table('contracts')->where('id', $b->id)->value('slug'))->toBe('alpha-co-2');
    });

    it('finds a contract by slug only among the contracts the person may see', function () {
        $a = Contract::factory()->create(['name' => 'Alpha']);
        $b = Contract::factory()->create(['name' => 'Bravo']);
        signedIn(limitedStaff(['ViewAny:Contract'], [$a]));

        expect(StaffContracts::findBySlug('alpha')?->id)->toBe($a->id)
            ->and(StaffContracts::findBySlug('bravo'))->toBeNull()
            ->and(StaffContracts::findBySlug('12'))->toBeNull()
            ->and(StaffContracts::slugs())->toBe([$a->id => 'alpha']);
    });
});
