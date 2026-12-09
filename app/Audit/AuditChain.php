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
 * This is an internal consistency check: it detects a row edited or removed in the middle of the
 * chain. It cannot detect a privileged rebuild of the whole chain or a cut-off tail on its own.
 */
class AuditChain
{
    /** Advisory lock key that serialises appends, so the chain never forks. */
    private const LOCK_KEY = 7_202_612;

    /** @var list<string> */
    private const FIELDS = [
        'contract_id', 'user_type', 'user_id', 'event', 'auditable_type', 'auditable_id',
        'old_values', 'new_values', 'url', 'ip_address', 'user_agent', 'tags', 'created_at',
    ];

    public function link(Audit $audit): void
    {
        $connection = $audit->getConnection();

        if ($connection->transactionLevel() === 0) {
            throw new LogicException('Audit rows must be written inside a transaction.');
        }

        $connection->select('select pg_advisory_xact_lock(?)', [self::LOCK_KEY]);

        $audit->setCreatedAt($audit->freshTimestamp());

        $previous = Audit::withoutGlobalScope(ContractScope::class)->latest('id')->value('hash');

        $audit->setAttribute('hash', $this->hash(is_string($previous) ? $previous : '', $audit));
    }

    /**
     * Recomputes the chain in insert order.
     *
     * @return int|null the id of the first row that does not match, or null if the chain is intact
     */
    public function firstBrokenId(): ?int
    {
        $previous = '';

        foreach ($this->rows() as $audit) {
            if (! hash_equals($this->hash($previous, $audit), (string) $audit->getAttribute('hash'))) {
                return (int) $audit->getKey();
            }

            $previous = (string) $audit->getAttribute('hash');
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

        return hash('sha256', $previous."\n".json_encode($values, JSON_THROW_ON_ERROR));
    }
}
