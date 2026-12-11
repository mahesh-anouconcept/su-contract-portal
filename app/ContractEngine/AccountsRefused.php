<?php

namespace App\ContractEngine;

use App\Exceptions\Refusal;
use RuntimeException;

/** A change to a contract's accounts tree was refused, with a plain-language reason. */
final class AccountsRefused extends RuntimeException implements Refusal {}
