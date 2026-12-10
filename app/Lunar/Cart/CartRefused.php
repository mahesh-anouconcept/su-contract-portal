<?php

namespace App\Lunar\Cart;

use App\Exceptions\Refusal;
use RuntimeException;

/** A cart change or calculation the rules refuse. The message is plain language for the member. */
final class CartRefused extends RuntimeException implements Refusal {}
