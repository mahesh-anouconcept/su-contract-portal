<?php

namespace App\ContractEngine;

use RuntimeException;

/** A contract rule refused the change. The message is plain language for the person. */
final class ContractRulesRefused extends RuntimeException {}
