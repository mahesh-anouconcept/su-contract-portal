<?php

namespace App\Exceptions;

use RuntimeException;

class MissingContractContext extends RuntimeException
{
    public function __construct(string $message = 'No contract context is set. Client-owned records cannot be read or written without one.')
    {
        parent::__construct($message);
    }
}
