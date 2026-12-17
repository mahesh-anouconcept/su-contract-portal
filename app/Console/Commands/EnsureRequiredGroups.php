<?php

namespace App\Console\Commands;

use App\Auth\StaffRoles;
use App\ContractEngine\Components\ComponentCatalogue;
use App\ContractEngine\Components\RequiredFieldGroups;
use App\Models\Contract;
use App\Support\ContractContext;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Auth;
use Lunar\Admin\Models\Staff;
use Throwable;

#[Signature('contracts:ensure-required-groups {--apply : Write the change (without it, only report what would be added)} {--as= : Email of the staff member the change is saved and audited as (needs Update:Contract and MFA; required with --apply)} {--contract= : Only this contract (slug)}')]
#[Description('Add the required field groups that a contract lacks. Reports only, unless --apply is given. Safe to run again.')]
class EnsureRequiredGroups extends Command
{
    public function handle(ContractContext $context, RequiredFieldGroups $required): int
    {
        $apply = (bool) $this->option('apply');
        $by = null;

        if ($apply) {
            $by = Staff::query()->where('email', $this->option('as'))->first();

            if (! $by instanceof Staff) {
                $this->error('--apply needs --as=<email of a staff member>. Every change is audited as a person.');

                return self::FAILURE;
            }

            Auth::guard(StaffRoles::GUARD)->setUser($by);
        }

        $failed = 0;
        $contracts = Contract::query()->when($this->option('contract'), fn ($query, $slug) => $query->where('slug', $slug))->orderBy('id')->get();

        foreach ($contracts as $contract) {
            try {
                $names = fn (array $keys): string => implode(', ', array_map(fn (string $key): string => (string) ComponentCatalogue::find($key)['label'], $keys));
                $line = $context->run($contract, fn (): string => $apply
                    ? ($added = $required->ensure($by)) === [] ? 'nothing to add' : 'added '.implode(', ', $added)
                    : (($missing = $required->missing()) === [] ? 'nothing to add' : 'would add '.$names($missing)));
                $this->line($contract->slug.': '.$line);
            } catch (Throwable $refused) {
                $failed++;
                $this->error($contract->slug.': '.$refused->getMessage());
            }
        }

        $apply || $this->comment('Dry run: nothing was written. Add --apply --as=<email> to write.');

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
