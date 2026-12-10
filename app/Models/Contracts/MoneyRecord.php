<?php

namespace App\Models\Contracts;

/**
 * A money or ledger record (an order, a payment, an allowance entry, an invoice). It is never
 * deleted, soft or hard, and never appears in the recycle bin: it is corrected by a new entry.
 * Models implementing this must use App\Models\Concerns\RefusesDeletion (an architecture test checks).
 */
interface MoneyRecord {}
