<?php

use App\Orders\CheckoutSessions;
use App\Payments\CancelsPaymentIntent;
use App\Payments\Ports\PayableOrders;
use App\Payments\SavedPayableOrders;

/** Task 14's payment ports. */
return [
    'bindings' => [
        CheckoutSessions::class => CancelsPaymentIntent::class,
        PayableOrders::class => SavedPayableOrders::class,
    ],
];
