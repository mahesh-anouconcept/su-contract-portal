<?php

use App\Auth\ClientPermissions as P;
use App\Enums\ContractStatus;
use App\Filament\Client\Pages\TeamOrders;
use App\Filament\Exports\TeamOrderExporter;
use App\Jobs\Middleware\WithExportContext;
use App\Models\Membership;
use App\Models\OrderDetail;
use App\Support\ContractContext;
use Filament\Actions\Exports\Models\Export;
use Filament\Actions\Testing\TestAction;
use Livewire\Livewire;

beforeEach(function () {
    $this->w = shopWorld();
    giveAddress($this->w['west']);
    usePanel('portal');
    grantClientPermissions($this->w['branchAdminRole'], [P::VIEW_ORDERS, P::ORDER_FOR_OTHERS]);
    $this->east = placeShopOrder($this->w['eastUser'], $this->w['eastUser'], $this->w['tops'], 1);
    $this->eastCap = placeShopOrder($this->w['eastUser'], $this->w['eastUser'], $this->w['cap'], 2);
    $this->own = placeShopOrder($this->w['eastAdmin'], $this->w['eastAdmin'], $this->w['tops'], 1);
    $this->westOrder = placeShopOrder($this->w['westUser'], $this->w['westUser'], $this->w['tops'], 1);
    $this->westAdminOrder = placeShopOrder($this->w['westAdmin'], $this->w['westAdmin'], $this->w['tops'], 1);
    $this->theirs = shopWorld();
    $this->theirOrder = placeShopOrder($this->theirs['eastUser'], $this->theirs['eastUser'], $this->theirs['tops'], 1);
    app(ContractContext::class)->set($this->w['contract']);
});

function exportColumns(): array
{
    return collect(TeamOrderExporter::getColumns())->mapWithKeys(fn ($c) => [$c->getName() => ['isEnabled' => true, 'label' => $c->getLabel()]])->all();
}

function exportedRows(): array
{
    $export = Export::query()->latest('id')->firstOrFail();
    $disk = $export->getFileDisk();
    $csv = collect($disk->files($export->getFileDirectory()))->sortBy(fn (string $file): string => str_ends_with($file, 'headers.csv') ? '0' : $file)->map(fn (string $file): string => (string) $disk->get($file))->implode('');
    $csv = ltrim($csv, "\xEF\xBB\xBF");

    return array_values(array_filter(array_map('str_getcsv', explode("\n", trim((string) $csv)))));
}

describe('the team orders list', function () {
    it('shows orders of people below me in my branch, and not my own, a peer branch, a higher level or another contract', function () {
        actAs($this->w['eastAdmin']);

        Livewire::test(TeamOrders::class)
            ->assertCanSeeTableRecords([$this->east, $this->eastCap])
            ->assertCanNotSeeTableRecords([$this->own, $this->westOrder, $this->westAdminOrder]);
    });

    it('shows the main admin every branch of the contract and nothing from another', function () {
        actAs($this->w['owner']);
        $ids = [$this->east->id, $this->eastCap->id, $this->own->id, $this->westOrder->id, $this->westAdminOrder->id];

        Livewire::test(TeamOrders::class)->assertCanSeeTableRecords(OrderDetail::query()->whereKey($ids)->get())
            ->assertCountTableRecords(5);
    });

    it('filters by person, branch, status and date', function () {
        actAs($this->w['owner']);

        Livewire::test(TeamOrders::class)
            ->filterTable('person', $this->w['westUser']->id)->assertCountTableRecords(1)
            ->resetTableFilters()->filterTable('branch', $this->w['east']->id)->assertCountTableRecords(3)
            ->resetTableFilters()->filterTable('state', 'draft')->assertCountTableRecords(0)
            ->resetTableFilters()->filterTable('dates', ['from' => now('Australia/Sydney')->addDay()->toDateString(), 'until' => null])->assertCountTableRecords(0)
            ->resetTableFilters()->filterTable('dates', ['from' => now('Australia/Sydney')->subDay()->toDateString(), 'until' => now('Australia/Sydney')->toDateString()])->assertCountTableRecords(5);
    });

    it('refuses the page to someone without “See their team’s orders”', function () {
        foreach (['eastUser', 'westUser'] as $who) {
            actAs($this->w[$who]);
            Livewire::test(TeamOrders::class)->assertForbidden();
        }
    });

    it('opens the view of a visible order and refuses a crafted view of any other', function () {
        actAs($this->w['eastAdmin']);
        Livewire::test(TeamOrders::class)->mountTableAction('view', $this->east)->assertHasNoErrors();

        foreach ([$this->westOrder, $this->own, $this->westAdminOrder] as $other) {
            assertTableActionRefused(TeamOrders::class, 'view', $other);
        }
    });
});

describe('the export', function () {
    it('exports exactly the rows the list shows, with the filters applied', function () {
        actAs($this->w['eastAdmin']);

        Livewire::test(TeamOrders::class)
            ->callAction(TestAction::make('export')->table(), data: ['columnMap' => exportColumns()])
            ->assertHasNoActionErrors();

        $rows = exportedRows();
        $ids = array_column(array_slice($rows, 1), 0);
        expect($rows[0][0])->toBe('Order')
            ->and($ids)->toHaveCount(2)->and($ids)->toContain((string) $this->east->order_id, (string) $this->eastCap->order_id)
            ->and(json_encode($rows))->not->toContain((string) $this->w['westUser']->user->name);
    });

    it('exports a peer branch’s admin only their own branch, never the other', function () {
        grantClientPermissions($this->w['branchAdminRole'], [P::VIEW_ORDERS]);
        actAs($this->w['westAdmin']);

        Livewire::test(TeamOrders::class)->callAction(TestAction::make('export')->table(), data: ['columnMap' => exportColumns()]);

        $ids = array_column(array_slice(exportedRows(), 1), 0);
        expect($ids)->toBe([(string) $this->westOrder->order_id]);
    });

    it('keeps a name that starts like a formula from running in a spreadsheet', function () {
        expect(TeamOrderExporter::safe('=HYPERLINK("x")'))->toBe("'=HYPERLINK(\"x\")")
            ->and(TeamOrderExporter::safe('Sam Smith'))->toBe('Sam Smith')
            ->and(TeamOrderExporter::safe(null))->toBe('');
    });

    it('lets the export job run only inside its contract, for a person who still has access', function () {
        $job = fn (int $userId) => new class($userId)
        {
            public bool $failed = false;

            public function __construct(private int $userId) {}

            public function getExport(): object
            {
                return (object) ['user_id' => $this->userId];
            }

            public function fail(mixed $e = null): void
            {
                $this->failed = true;
            }
        };
        $seen = null;
        $next = function () use (&$seen): string {
            $seen = app(ContractContext::class)->id();

            return 'ran';
        };
        $run = fn ($j, $contractId) => (new WithExportContext($contractId, P::VIEW_ORDERS))->handle($j, $next);
        app(ContractContext::class)->clear();

        $allowed = $job($this->w['eastAdmin']->user_id);
        expect($run($allowed, $this->w['contract']->id))->toBe('ran')->and($seen)->toBe($this->w['contract']->id)->and($allowed->failed)->toBeFalse()
            ->and(app(ContractContext::class)->has())->toBeFalse();

        $seen = null;
        $lowly = $job($this->w['eastUser']->user_id); // no “See their team’s orders”
        expect($run($lowly, $this->w['contract']->id))->toBeNull()->and($lowly->failed)->toBeTrue()->and($seen)->toBeNull();

        $stranger = $job($this->theirs['eastAdmin']->user_id); // a member of another contract, run against this one
        expect($run($stranger, $this->w['contract']->id))->toBeNull()->and($stranger->failed)->toBeTrue();

        inContract($this->w['contract'], fn () => $this->w['eastAdmin']->forceFill(['deactivated_at' => now()])->save());
        $gone = $job($this->w['eastAdmin']->user_id);
        expect($run($gone, $this->w['contract']->id))->toBeNull()->and($gone->failed)->toBeTrue();

        $missing = $job($this->w['eastAdmin']->user_id);
        expect($run($missing, 999999))->toBeNull()->and($missing->failed)->toBeTrue();
    });
});

describe('downloading an export', function () {
    beforeEach(function () {
        grantClientPermissions($this->w['branchAdminRole'], [P::VIEW_ORDERS]);
        $this->exportOf = fn (Membership $member): Export => Export::query()->create([
            'file_disk' => 'local', 'file_name' => 'orders', 'exporter' => TeamOrderExporter::class,
            'total_rows' => 1, 'user_id' => $member->user_id,
        ]);
        $this->download = fn (Export $export, Membership $as) => $this->actingAs($as->user, 'web')
            ->get(route('filament.exports.download', ['export' => $export, 'format' => 'csv']));
    });

    it('lets the owner of the export download it', function () {
        $export = ($this->exportOf)($this->w['eastAdmin']);

        expect(Gate::forUser($this->w['eastAdmin']->user)->allows('view', [$export]))->toBeTrue();
        expect(($this->download)($export, $this->w['eastAdmin'])->getStatusCode())->not->toBe(403);
    });

    it('refuses a deactivated member, a member who lost the permission, an archived contract and another person', function () {
        $export = ($this->exportOf)($this->w['eastAdmin']);
        $admin = $this->w['eastAdmin']->user;
        $allowed = fn (): bool => Gate::forUser($admin->fresh())->allows('view', [$export]);

        expect(Gate::forUser($this->w['westAdmin']->user)->allows('view', [$export]))->toBeFalse()
            ->and(Gate::forUser($this->w['owner']->user)->allows('view', [$export]))->toBeFalse();
        expect(($this->download)($export, $this->w['westAdmin'])->getStatusCode())->toBe(403);

        $this->w['branchAdminRole']->forceFill(['permissions' => array_values(array_diff($this->w['branchAdminRole']->permissions, [P::VIEW_ORDERS]))])->save();
        expect($allowed())->toBeFalse()
            ->and(($this->download)($export, $this->w['eastAdmin'])->getStatusCode())->toBe(403);
        grantClientPermissions($this->w['branchAdminRole'], [P::VIEW_ORDERS]);
        expect($allowed())->toBeTrue();

        $this->w['eastAdmin']->forceFill(['deactivated_at' => now()])->save();
        expect($allowed())->toBeFalse();
        $this->w['eastAdmin']->forceFill(['deactivated_at' => null])->save();

        DB::table('contracts')->where('id', $this->w['contract']->id)->update(['status' => ContractStatus::Archived->value]);
        expect($allowed())->toBeFalse();
    });
});
