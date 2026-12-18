<?php

use App\Auth\StaffPermissions;
use App\ContractEngine\BlockLibrary;
use App\ContractEngine\Blocks\BlockRegistry;
use App\ContractEngine\ContractParts;
use App\ContractEngine\ContractRulesRefused;
use App\Enums\ContractPartName;
use App\Enums\ContractStatus;
use App\Models\Contract;
use App\Models\ContractPart;
use App\Models\LibraryBlock;
use App\Models\LibraryBlockVersion;
use App\Support\ContractContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Lunar\Admin\Models\Staff;

beforeEach(function () {
    $this->a = Contract::factory()->create(['name' => 'Alpha', 'status' => ContractStatus::Draft]);
    $this->b = Contract::factory()->create(['name' => 'Bravo', 'status' => ContractStatus::Draft]);
    app(ContractContext::class)->set($this->a);
    $this->by = builderStaff();
    $this->librarian = staffWith(['ViewAny:Contract', 'Update:Contract', 'Manage:BlockLibrary']);
    $this->library = app(BlockLibrary::class);
});

function copyIn(LibraryBlock $library, ContractPartName $part, Staff $by, ?int $version = null, ?string $loaded = null): ContractPart
{
    return asStaff($by, fn () => app(BlockLibrary::class)->addToPart($library, $part, $by, $loaded ?? app(ContractParts::class)->token($part), $version));
}

function libraryBlock(Staff $by, ?array $fields = null, string $name = 'Cost centre'): LibraryBlock
{
    $block = LibraryBlock::factory()->create(['name' => $name]);
    $versionFields = $fields ?? [['label' => 'Code', 'type' => 'text', 'required' => true, 'filled_by' => 'orderer', 'shows_on' => ['order_form'], 'choices' => []]];
    LibraryBlockVersion::factory()->create(['library_block_id' => $block->id, 'number' => 1, 'fields' => $versionFields, 'created_by' => $by->id]);

    return $block;
}

describe('the permission', function () {
    it('is declared in the contracts manifest and held by super admin, and by nobody else by default', function () {
        expect(StaffPermissions::names())->toContain('Manage:BlockLibrary')
            ->and(StaffPermissions::label('Manage:BlockLibrary'))->not->toBe('Manage:BlockLibrary')
            ->and(superAdmin()->can('Manage:BlockLibrary'))->toBeTrue()
            ->and($this->librarian->can('Manage:BlockLibrary'))->toBeTrue()
            ->and($this->by->can('Manage:BlockLibrary'))->toBeFalse()
            ->and(staffMember()->can('Manage:BlockLibrary'))->toBeFalse();
    });

    it('lets the holder keep a block in the library, and refuses every other role', function (callable $who, bool $allowed) {
        $block = addBlueprintBlock('invoices', 'Cost centre', null, $this->by);
        $staff = $who();

        if (! $allowed) {
            expect(fn () => asStaff($staff, fn () => $this->library->saveBack(ContractPartName::Invoices, $block['key'], $staff)))->toThrow(AuthorizationException::class)
                ->and(LibraryBlock::query()->count())->toBe(0)
                ->and(LibraryBlockVersion::query()->count())->toBe(0);

            return;
        }

        $version = asStaff($staff, fn () => $this->library->saveBack(ContractPartName::Invoices, $block['key'], $staff));
        expect($version->number)->toBe(1)->and(LibraryBlock::query()->sole()->name)->toBe('Cost centre');
    })->with([
        'library holder' => [fn () => test()->librarian, true],
        'super admin' => [fn () => superAdmin(), true],
        'contract builder without it' => [fn () => test()->by, false],
        'order desk' => [fn () => staffMember(), false],
        'holder without a one-time-code app' => [fn () => staffWith(['Manage:BlockLibrary'], ['app_authentication_secret' => null]), false],
    ]);

    it('needs the permission to see contracts too, and a contract context', function () {
        $block = addBlueprintBlock('invoices', 'Cost centre', null, $this->by);
        $only = staffWith(['Manage:BlockLibrary', 'Update:Contract']);

        expect(fn () => asStaff($only, fn () => $this->library->saveBack(ContractPartName::Invoices, $block['key'], $only)))->toThrow(AuthorizationException::class);

        app(ContractContext::class)->clear();
        expect(fn () => asStaff($this->librarian, fn () => $this->library->saveBack(ContractPartName::Invoices, $block['key'], $this->librarian)))->toThrow(AuthorizationException::class)
            ->and(LibraryBlock::query()->count())->toBe(0);
    });

    it('refuses staff who may not see the contract', function () {
        $limited = limitedStaff(['Update:Contract', 'Manage:BlockLibrary'], [$this->b]);
        $block = addBlueprintBlock('invoices', 'Cost centre', null, $this->by);

        expect(fn () => asStaff($limited, fn () => $this->library->saveBack(ContractPartName::Invoices, $block['key'], $limited)))->toThrow(AuthorizationException::class);
    });
});

describe('copy on add', function () {
    it('refuses a stale screen token, and loses no concurrent change', function () {
        $library = libraryBlock($this->by);
        $stale = app(ContractParts::class)->token(ContractPartName::Invoices);
        addBlueprintBlock('invoices', 'Added by someone else', null, $this->by);

        expect(fn () => copyIn($library, ContractPartName::Invoices, $this->by, loaded: $stale))->toThrow(ContractRulesRefused::class, 'Someone else changed')
            ->and(ContractPart::query()->sole()->blocks)->toHaveCount(1)
            ->and(ContractPart::query()->sole()->blocks[0]['data']['name'])->toBe('Added by someone else');
    });

    it('copies a library block into a part with new keys each time, and records its source', function () {
        $library = libraryBlock($this->by, [
            ['label' => 'Code', 'type' => 'text', 'required' => true, 'filled_by' => 'orderer', 'shows_on' => ['order_form'], 'choices' => []],
            ['label' => 'Level', 'type' => 'choice', 'required' => false, 'filled_by' => 'orderer', 'shows_on' => [], 'choices' => ['A']],
        ]);

        $one = copyIn($library, ContractPartName::Invoices, $this->by)->blocks[0];
        $two = copyIn($library, ContractPartName::Returns, $this->by)->blocks[0];
        $three = copyIn($library, ContractPartName::Invoices, $this->by)->blocks[1];

        expect($one['key'])->toHaveLength(26)
            ->and($one['key'])->not->toBe($two['key'])->and($one['key'])->not->toBe($three['key'])
            ->and($one['data']['fields'][0]['key'])->not->toBe($two['data']['fields'][0]['key'])
            ->and($one['data']['fields'][0]['key'])->not->toBe($three['data']['fields'][0]['key'])
            ->and($one['data']['source'])->toBe(['library_block_id' => $library->id, 'version' => 1])
            ->and(array_column($one['data']['fields'], 'label'))->toBe(['Code', 'Level'])
            ->and($one['data']['name'])->toBe('Cost centre');
    });

    it('copies the latest version unless one is named, and refuses a version that does not exist', function () {
        $library = libraryBlock($this->by);
        LibraryBlockVersion::factory()->create(['library_block_id' => $library->id, 'number' => 2, 'created_by' => $this->by->id, 'fields' => [['label' => 'Second', 'type' => 'text', 'required' => false, 'filled_by' => 'orderer', 'shows_on' => [], 'choices' => []]]]);

        $latest = copyIn($library, ContractPartName::Invoices, $this->by)->blocks[0];
        $first = copyIn($library, ContractPartName::Returns, $this->by, 1)->blocks[0];

        expect($latest['data']['source']['version'])->toBe(2)->and($latest['data']['fields'][0]['label'])->toBe('Second')
            ->and($first['data']['source']['version'])->toBe(1)->and($first['data']['fields'][0]['label'])->toBe('Code')
            ->and(fn () => copyIn($library, ContractPartName::Returns, $this->by, 9))->toThrow(ContractRulesRefused::class, 'doesn’t exist');
    });

    it('refuses a retired library block, and staff who cannot update the contract', function () {
        $retired = libraryBlock($this->by);
        $retired->forceFill(['retired_at' => now()])->save();

        expect(fn () => copyIn($retired, ContractPartName::Invoices, $this->by))->toThrow(ContractRulesRefused::class, 'retired')
            ->and(fn () => copyIn(libraryBlock($this->by), ContractPartName::Invoices, staffWith(['ViewAny:Contract'])))->toThrow(AuthorizationException::class)
            ->and(ContractPart::query()->count())->toBe(0);
    });

    it('leaves a pick list copied without choices unfinished, so publish is blocked until choices are added', function () {
        $library = libraryBlock($this->by, [['label' => 'Level', 'type' => 'choice', 'required' => false, 'filled_by' => 'orderer', 'shows_on' => [], 'choices' => []]]);
        $part = copyIn($library, ContractPartName::Invoices, $this->by);

        expect(app(BlockRegistry::class)->missing(ContractPartName::Invoices, $part->blocks))->toContain('Finish the “Cost centre” block.');
    });

    it('leaves a contract unchanged when the library block is edited afterwards', function () {
        $library = libraryBlock($this->by);
        copyIn($library, ContractPartName::Invoices, $this->by);
        $token = app(ContractParts::class)->token(ContractPartName::Invoices);
        $stored = ContractPart::query()->sole()->blocks;

        $library->forceFill(['name' => 'Renamed in library'])->save();
        LibraryBlockVersion::factory()->create(['library_block_id' => $library->id, 'number' => 2, 'created_by' => $this->by->id, 'fields' => [['label' => 'Changed', 'type' => 'date', 'required' => false, 'filled_by' => 'orderer', 'shows_on' => [], 'choices' => []]]]);

        expect(app(ContractParts::class)->token(ContractPartName::Invoices))->toBe($token)
            ->and(ContractPart::query()->sole()->blocks)->toEqual($stored)
            ->and($stored[0]['data']['name'])->toBe('Cost centre')
            ->and($stored[0]['data']['source']['version'])->toBe(1);
    });
});

describe('save back', function () {
    it('keeps names, types and Required, and strips pick-list choices and contract keys, and keeps answers by name', function () {
        $site = addBlueprintBlock('delivery', 'Site', [bpList('Name', ['Melbourne North'])], $this->librarian);
        $block = addBlueprintBlock('invoices', 'Cost centre', [
            bpField('Code', 'text', ['required' => true]),
            bpField('Centre', 'choice', ['choices' => ['Melbourne North', 'Acme Pty Ltd site']]),
            bpField('Budget', 'number', ['unit' => 'cents']),
            bpFrom('Works at', $site['key'], $site['data']['fields'][0]['key']),
        ], $this->librarian);

        $version = asStaff($this->librarian, fn () => $this->library->saveBack(ContractPartName::Invoices, $block['key'], $this->librarian));
        $fields = collect($version->fresh()->fields)->keyBy('label');

        expect($fields->keys()->all())->toBe(['Code', 'Centre', 'Budget', 'Works at'])
            ->and($fields['Works at']['from'])->toEqual(['component' => 'Site', 'field' => 'Name'])
            ->and($fields['Code']['required'])->toBeTrue()
            ->and($fields['Centre']['type'])->toBe('choice')
            ->and($fields['Centre']['choices'])->toBe([])
            ->and($fields['Budget']['unit'])->toBe('cents')
            ->and(json_encode($version->fresh()->fields))->not->toContain('Melbourne')->not->toContain('Acme')->not->toContain($site['key'])->not->toContain($site['data']['fields'][0]['key'])->not->toContain('relation')
            ->and($version->block->name)->toBe('Cost centre');
    });

    it('adds a new version to an existing library block, and refuses a retired one', function () {
        $block = addBlueprintBlock('invoices', 'Cost centre', null, $this->librarian);
        $library = LibraryBlock::factory()->create();

        $one = asStaff($this->librarian, fn () => $this->library->saveBack(ContractPartName::Invoices, $block['key'], $this->librarian, $library));
        $two = asStaff($this->librarian, fn () => $this->library->saveBack(ContractPartName::Invoices, $block['key'], $this->librarian, $library));

        expect([$one->number, $two->number])->toBe([1, 2])
            ->and($library->fresh()->name)->toBe('Cost centre');

        $library->forceFill(['retired_at' => now()])->save();
        expect(fn () => asStaff($this->librarian, fn () => $this->library->saveBack(ContractPartName::Invoices, $block['key'], $this->librarian, $library)))->toThrow(ContractRulesRefused::class, 'retired');
    });

    it('refuses a block that is not in this contract: a key from contract B', function () {
        $keyB = app(ContractContext::class)->run($this->b, fn () => addBlueprintBlock('invoices', 'B secret', null, builderStaff())['key']);

        expect(fn () => asStaff($this->librarian, fn () => $this->library->saveBack(ContractPartName::Invoices, $keyB, $this->librarian)))->toThrow(ContractRulesRefused::class, 'isn’t in this contract')
            ->and(fn () => asStaff($this->librarian, fn () => $this->library->saveBack(ContractPartName::Returns, $keyB, $this->librarian)))->toThrow(ContractRulesRefused::class)
            ->and(LibraryBlock::query()->count())->toBe(0);
    });
});

describe('answers in the library', function () {
    it('resolves an answer by name to the keys of a card already on this contract', function () {
        $sites = addBlueprintBlock('delivery', 'Sites', [bpList('Site name', ['North'])], $this->by);
        $library = libraryBlock($this->by, [
            ['label' => 'Works at', 'type' => 'choice', 'required' => false, 'filled_by' => 'orderer', 'shows_on' => [], 'choices' => [], 'from' => ['component' => 'sites', 'field' => 'SITE NAME']],
            ['label' => 'Budget', 'type' => 'number', 'required' => false, 'filled_by' => 'orderer', 'shows_on' => [], 'choices' => [], 'vary_by' => ['component' => 'Sites', 'field' => 'Site name']],
        ]);

        $block = collect(copyIn($library, ContractPartName::Invoices, $this->by)->blocks)->last();

        expect($block['data']['fields'][0]['from'])->toBe(['block' => $sites['key'], 'field' => $sites['data']['fields'][0]['key']])
            ->and($block['data']['fields'][1]['vary_by'])->toBe(['block' => $sites['key'], 'field' => $sites['data']['fields'][0]['key']]);
    });

    it('falls back to typed choices and the same for everyone when the card is not on this contract', function () {
        $library = libraryBlock($this->by, [
            ['label' => 'Works at', 'type' => 'choice', 'required' => false, 'filled_by' => 'orderer', 'shows_on' => [], 'choices' => [], 'from' => ['component' => 'Sites', 'field' => 'Site name']],
            ['label' => 'Budget', 'type' => 'number', 'required' => false, 'filled_by' => 'orderer', 'shows_on' => [], 'choices' => [], 'vary_by' => ['component' => 'Sites', 'field' => 'Site name']],
        ]);

        $block = collect(copyIn($library, ContractPartName::Invoices, $this->by)->blocks)->last();

        expect($block['data']['fields'][0])->not->toHaveKey('from')->and($block['data']['fields'][1])->not->toHaveKey('vary_by');
    });

    it('never resolves a name to a card of another contract', function () {
        app(ContractContext::class)->run($this->b, fn () => addBlueprintBlock('delivery', 'Sites', [bpList('Site name')], builderStaff()));
        $library = libraryBlock($this->by, [['label' => 'Works at', 'type' => 'choice', 'required' => false, 'filled_by' => 'orderer', 'shows_on' => [], 'choices' => [], 'from' => ['component' => 'Sites', 'field' => 'Site name']]]);

        $block = collect(copyIn($library, ContractPartName::Invoices, $this->by)->blocks)->last();

        expect($block['data']['fields'][0])->not->toHaveKey('from');
    });

    it('does not let a library field smuggle in a built-in field or a component', function () {
        $library = libraryBlock($this->by, [['label' => 'Items', 'type' => 'number', 'required' => false, 'filled_by' => 'orderer', 'shows_on' => [], 'choices' => [], 'engine' => 'items_per_year']]);

        $block = collect(copyIn($library, ContractPartName::Invoices, $this->by)->blocks)->last();

        expect($block['data']['fields'][0])->not->toHaveKey('engine')->and($block['data'])->not->toHaveKey('component');
    });

    it('saves a ready-made card back with only the fields added to it, remembers its component, and keeps built-in fields out', function () {
        $card = addComponent('staff_details', $this->by);
        $stored = $card;
        $stored['data']['fields'][] = bpField('Badge number');
        saveBlueprintPart('people_accounts', collect(ContractPart::query()->where('part', 'people_accounts')->sole()->blocks)->map(fn (array $block): array => $block['key'] === $card['key'] ? $stored : $block)->all(), $this->by);

        $version = asStaff($this->librarian, fn () => $this->library->saveBack(ContractPartName::PeopleAccounts, $card['key'], $this->librarian));

        expect(array_column($version->fresh()->fields, 'label'))->toBe(['Badge number'])
            ->and($version->block->component)->toBe('staff_details')
            ->and(json_encode($version->fresh()->fields))->not->toContain('engine')->not->toContain('own');

        // A new version of that library row must come from the same component.
        $other = addBlueprintBlock('invoices', 'Plain', null, $this->by);
        expect(fn () => asStaff($this->librarian, fn () => $this->library->saveBack(ContractPartName::Invoices, $other['key'], $this->librarian, $version->block)))->toThrow(ContractRulesRefused::class, 'different component');
    });

    it('stores an answer by name and never by key when a card is saved back', function () {
        $sites = addBlueprintBlock('delivery', 'Sites', [bpList('Site name', ['Secret site'])], $this->by);
        $block = addBlueprintBlock('invoices', 'Person', [bpVary('Budget', $sites['key'], $sites['data']['fields'][0]['key'])], $this->librarian);

        $version = asStaff($this->librarian, fn () => $this->library->saveBack(ContractPartName::Invoices, $block['key'], $this->librarian));

        expect($version->fresh()->fields[0]['vary_by'])->toEqual(['component' => 'Sites', 'field' => 'Site name'])
            ->and(json_encode($version->fresh()->fields))->not->toContain($sites['key'])->not->toContain('Secret site');
    });
});

describe('library tables', function () {
    it('refuses to change or delete a version, in the model and at the database', function (string $statement) {
        $library = libraryBlock($this->by);
        $version = $library->versions()->sole();

        expect(fn () => $version->forceFill(['number' => 9])->save())->toThrow(LogicException::class, 'can’t be changed')
            ->and(fn () => $version->delete())->toThrow(LogicException::class, 'can’t be deleted');

        expect(fn () => DB::transaction(fn () => match ($statement) {
            'update' => DB::table('library_block_versions')->where('id', $version->id)->update(['number' => 9]),
            'delete' => DB::table('library_block_versions')->where('id', $version->id)->delete(),
            'truncate' => DB::table('library_block_versions')->truncate(),
        }))->toThrow(QueryException::class, 'append-only');

        expect(DB::table('library_block_versions')->where('id', $version->id)->value('number'))->toBe(1);
    })->with(['update', 'delete', 'truncate']);

    it('gives the app database role no UPDATE, DELETE or TRUNCATE on versions', function () {
        $role = config('audit.app_role');

        if (! is_string($role) || $role === '' || DB::table('pg_roles')->where('rolname', $role)->doesntExist()) {
            $this->markTestSkipped('No app database role configured.');
        }

        foreach (['UPDATE', 'DELETE', 'TRUNCATE'] as $privilege) {
            expect(DB::table('information_schema.role_table_grants')->where('grantee', $role)->where('table_name', 'library_block_versions')->where('privilege_type', $privilege)->exists())->toBeFalse();
        }
    });

    it('retires a library block and never deletes it', function () {
        $library = libraryBlock($this->by);

        expect(fn () => $library->delete())->toThrow(LogicException::class, 'Retire it');

        $library->forceFill(['retired_at' => now()])->save();
        expect($library->fresh()->retired_at)->not->toBeNull()->and(LibraryBlock::query()->count())->toBe(1)
            ->and(fn () => DB::transaction(fn () => DB::table('library_block_versions')->where('library_block_id', $library->id)->delete()))->toThrow(QueryException::class, 'append-only');
    });

    it('refuses a version number below 1 at the database', function () {
        $library = LibraryBlock::factory()->create();

        expect(fn () => DB::transaction(fn () => DB::table('library_block_versions')->insert(['library_block_id' => $library->id, 'number' => 0, 'fields' => '[]', 'created_by' => $this->by->id, 'created_at' => now()])))->toThrow(QueryException::class, 'library_block_versions_number');
    });

    it('requires one number per block', function () {
        $library = libraryBlock($this->by);

        expect(fn () => LibraryBlockVersion::factory()->create(['library_block_id' => $library->id, 'number' => 1, 'created_by' => $this->by->id]))->toThrow(QueryException::class);
    });

    it('audits the library block and its versions, with no contract', function () {
        $library = libraryBlock($this->by);
        $library->forceFill(['name' => 'Renamed'])->save();

        $block = DB::table('audits')->where('auditable_type', $library->getMorphClass())->orderBy('id')->get();
        $version = DB::table('audits')->where('auditable_type', (new LibraryBlockVersion)->getMorphClass())->sole();

        expect($block->pluck('event')->all())->toBe(['created', 'updated'])
            ->and(json_decode($block[1]->old_values, true)['name'])->toBe('Cost centre')->and(json_decode($block[1]->new_values, true)['name'])->toBe('Renamed')
            ->and($block->pluck('contract_id')->filter()->all())->toBe([])
            ->and($version->event)->toBe('created')->and($version->contract_id)->toBeNull();
    });

    it('uses explicit fillable lists', function () {
        expect((new LibraryBlock)->getFillable())->toBe(['name', 'slug', 'icon', 'component', 'retired_at'])
            ->and((new LibraryBlockVersion)->getFillable())->toBe(['library_block_id', 'number', 'fields', 'created_by']);
    });
});
