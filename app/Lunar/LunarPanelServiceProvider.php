<?php

namespace App\Lunar;

use App\Lunar\Console\MakePanelUser;
use App\Lunar\Http\DenyLunarPanelAccess;
use Filament\Commands\MakeUserCommand;
use Filament\Panel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Database\Events\NoPendingMigrations;
use Illuminate\Foundation\Http\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use LogicException;
use Lunar\Admin\LunarPanelProvider;
use Lunar\Admin\Support\Facades\LunarAccessControl;
use Lunar\Admin\Support\Facades\LunarPanel;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

final class LunarPanelServiceProvider extends LunarPanelProvider
{
    public function register(): void
    {
        parent::register();

        $this->app->bind(MakeUserCommand::class, MakePanelUser::class);

        LunarPanel::panel(fn (Panel $panel): Panel => $panel
            ->login(null)
            ->profile(null)
            ->authMiddleware(['can:access-lunar-staff-panel'], isPersistent: true)
            ->middleware([DenyLunarPanelAccess::class], isPersistent: true))
            ->register();
    }

    public function boot(): void
    {
        parent::boot();

        $this->callAfterResolving(HttpKernel::class, function (Kernel $kernel): void {
            $kernel->prependToMiddlewarePriority(DenyLunarPanelAccess::class);
        });
    }

    /** @param array<class-string> $commands */
    public function commands($commands): void
    {
        // The vendor provider only registers lunar:create-admin.
    }

    /** Abilities that must never be granted by a stored permission until tasks 3 and 4 open the panel. */
    public const RESERVED_ABILITIES = ['access-lunar-staff-panel', 'write-lunar-catalogue'];

    protected function registerPermissionManifest(): void
    {
        Gate::define('access-lunar-staff-panel', static fn (): bool => false);

        // Spatie's Gate::before grants any ability named by a stored permission, which would
        // override the definition above. Refuse to store a permission with a reserved name.
        Permission::saving(static function (Permission $permission): void {
            if (in_array($permission->name, self::RESERVED_ABILITIES, true)) {
                throw new LogicException("The permission name {$permission->name} is reserved.");
            }
        });
    }

    protected function registerStateListeners(): void
    {
        Event::listen([MigrationsEnded::class, NoPendingMigrations::class], $this->seedStaffPermissions(...));
    }

    public function seedStaffPermissions(): void
    {
        if (! Schema::hasTable(config('permission.table_names.roles'))
            || ! Schema::hasTable(config('permission.table_names.permissions'))) {
            return;
        }

        DB::transaction(function (): void {
            foreach (LunarAccessControl::getBaseRoles() as $name) {
                Role::query()->firstOrCreate(['name' => $name, 'guard_name' => 'staff']);
            }

            foreach (LunarAccessControl::getBasePermissions() as $name) {
                Permission::query()->firstOrCreate(['name' => $name, 'guard_name' => 'staff']);
            }
        });
    }
}
