<?php

namespace App\Restore;

use App\Models\Contracts\ContractOwned;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Works out what a record looked like at a past time, from its own audit rows, and which
 * allow-listed fields differ from now. Audit rows are read only through the record (so only
 * through the current contract's scope), never by audit id. It changes nothing.
 */
final class AuditRebuild
{
    /**
     * The allow-listed fields that differ now, as field => [now, then]. Refused when there is no
     * history at that time, or when the old values break the model's rules.
     *
     * @param  Model&ContractOwned&Recoverable  $record
     * @return array<string, array{mixed, mixed}>
     */
    public function changes(Model $record, Carbon $asOf): array
    {
        $record->assertInCurrentContract();

        $allowed = $record::rebuildable();
        $then = $this->stateAt($record, $asOf);
        $wanted = array_intersect_key($then, array_flip($allowed));

        if ($wanted !== []) {
            try {
                Validator::make($wanted, array_intersect_key($record::rebuildRules(), $wanted))->validate();
            } catch (ValidationException $invalid) {
                throw new RestoreRefused('The old values are not valid any more: '.$invalid->validator->errors()->first());
            }
        }

        $changes = [];

        foreach ($wanted as $field => $value) {
            $now = $record->getRawOriginal($field);

            if ($this->plain($now) !== $this->plain($value)) {
                $changes[$field] = [$now, $value];
            }
        }

        $record->checkRebuild(array_map(fn (array $pair): mixed => $pair[1], $changes));

        return $changes;
    }

    /**
     * Every field the audit rows set, up to and including $asOf.
     *
     * @return array<string, mixed>
     */
    private function stateAt(Model $record, Carbon $asOf): array
    {
        /** @phpstan-ignore method.notFound */
        $audits = $record->audits()->where('created_at', '<=', $asOf)->orderBy('id')->get();
        $state = [];

        foreach ($audits as $audit) {
            if (in_array($audit->event, ['created', 'updated', 'restored'], true)) {
                $state = [...$state, ...(array) $audit->new_values];
            }
        }

        if ($audits->isEmpty() || $state === []) {
            throw new RestoreRefused('This record has no history at that time.');
        }

        return $state;
    }

    private function plain(mixed $value): string
    {
        return is_scalar($value) || $value === null ? (string) $value : (string) json_encode($value);
    }
}
