<?php

return [

    /*
    | Where health, backup and failed-job alerts go. They are sent at once, never queued.
    */
    'alert_to' => env('EMAIL_ALERT_TO'),

    /*
    | The brand of every email that has no contract (staff, password reset, alerts). Contract
    | emails use the contract's own logo and colours once task 7 stores them.
    */
    'brand' => [
        'name' => 'Southern Uniforms',
        'colour' => '#242256',
        'logo' => 'images/brand/logo.png',
    ],

    'timezone' => 'Australia/Sydney',
];
