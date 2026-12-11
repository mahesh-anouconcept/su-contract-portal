<?php

namespace App\Audit;

use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\PostgresGrammar;

/**
 * The one way to lock a row for writing: `->lockForWrite()` on any query.
 *
 * PostgreSQL's FOR UPDATE also blocks the share lock that a foreign key check takes on a parent
 * row. So a transaction that locks a contract or account with FOR UPDATE, then waits for the audit
 * chain head, can deadlock with another transaction that inserts an audited child row (its audit
 * row references the contract) and holds the head. FOR NO KEY UPDATE locks the row against every
 * other writer but lets those foreign key checks through, so that deadlock cannot form.
 *
 * PostgreSQL only: this project runs on PostgreSQL. Any other driver falls back to FOR UPDATE.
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
    }
}
