<?php

namespace App\Console\Commands;

use App\Auth\FirstAdminRefused;
use App\Auth\StaffInvitations;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;

#[Signature('staff:invite-first-admin {email} {first} {last} {--reissue : Replace the link of the pending first admin}')]
#[Description('Create the first staff admin (only when no staff exist) and print their invitation link')]
class InviteFirstStaffAdmin extends Command
{
    public function handle(StaffInvitations $invitations): int
    {
        $input = ['email' => $this->argument('email'), 'first' => $this->argument('first'), 'last' => $this->argument('last')];
        $validator = Validator::make($input, [
            'email' => ['required', 'email:strict', 'max:255'],
            'first' => ['required', 'string', 'max:255'],
            'last' => ['required', 'string', 'max:255'],
        ]);

        if ($validator->fails()) {
            $this->error($validator->errors()->first());

            return self::FAILURE;
        }

        /** @var array{email: string, first: string, last: string} $valid */
        $valid = $validator->validated();

        try {
            $url = $this->option('reissue')
                ? $invitations->reissueFirstAdmin($valid['email'])
                : $invitations->createFirstAdmin($valid['email'], $valid['first'], $valid['last']);
        } catch (FirstAdminRefused $refused) {
            $this->error($refused->getMessage());

            return self::FAILURE;
        }

        // Printed to this terminal only: not logged, not emailed.
        $this->info('Send this link to the first admin privately. It works once and expires in 72 hours:');
        $this->line($url);

        return self::SUCCESS;
    }
}
