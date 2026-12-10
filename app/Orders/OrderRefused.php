<?php

namespace App\Orders;

use RuntimeException;

/** An order action the rules refuse. The message is plain language, safe to show. */
final class OrderRefused extends RuntimeException {}
