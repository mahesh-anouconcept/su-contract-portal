<?php

namespace App\Auth;

use App\Exceptions\Refusal;
use RuntimeException;

/**
 * A client membership or role change that the rules refuse. The message is plain language and is
 * shown to the person who asked for the change.
 */
final class ClientAccessRefused extends RuntimeException implements Refusal {}
