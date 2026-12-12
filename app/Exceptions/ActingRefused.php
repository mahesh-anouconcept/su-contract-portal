<?php

namespace App\Exceptions;

use RuntimeException;

/** An action that is not allowed while a staff member acts on behalf of a person. */
class ActingRefused extends RuntimeException implements Refusal
{
    public function __construct(string $what = 'This')
    {
        parent::__construct("{$what} is not allowed while you act on behalf of someone. End the session first.");
    }
}
