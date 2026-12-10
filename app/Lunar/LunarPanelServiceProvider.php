<?php

namespace App\Lunar;

use App\Auth\PanelAccess;
use App\Filament\Auth\AuditedAppAuthentication;
use App\Filament\Auth\Login;
use App\Filament\Auth\RequestPasswordReset;
use App\Filament\Auth\ResetPassword;
use App\Http\Middleware\UsePanelGuard;
use App\Lunar\Console\MakePanelUser;
use App\Lunar\Http\StaffPanelAccess;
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
use Lunar\Admin\Filament\Pages\Dashboard;
use Lunar\Admin\LunarPanelProvider;
use Lunar\Admin\Models\Staff;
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

        LunarPanel::extensions([Dashboard::class => LockedDashboard::class]);

        LunarPanel::panel(fn (Panel $panel): Panel => $panel
            ->path('admin') // readable URLs; the panel id and route names stay `lunar`
            ->brandName('Southern Uniforms')
            ->brandLogo(fn (): string => asset('images/brand/logo.png'))
            ->darkModeBrandLogo(null)
            ->brandLogoHeight('3rem')
            ->favicon(fn (): string => asset('images/brand/icon.png'))
            ->colors(['primary' => '#242256'])
            // Global search reads every resource the stored permissions allow, from the dashboard. Off until task 4.
            ->globalSearch(false)
            ->login(Login::class)
            ->passwordReset(RequestPasswordReset::class, ResetPassword::class)
            ->authPasswordBroker('staff')
            ->registration(null)
            ->profile(null)
            ->multiFactorAuthentication(AuditedAppAuthentication::make()->recoverable(), isRequired: true)
            ->middleware([UsePanelGuard::class], isPersistent: true)
            ->authMiddleware(['can:access-lunar-staff-panel', StaffPanelAccess::class], isPersistent: true))
            ->register();
    }

    public function boot(): void
    {
        parent::boot();

        $this->callAfterResolving(HttpKernel::class, function (Kernel $kernel): void {
            $kernel->prependToMiddlewarePriority(UsePanelGuard::class);
        });

        // Lunar logs every changed Staff attribute to its activity log; credentials must never be logged.
        Staff::addActivitylogExcept(['password', 'remember_token', 'app_authentication_secret', 'app_authentication_recovery_codes']);
    }

    /** @param array<class-string> $commands */
    public function commands($commands): void
    {
        // The vendor provider only registers lunar:create-admin.
    }

    /** Abilities that a stored permission must never grant (Spatie's Gate::before would honour one). */
    public const RESERVED_ABILITIES = ['access-lunar-staff-panel', 'write-lunar-catalogue'];

    protected function registerPermissionManifest(): void
    {
        Gate::define('access-lunar-staff-panel', static fn (mixed $user): bool => PanelAccess::isActiveStaffAdmin($user));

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
