<?php

namespace App\Returns;

use App\Exceptions\Refusal;
use RuntimeException;

/** A return action the rules refuse. The message is plain language, safe to show. */
final class ReturnRefused extends RuntimeException implements Refusal {}
