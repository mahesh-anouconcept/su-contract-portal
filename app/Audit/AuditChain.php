<?php

namespace App\Audit;

use App\Models\Audit;
use App\Models\Scopes\ContractScope;
use Generator;
use LogicException;

/**
 * Chains every audit row to the one before it: hash = sha256(previous hash + this row's data).
 * The only class allowed to read audits across contracts, to find the previous row and to verify.
 *
 * This is an internal consistency check: it detects a row edited or removed, and rows cut from the
 * end (the stored head no longer matches). It cannot detect a privileged rebuild of the whole chain
 * on its own; that needs the independent daily checkpoint (alerts task).
 */
class AuditChain
{
    /** @var list<string> */
    private const FIELDS = [
        'contract_id', 'user_type', 'user_id', 'event', 'auditable_type', 'auditable_id',
        'old_values', 'new_values', 'url', 'ip_address', 'user_agent', 'tags', 'created_at',
    ];

    /**
     * Takes the chain head lock now, for the rest of the transaction. Order rules put it before any
     * other row lock (the first audited write does), so a writer that locks a shared row first,
     * then audits it, calls this before that lock. Otherwise it could deadlock with a checkout that
     * holds the head and then locks the same row (see OrderStock).
     */
    public function lockHead(): void
    {
        $connection = (new Audit)->getConnection();

        if ($connection->transactionLevel() === 0) {
            throw new LogicException('The audit chain head can only be locked inside a transaction.');
        }

        $connection->table('audit_chain_head')->where('id', 1)->lockForWrite()->value('hash');
    }

    public function link(Audit $audit): void
    {
        $connection = $audit->getConnection();

        if ($connection->transactionLevel() === 0) {
            throw new LogicException('Audit rows must be written inside a transaction.');
        }

        // The chain head is one row, locked for the rest of the transaction. Under READ COMMITTED a
        // second writer waits and then reads the new head; under REPEATABLE READ or SERIALIZABLE it
        // fails with a serialisation error. Either way two rows can never share a predecessor.
        $head = $connection->table('audit_chain_head')->where('id', 1)->lockForWrite();
        $previous = $head->value('hash');

        if (! is_string($previous)) {
            throw new LogicException('The audit chain head row is missing.');
        }

        $audit->setCreatedAt($audit->freshTimestamp());
        $hash = $this->hash($previous, $audit);
        $audit->setAttribute('hash', $hash);

        $connection->table('audit_chain_head')->where('id', 1)->update(['hash' => $hash]);
    }

    /**
     * Recomputes the chain in insert order and compares the end with the stored head.
     *
     * @return string|null what is wrong, or null if the chain is intact
     */
    public function problem(): ?string
    {
        $connection = (new Audit)->getConnection();

        // Inside a caller's transaction the isolation level cannot change; check as-is.
        if ($connection->transactionLevel() > 0) {
            return $this->problemInSnapshot();
        }

        // One consistent snapshot, so a write committing mid-check is never mistaken for tampering.
        return $connection->transaction(function () use ($connection): ?string {
            $connection->statement('set transaction isolation level repeatable read, read only');

            return $this->problemInSnapshot();
        });
    }

    private function problemInSnapshot(): ?string
    {
        $previous = '';

        foreach ($this->rows() as $audit) {
            if (! hash_equals($this->hash($previous, $audit), (string) $audit->getAttribute('hash'))) {
                return "Audit chain broken at row {$audit->getKey()}.";
            }

            $previous = (string) $audit->getAttribute('hash');
        }

        $head = (new Audit)->getConnection()->table('audit_chain_head')->where('id', 1)->value('hash');

        if ($head !== $previous) {
            return 'Audit chain head does not match the last row: rows were removed from the end.';
        }

        return null;
    }

    /** @return Generator<int, Audit> */
    private function rows(): Generator
    {
        yield from Audit::withoutGlobalScope(ContractScope::class)->orderBy('id')->lazyById(500);
    }

    private function hash(string $previous, Audit $audit): string
    {
        $values = [];

        foreach (self::FIELDS as $field) {
            $value = $audit->getAttributes()[$field] ?? null;
            $values[] = $value === null ? null : (string) $value;
        }

        // Added in R7: only rows written while acting carry it, so every earlier row keeps its hash.
        $acting = $audit->getAttributes()['acting_staff_id'] ?? null;

        if ($acting !== null) {
            $values[] = 'acting_staff_id:'.$acting;
        }

        return hash('sha256', $previous."\n".json_encode($values, JSON_THROW_ON_ERROR));
    }
}
