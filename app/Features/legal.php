<?php

use App\Filament\Client\Pages\AcceptTerms;
use App\Filament\Client\Pages\PrivacyNotice;

/** The terms and the privacy notice. */
return [
    'client' => [
        'pages' => [
            AcceptTerms::class => ['routes' => ['pages.terms']],
            PrivacyNotice::class => ['routes' => ['pages.privacy']],
        ],
    ],
];
