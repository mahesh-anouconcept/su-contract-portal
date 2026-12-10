<?php

use App\Lunar\Models\CustomerGroup;
use App\Models\Audit;
use App\Models\Contract;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Lunar\Models\Language;
use Lunar\Models\ProductVariant;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

it('installs the Lunar staff schema and only the expected roles and permissions', function () {
    expect(Schema::getColumnListing('lunar_staff'))->toEqualCanonicalizing([
        'id', 'admin', 'first_name', 'last_name', 'email', 'email_verified_at', 'password', 'remember_token',
        'created_at', 'updated_at', 'deleted_at', 'app_authentication_secret', 'app_authentication_recovery_codes',
        'activated_at',
    ])->and(Role::query()->where('guard_name', 'staff')->pluck('name')->all())->toEqualCanonicalizing(['admin', 'staff'])
        ->and(Permission::query()->where('guard_name', 'staff')->pluck('name')->all())->toEqualCanonicalizing([
            'settings', 'settings:core', 'settings:manage-staff', 'settings:manage-attributes',
            'catalog:manage-products', 'catalog:manage-collections', 'sales:manage-orders', 'sales:manage-customers',
            'sales:manage-discounts',
        ])->and(DB::table('lunar_staff')->count())->toBe(0)
        ->and(DB::table('model_has_roles')->count())->toBe(0)
        ->and(DB::table('model_has_permissions')->count())->toBe(0);
});

it('preserves existing web grants and catalogue values when migrations are repeated', function () {
    $role = Role::create(['name' => 'client-manager', 'guard_name' => 'web']);
    $permission = Permission::create(['name' => 'catalogue:manage-products', 'guard_name' => 'web']);
    $role->givePermissionTo($permission);
    Language::factory()->create(['code' => 'en', 'default' => true]);
    $variant = ProductVariant::factory()->create(['weight_unit' => null]);

    expect(Artisan::call('migrate', ['--force' => true]))->toBe(0)
        ->and($role->permissions()->sole()->name)->toBe('catalogue:manage-products')
        ->and($variant->fresh()->weight_unit)->toBeNull()
        ->and(Role::query()->where('guard_name', 'staff')->count())->toBe(2)
        ->and(Permission::query()->where('guard_name', 'staff')->count())->toBe(9)
        ->and(DB::table('lunar_staff')->count())->toBe(0);
});

it('upgrades an existing Task 5 database and preserves pre-existing web grants', function () {
    config(['database.connections.catalogue_upgrade' => array_replace(
        config('database.connections.pgsql'),
        ['search_path' => 'catalogue_upgrade'],
    )]);

    DB::usingConnection('catalogue_upgrade', function () {
        DB::beginTransaction();

        try {
            DB::statement('create schema catalogue_upgrade');
            $baseline = array_values(array_filter(
                glob(database_path('migrations/*.php')),
                fn (string $path): bool => basename($path) <= '2026_12_09_080300_make_audits_append_only.php',
            ));

            expect(Artisan::call('migrate', ['--realpath' => true, '--path' => $baseline, '--force' => true]))->toBe(0);
            $contract = Contract::factory()->create(['name' => 'Existing contract']);

            // The optional web authorization schema can predate Lunar. Its vendor migration must keep it.
            $permissions = require base_path('vendor/lunarphp/lunar/database/migrations/2023_05_31_100000_create_permission_tables.php');
            $permissions->up();
            $role = Role::create(['name' => 'existing-role', 'guard_name' => 'web']);
            $permission = Permission::create(['name' => 'existing-permission', 'guard_name' => 'web']);
            $role->givePermissionTo($permission);

            expect(Artisan::call('migrate', ['--force' => true]))->toBe(0)
                ->and($role->permissions()->sole()->id)->toBe($permission->id)
                ->and($contract->fresh()->name)->toBe('Existing contract')
                ->and(inContract($contract, fn () => CustomerGroup::query()->sole()->name))->toBe('Existing contract')
                ->and(Schema::hasColumns('lunar_prices', ['contract_id', 'customer_group_id']))->toBeTrue()
                ->and(DB::table('lunar_staff')->count())->toBe(0)
                ->and(Artisan::call('audit:verify'))->toBe(0);
        } finally {
            DB::rollBack();
            DB::disconnect();
        }
    });
});

it('provisions one audited group for each new catalogue contract', function () {
    $contract = Contract::factory()->create(['name' => 'New contract']);

    inContract($contract, function () {
        $group = CustomerGroup::query()->sole();
        expect($group->name)->toBe('New contract')
            ->and(Audit::query()->where('auditable_type', $group->getMorphClass())
                ->where('auditable_id', $group->id)->sole()->event)->toBe('created');
    });
});
