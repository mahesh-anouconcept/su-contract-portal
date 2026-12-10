<?php

namespace App\Console\Commands;

use App\Auth\StaffRoles;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('staff:seed-roles')]
#[Description('Create the staff permissions, give super_admin all of them, and create the role templates if missing (audited, safe to rerun)')]
class SeedStaffRoles extends Command
{
    public function handle(StaffRoles $roles): int
    {
        $roles->seedRoles();

        $this->info('Staff permissions and roles are up to date.');

        return self::SUCCESS;
    }
}
