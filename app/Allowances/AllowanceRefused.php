<?php

namespace App\Allowances;

use RuntimeException;

/**
 * An allowance action the rules refuse. The message is plain language and is shown to the person
 * who asked. Nothing was changed.
 */
final class AllowanceRefused extends RuntimeException {}
