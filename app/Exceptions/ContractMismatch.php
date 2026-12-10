<?php

namespace App\Exceptions;

use RuntimeException;

class ContractMismatch extends RuntimeException implements Refusal
{
    public function __construct(string $message = 'This record belongs to a different contract.')
    {
        parent::__construct($message);
    }
}
