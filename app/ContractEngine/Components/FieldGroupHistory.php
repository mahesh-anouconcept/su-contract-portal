<?php

namespace App\ContractEngine\Components;

use App\Audit\ActivityLog;
use App\Models\Audit;
use App\Models\LibraryBlock;
use App\Models\LibraryBlockVersion;
use Illuminate\Support\Collection;
use Lunar\Admin\Models\Staff;

/**
 * The history of one field group, newest first: who created it, who renamed it, and who added, removed or changed its fields.
 * It reads the field group's append-only saved versions (each records who saved it) and its audit entries, so it keeps no log of its own.
 * A ready-made field group has no versions until someone first changes it.
 */
final class FieldGroupHistory
{
    /**
     * @param  array<string, mixed>  $entry  a ComponentLibrary entry
     * @return list<array{when: string, who: string, what: string}>
     */
    public function for(array $entry): array
    {
        $block = ($entry['kind'] ?? null) === 'library'
            ? LibraryBlock::query()->whereKey($entry['id'])->first()
            : LibraryBlock::query()->where('component', $entry['key'] ?? '')->whereNull('retired_at')->first();

        if ($block === null) {
            return [];
        }

        /** @var Collection<int, LibraryBlockVersion> $versions */
        $versions = LibraryBlockVersion::query()->where('library_block_id', $block->getKey())->orderBy('number')->get();
        /** @var Collection<int, Audit> $renames */
        $renames = Audit::query()->where('auditable_type', LibraryBlock::class)->where('auditable_id', $block->getKey())
            ->where('event', 'updated')->orderBy('id')->get()
            ->filter(fn (Audit $audit): bool => isset($audit->old_values['name'], $audit->new_values['name']));
        $names = Staff::query()->whereIn('id', $versions->pluck('created_by')->filter()->unique())->get()
            ->mapWithKeys(fn (Staff $staff): array => [$staff->getKey() => trim($staff->first_name.' '.$staff->last_name)]);

        $rows = [];
        $before = null;

        foreach ($versions as $version) {
            $labels = array_map(fn (array $field): string => (string) ($field['label'] ?? ''), $version->fields ?? []);
            $rows[] = [
                'at' => $version->created_at,
                'who' => (string) ($names[$version->created_by] ?? 'System'),
                'what' => $before === null ? $this->firstLine($entry, $labels) : $this->change($before, $version->fields ?? []),
            ];
            $before = $version->fields ?? [];
        }

        foreach ($renames as $audit) {
            $rows[] = [
                'at' => $audit->created_at,
                'who' => ActivityLog::actorName($audit),
                'what' => 'Renamed from '.$audit->old_values['name'].' to '.$audit->new_values['name'],
            ];
        }

        // Newest first; changes saved in the same second keep the order they were made in.
        $order = array_keys($rows);
        usort($order, fn (int $a, int $b): int => [($rows[$b]['at']?->getTimestamp() ?? 0), $b] <=> [($rows[$a]['at']?->getTimestamp() ?? 0), $a]);

        return collect($order)->map(fn (int $index): array => $rows[$index])
            ->map(fn (array $row): array => [
                'when' => $row['at']?->timezone('Australia/Sydney')->format('d/m/Y g:i a') ?? '',
                'who' => $row['who'],
                'what' => $row['what'],
            ])->all();
    }

    /**
     * @param  array<string, mixed>  $entry
     * @param  list<string>  $labels
     */
    private function firstLine(array $entry, array $labels): string
    {
        $start = ($entry['kind'] ?? null) === 'library' ? 'Created the field group' : 'First change to the ready-made field group';

        return $labels === [] ? $start : $start.' with '.implode(', ', $labels);
    }

    /**
     * @param  list<array<string, mixed>>  $old
     * @param  list<array<string, mixed>>  $new
     */
    private function change(array $old, array $new): string
    {
        $oldLabels = array_map(fn (array $field): string => (string) ($field['label'] ?? ''), $old);
        $newLabels = array_map(fn (array $field): string => (string) ($field['label'] ?? ''), $new);
        $added = array_values(array_diff($newLabels, $oldLabels));
        $removed = array_values(array_diff($oldLabels, $newLabels));

        $parts = array_filter([
            $added === [] ? null : 'Added '.implode(', ', $added),
            $removed === [] ? null : 'Removed '.implode(', ', $removed),
        ]);

        if ($parts !== []) {
            return implode('. ', $parts);
        }

        return $oldLabels !== $newLabels ? 'Changed the order of the fields' : 'Changed field settings';
    }
}
