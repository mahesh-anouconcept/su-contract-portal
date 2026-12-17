<?php

namespace App\Console\Commands;

use App\Auth\StaffRoles;
use App\ContractEngine\Starts\StarterTemplates;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Auth;
use Lunar\Admin\Models\Staff;
use Throwable;

#[Signature('contracts:seed-starter-templates {--as= : Email of the staff member the templates are saved and audited as (needs Manage:ContractTemplate and MFA)}')]
#[Description('Add the starter templates (Employer pays, Employee pays by card, Allowance (items), Allowance (money)). Skips any that exist. Safe to run again.')]
class SeedStarterTemplates extends Command
{
    public function handle(StarterTemplates $starters): int
    {
        $by = Staff::query()->where('email', $this->option('as'))->first();

        if (! $by instanceof Staff) {
            $this->error('Give --as=<email of a staff member>. Every change is audited as a person.');

            return self::FAILURE;
        }

        Auth::guard(StaffRoles::GUARD)->setUser($by);

        try {
            $made = $starters->seed($by);
        } catch (Throwable $refused) {
            $this->error($refused->getMessage());

            return self::FAILURE;
        }

        $this->info($made === [] ? 'Nothing to add: the starter templates are already there.' : 'Added: '.implode(', ', $made).'.');

        return self::SUCCESS;
    }
}
