<?php

namespace App\Auth;

use RuntimeException;

/** The first-admin command was run in a state it must not change. */
final class FirstAdminRefused extends RuntimeException {}
