<?php

namespace App\Exceptions;

use RuntimeException;

class StaleRecord extends RuntimeException implements Refusal
{
    public function __construct(string $message = 'This record was changed by someone else. Reload it and try again.')
    {
        parent::__construct($message);
    }
}
