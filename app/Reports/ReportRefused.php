<?php

namespace App\Reports;

use App\Exceptions\Refusal;
use RuntimeException;

/** A report action the rules refuse. The message is plain language, safe to show. */
final class ReportRefused extends RuntimeException implements Refusal {}
