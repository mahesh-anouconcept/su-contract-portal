<?php

namespace App\Auth;

use RuntimeException;

/**
 * A staff, role or restore change that the rules refuse. The message is plain language and is
 * shown to the person who asked for the change.
 */
final class StaffRoleRefused extends RuntimeException {}
