<?php

namespace App\Shipping;

use RuntimeException;

/** ShipStation could not be reached or refused a call. The message never holds ShipStation's reply (it may echo a key). */
final class ShipStationFailed extends RuntimeException {}
