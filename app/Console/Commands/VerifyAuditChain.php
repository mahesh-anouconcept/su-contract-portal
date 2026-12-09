<?php

namespace App\Console\Commands;

use App\Audit\AuditChain;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('audit:verify')]
#[Description('Recompute the audit hash chain and report the first row that was changed or removed')]
class VerifyAuditChain extends Command
{
    public function handle(AuditChain $chain): int
    {
        $problem = $chain->problem();

        if ($problem !== null) {
            $this->error($problem);

            return self::FAILURE;
        }

        $this->info('Audit chain intact.');

        return self::SUCCESS;
    }
}
