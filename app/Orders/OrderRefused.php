<?php

namespace App\Orders;

use App\Exceptions\Refusal;
use RuntimeException;

/** An order action the rules refuse. The message is plain language, safe to show. */
final class OrderRefused extends RuntimeException implements Refusal {}
