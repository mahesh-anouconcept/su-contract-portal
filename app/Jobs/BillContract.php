<?php

namespace App\Jobs;

use App\Invoicing\InvoiceGenerator;
use App\Jobs\Middleware\WithContractContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * The daily billing run for one contract (04:00 Sydney, queued by `invoices:bill`). It carries only
 * the contract id and runs inside that contract. The whole run is one transaction under the
 * contract's billing lock, so a crash or a repeat bills nothing twice (App\Invoicing\InvoiceGenerator).
 */
class BillContract implements ContractScopedJob, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = 45;

    public function __construct(private readonly int $contractId) {}

    public function contractId(): int
    {
        return $this->contractId;
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [app(WithContractContext::class)];
    }

    public function handle(InvoiceGenerator $generator): void
    {
        $generator->run();
    }
}
