<?php

namespace App\Filament\Exports;

use App\Jobs\Middleware\WithExportContext;
use Filament\Actions\Exports\Exporter;

/**
 * The base of every client export: its chunk jobs run inside the contract (and as the person who
 * started the export), never outside. The export action passes `contract_id` and `permission`
 * as options; see PrepareContractExport for the first job.
 */
abstract class ContractExporter extends Exporter
{
    /** @return array<int, object> */
    public function getJobMiddleware(): array
    {
        return [
            new WithExportContext((int) ($this->options['contract_id'] ?? 0), (string) ($this->options['permission'] ?? '')),
            ...parent::getJobMiddleware(),
        ];
    }
}
