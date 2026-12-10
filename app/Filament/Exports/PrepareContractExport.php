<?php

namespace App\Filament\Exports;

use App\Jobs\Middleware\WithExportContext;
use Filament\Actions\Exports\Jobs\PrepareCsvExport;

/**
 * Filament's export preparation job, run inside the contract the export was started in (the
 * contract id and permission come from the export action's options, set on the server).
 */
class PrepareContractExport extends PrepareCsvExport
{
    /** @return array<int, object> */
    public function middleware(): array
    {
        return [new WithExportContext((int) ($this->options['contract_id'] ?? 0), (string) ($this->options['permission'] ?? ''))];
    }
}
