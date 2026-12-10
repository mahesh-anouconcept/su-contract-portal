<?php

namespace App\Auth;

use App\Exceptions\Refusal;
use RuntimeException;

/**
 * A staff, role or restore change that the rules refuse. The message is plain language and is
 * shown to the person who asked for the change.
 */
final class StaffRoleRefused extends RuntimeException implements Refusal {}
