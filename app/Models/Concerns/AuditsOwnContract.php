<?php

namespace App\Models\Concerns;

/**
 * Audit rows take the contract from the record itself, never from the request.
 */
trait AuditsOwnContract
{
    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function transformAudit(array $data): array
    {
        $data['contract_id'] = (int) ($this->getRawOriginal('contract_id') ?? $this->getAttribute('contract_id'));

        return $data;
    }
}
