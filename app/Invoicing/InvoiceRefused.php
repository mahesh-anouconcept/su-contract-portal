<?php

namespace App\Invoicing;

use App\Exceptions\Refusal;
use RuntimeException;

/** An invoice action the rules refuse. The message is plain language, safe to show. */
final class InvoiceRefused extends RuntimeException implements Refusal {}
