<?php

/*
 * CB1: one name for clients. The contract's internal label (`name`), the staff copy of the draft name (`client_name`), the old
 * `brand_name` and the old `help_*` columns are never read by anything a client sees. Client-facing code asks ClientIdentity,
 * which reads the live version. Staff screens and the services that own these columns are listed here, each with its reason.
 */

const IDENTITY_READ = '/(?:[cC]ontract(?:\(\))?|session->contract)->(?:name|client_name|brand_name|help_name|help_email|help_phone)\b|[cC]ontract(?:\(\))?->getAttribute\(\'(?:name|client_name|brand_name|help_name|help_email|help_phone)\'\)/';

const IDENTITY_ALLOWED = [
    'app/Filament/Staff/' => 'Staff screens show the internal label and the draft name to staff.',
    'app/Models/Contract.php' => 'The model itself.',
    'app/ContractEngine/ClientIdentity.php' => 'The one reader: the draft name only before the first publish, for staff previews.',
    'app/ContractEngine/ContractLabel.php' => 'Owns the label.',
    'app/ContractEngine/ContractDefaults.php' => 'Seeds a new contract.',
    'app/ContractEngine/ContractParts.php' => 'Keeps the staff copy of the draft name in step with the Client details block.',
    'app/ContractEngine/SetupOverview.php' => 'Staff set-up progress.',
    'app/ContractEngine/ContractSetupProgress.php' => 'Staff set-up progress.',
    'app/Reports/StaffDashboardFigures.php' => 'Staff dashboard: the internal label tells contracts apart.',
    'app/Reports/StaffReportReader.php' => 'Staff reports: the internal label tells contracts apart.',
    'resources/views/filament/staff/' => 'Staff views.',
];

it('keeps the internal label, the draft name and the old brand and help columns out of everything a client sees', function () {
    $found = [];

    foreach (projectPhpFiles(['app', 'resources/views']) as $path => $code) {
        foreach (IDENTITY_ALLOWED as $prefix => $reason) {
            if (str_starts_with($path, $prefix)) {
                continue 2;
            }
        }

        foreach (explode("\n", $code) as $number => $line) {
            if (preg_match(IDENTITY_READ, $line)) {
                $found[] = $path.':'.($number + 1).': '.trim($line);
            }
        }
    }

    expect($found)->toBe([]);
});

it('lists only places that still exist', function () {
    foreach (array_keys(IDENTITY_ALLOWED) as $path) {
        expect(file_exists(dirname(__DIR__, 2).'/'.$path) || is_dir(dirname(__DIR__, 2).'/'.$path))->toBeTrue("{$path} is gone: remove it from the list");
    }
});
