<?php

namespace App\Models\Contracts;

/** A record that belongs to one contract and can prove it. */
interface ContractOwned
{
    public function assertInCurrentContract(): void;

    public function assertReloadable(): void;
}
