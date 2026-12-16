<?php

use App\Auth\StaffPermissions;
use App\Auth\StaffRoles;
use App\Lunar\Models\CustomerGroup;
use App\Lunar\Models\ProductVariant;
use App\Models\Audit;
use App\Models\Contract;
use App\Models\Permission;
use App\Models\Role;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Lunar\Models\Language;

it('installs the Lunar staff schema, and migrations seed no roles or permissions (Lunar\'s base roles are retired)', function () {
    expect(Schema::getColumnListing('lunar_staff'))->toEqualCanonicalizing([
        'id', 'admin', 'first_name', 'last_name', 'email', 'email_verified_at', 'password', 'remember_token',
        'created_at', 'updated_at', 'deleted_at', 'app_authentication_secret', 'app_authentication_recovery_codes',
        'activated_at', 'deactivated_at', 'session_version', 'contracts_limited',
    ])->and(Role::query()->count())->toBe(0)
        ->and(Permission::query()->count())->toBe(0)
        ->and(DB::table('lunar_staff')->count())->toBe(0)
        ->and(DB::table('model_has_roles')->count())->toBe(0)
        ->and(DB::table('model_has_permissions')->count())->toBe(0);
});

it('preserves seeded staff roles and catalogue values when migrations are repeated', function () {
    app(StaffRoles::class)->seedRoles();
    $grants = fn () => DB::table('role_has_permissions')->orderBy('role_id')->orderBy('permission_id')->get()->toJson();
    $before = $grants();
    Language::factory()->create(['code' => 'en', 'default' => true]);
    $variant = ProductVariant::factory()->create(['weight_unit' => null]);

    expect(Artisan::call('migrate', ['--force' => true]))->toBe(0)
        ->and($grants())->toBe($before)
        ->and($variant->fresh()->weight_unit)->toBeNull()
        ->and(Role::query()->pluck('name')->all())->toEqualCanonicalizing([Role::SUPER_ADMIN, ...array_keys(StaffRoles::TEMPLATES)])
        ->and(Permission::query()->pluck('name')->all())->toEqualCanonicalizing(StaffPermissions::names())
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
            // The schema is the old one, without the client name column the factory fills today.
            $contract = Contract::factory()->make(['name' => 'Existing contract']);
            $contract->offsetUnset('client_name');
            $contract->save();

            // The optional web authorization schema can predate Lunar. Its vendor migration must keep it.
            $permissions = require base_path('vendor/lunarphp/lunar/database/migrations/2023_05_31_100000_create_permission_tables.php');
            $permissions->up();
            // Existing rows, written as data: the app's models refuse web-guard grants since Task 4A.
            $roleId = DB::table('roles')->insertGetId(['name' => 'existing-role', 'guard_name' => 'web']);
            $permissionId = DB::table('permissions')->insertGetId(['name' => 'existing-permission', 'guard_name' => 'web']);
            DB::table('role_has_permissions')->insert(['role_id' => $roleId, 'permission_id' => $permissionId]);

            expect(Artisan::call('migrate', ['--force' => true]))->toBe(0)
                ->and(DB::table('role_has_permissions')->where('role_id', $roleId)->value('permission_id'))->toBe($permissionId)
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
