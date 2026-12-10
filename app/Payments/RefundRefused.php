<?php

namespace App\Payments;

use RuntimeException;

/** A refund request that breaks a rule (cap, duplicate cause, unknown line). Nothing was saved. */
class RefundRefused extends RuntimeException {}
