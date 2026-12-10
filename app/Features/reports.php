<?php

use App\Filament\Client\Pages\ClientActivityLog;
use App\Filament\Client\Pages\ClientOverview;
use App\Filament\Staff\Pages\ContractOverview;
use App\Filament\Staff\Pages\StaffActivityLog;
use App\Filament\Staff\Pages\StaffReports;

/** Task 11B: dashboards, reports and the activity log. */
return [
    'staff' => [
        'pages' => [
            // Each page checks its own permission (canAccess) and asks again on every Livewire request.
            StaffReports::class => ['routes' => ['pages.reports'], 'shield_exclude' => true],
            ContractOverview::class => ['routes' => ['pages.contract-overview'], 'shield_exclude' => true],
            StaffActivityLog::class => ['routes' => ['pages.activity'], 'shield_exclude' => true],
        ],
    ],
    'client' => [
        'pages' => [
            ClientOverview::class => ['routes' => ['pages.overview']],
            ClientActivityLog::class => ['routes' => ['pages.activity']],
        ],
    ],
    'permissions' => [
        'Reports and activity' => [
            'sort' => 45,
            'description' => 'Reports, the contract overview and the activity log across the contracts a staff member may see.',
            'labels' => [
                'View:Reports' => 'See the reports and the contract overview',
                'Export:Reports' => 'Export reports to a CSV file',
                'ViewAny:Audit' => 'See the activity log',
            ],
        ],
    ],
    'action_only' => ['View:Reports', 'Export:Reports', 'ViewAny:Audit'],
];
