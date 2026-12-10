<?php

namespace App\Payments;

use LogicException;

/** The order's payment intent has already succeeded or is processing: no new payment may start. */
class PaymentAlreadyMade extends LogicException {}
