<?php

namespace App\ContractEngine;

use App\Exceptions\Refusal;
use RuntimeException;

/** A contract rule refused the change. The message is plain language for the person. */
final class ContractRulesRefused extends RuntimeException implements Refusal {}
