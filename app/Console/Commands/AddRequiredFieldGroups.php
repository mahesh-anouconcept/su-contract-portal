<?php

namespace App\Console\Commands;

use App\Auth\StaffRoles;
use App\ContractEngine\Components\RequiredFieldGroups;
use App\Models\Contract;
use App\Support\ContractContext;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Auth;
use Lunar\Admin\Models\Staff;
use Throwable;

#[Signature('contracts:add-required-field-groups {as : Email of the staff member who makes the change (needs Update:Contract and MFA)} {--contract= : Only this contract (slug)}')]
#[Description('Add the required field groups that a contract lacks. Each change is saved and audited as that staff member. Safe to run again.')]
class AddRequiredFieldGroups extends Command
{
    public function handle(ContractContext $context, RequiredFieldGroups $required): int
    {
        $by = Staff::query()->where('email', $this->argument('as'))->first();

        if (! $by instanceof Staff) {
            $this->error('No staff member has that email.');

            return self::FAILURE;
        }

        Auth::guard(StaffRoles::GUARD)->setUser($by);
        $failed = 0;

        $contracts = Contract::query()->when($this->option('contract'), fn ($query, $slug) => $query->where('slug', $slug))->orderBy('id')->get();

        foreach ($contracts as $contract) {
            try {
                $added = $context->run($contract, fn (): array => $required->ensure($by));
                $this->line($contract->slug.': '.($added === [] ? 'nothing to add' : 'added '.implode(', ', $added)));
            } catch (Throwable $refused) {
                $failed++;
                $this->error($contract->slug.': '.$refused->getMessage());
            }
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
