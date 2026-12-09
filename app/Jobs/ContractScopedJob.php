<?php

namespace App\Jobs;

/**
 * A queued job that works inside one contract. It carries the contract id and record ids as
 * plain values, never serialised models (those are restored without scopes).
 */
interface ContractScopedJob
{
    public function contractId(): int;
}
