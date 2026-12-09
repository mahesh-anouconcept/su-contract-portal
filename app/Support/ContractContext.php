<?php

namespace App\Support;

use App\Exceptions\MissingContractContext;
use App\Models\Contract;
use Closure;

/**
 * The contract the current request or job works in. Bound as a scoped singleton,
 * so it is reset between requests and between queued jobs.
 */
final class ContractContext
{
    private ?Contract $contract = null;

    public function set(Contract $contract): void
    {
        $this->contract = $contract;
    }

    public function has(): bool
    {
        return $this->contract !== null;
    }

    public function contract(): Contract
    {
        return $this->contract ?? throw new MissingContractContext;
    }

    public function id(): int
    {
        return $this->contract()->getKey();
    }

    public function clear(): void
    {
        $this->contract = null;
    }

    /**
     * Run a callback inside a contract, restoring the previous context afterwards, even on failure.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function run(Contract $contract, Closure $callback): mixed
    {
        $previous = $this->contract;
        $this->contract = $contract;

        try {
            return $callback();
        } finally {
            $this->contract = $previous;
        }
    }
}
