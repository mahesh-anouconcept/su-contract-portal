<?php

namespace App\People;

use App\Exceptions\Refusal;
use RuntimeException;

/** A leaver action the rules refuse. The message is plain language, safe to show. */
final class LeaverRefused extends RuntimeException implements Refusal {}
