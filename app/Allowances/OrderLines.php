<?php

namespace App\Allowances;

/**
 * The order side of the allowance ledger, implemented by App\Orders\SavedOrderLines (task 13A). Every method works inside the current contract only.
 */
interface OrderLines
{
    /**
     * Locks the line's order row (SELECT ... FOR UPDATE) and returns the line, or null if the line
     * is not in the current contract. Called inside the caller's transaction, after any staff
     * actor check and before any allowance account is locked.
     */
    public function lockForLine(int $lineId): ?OrderLineFacts;

    /**
     * Units shipped per line, for balances, in one query.
     *
     * @param  list<int>  $lineIds
     * @return array<int, int> line id => shipped units
     */
    public function shipped(array $lineIds): array;

    /**
     * Covered units of a paid line: switches them from the person to the employer, and writes the
     * refund request for them (its cause is each cover entry). Runs in the caller's transaction,
     * under the order lock; if it throws, the cover entries are rolled back too.
     *
     * @param  list<int>  $coverEntryIds
     */
    public function coverUnits(OrderLineFacts $line, array $coverEntryIds): void;
}
