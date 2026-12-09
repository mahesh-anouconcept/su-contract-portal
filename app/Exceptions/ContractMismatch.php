<?php

namespace App\Exceptions;

use RuntimeException;

class ContractMismatch extends RuntimeException
{
    public function __construct(string $message = 'This record belongs to a different contract.')
    {
        parent::__construct($message);
    }
}
