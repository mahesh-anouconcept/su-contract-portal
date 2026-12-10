<?php

namespace App\Shipping;

use RuntimeException;

/** An order that cannot be sent as it is (no delivery address, nothing to ship). Staff fix the order; the dispatch keeps the note. */
final class OrderNotShippable extends RuntimeException {}
