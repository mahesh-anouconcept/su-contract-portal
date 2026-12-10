<?php

namespace App\Payments;

use RuntimeException;

/** The order module (13A) has not bound App\Payments\Ports\PayableOrders yet. */
class PaymentsNotWired extends RuntimeException {}
