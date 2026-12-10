<?php

namespace App\Restore;

use App\Exceptions\Refusal;
use RuntimeException;

/** A restore, rebuild or archive that the rules refuse. The message is plain language and safe to show. */
final class RestoreRefused extends RuntimeException implements Refusal {}
