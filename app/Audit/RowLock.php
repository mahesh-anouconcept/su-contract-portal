<?php

namespace App\Audit;

use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\PostgresGrammar;

/**
 * The two ways to lock a row for writing: `->lockForWrite()` and `->lockForDelete()`, on any query.
 *
 * PostgreSQL's FOR UPDATE also blocks the share lock that a foreign key check takes on a parent
 * row. So a transaction that locks a contract or account with FOR UPDATE, then waits for the audit
 * chain head, can deadlock with another transaction that inserts an audited child row (its audit
 * row references the contract) and holds the head. FOR NO KEY UPDATE locks the row against every
 * other writer but lets those foreign key checks through, so that deadlock cannot form.
 *
 * When to use which:
 * - `lockForWrite()` (FOR NO KEY UPDATE): the row is only read, or updated in place, under the lock.
 * - `lockForDelete()` (FOR UPDATE): the same row is later hard deleted, or a unique or key column on it
 *   changes (an email, a SKU). Those writes need FOR UPDATE anyway. Starting with the lighter lock and
 *   strengthening it half way through the transaction would bring the deadlock back. A soft delete only
 *   sets `deleted_at`, so it is an ordinary in-place update.
 *
 * PostgreSQL only: this project runs on PostgreSQL. Any other driver uses FOR UPDATE for both.
 */
class RowLock
{
    public static function register(): void
    {
        Builder::macro('lockForWrite', function (): Builder {
            /** @var Builder $this */
            return $this->getGrammar() instanceof PostgresGrammar
                ? $this->lock('for no key update')
                : $this->lock(true);
        });

        Builder::macro('lockForDelete', function (): Builder {
            /** @var Builder $this */
            return $this->lock(true);
        });
    }
}
