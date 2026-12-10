<?php

namespace App\Invoicing;

use App\Models\Contract;
use App\Support\ContractContext;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * The lock order for everything that writes invoices (so two writers never wait on each other in a
 * circle): (1) the contract's billing row, here; (2) the invoice rows, all of them before any counter, in
 * ascending id; (3) a number counter (InvoiceNumbers), as late as possible: PDFs are drawn before it is
 * locked. Payments lock only the invoice.
 */
final class InvoiceLocks
{
    public function __construct(private readonly ContractContext $context) {}

    /** Locks the current contract's row until the end of the transaction. */
    public function contract(): Contract
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Lock the contract inside a transaction.');
        }

        return Contract::query()->whereKey($this->context->id())->lockForUpdate()->firstOrFail();
    }
}
