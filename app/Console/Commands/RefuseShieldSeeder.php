<?php

namespace App\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Replaces Shield's `shield:seeder`, which writes a seeder that creates roles, permissions and a
 * super admin outside the audited StaffRoles action. Shield's own command has no off switch.
 */
#[Signature('shield:seeder {--force} {--generate-passwords=} {--option=} {--with-users}')]
#[Description('Refused: staff roles are seeded only by php artisan staff:seed-roles (audited)')]
class RefuseShieldSeeder extends Command
{
    public function handle(): int
    {
        $this->error('Refused: staff roles are seeded only by "php artisan staff:seed-roles", which audits every change.');

        return self::FAILURE;
    }
}
