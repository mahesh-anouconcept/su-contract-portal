<?php

namespace App\Exceptions;

use Throwable;

/**
 * Marks an exception that carries a plain-language reason for refusing a change. Staff screens
 * (App\Filament\Outcome) show its message to the person. A new feature's refusal exception
 * implements this interface, so no central list needs the new class name.
 */
interface Refusal extends Throwable {}
