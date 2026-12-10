<?php

namespace App\Console\Commands;

use Filament\Actions\Exports\Models\Export;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

#[Signature('exports:prune')]
#[Description('Delete exported files, and their records, once they are older than the retention time.')]
class PruneExports extends Command
{
    /**
     * An exported file holds people's names, so it is removed after a short time (config ops.export_retention_hours).
     * The file goes first, then the record, so a failed delete is tried again on the next run. One export that
     * fails never stops the others, and the command then reports failure so the schedule shows it.
     */
    public function handle(): int
    {
        $cutoff = now()->subHours((int) config('ops.export_retention_hours'));
        $pruned = 0;
        $failed = 0;

        // Eloquent deletes, one record at a time. Filament's Export model is not audited and is not contract-owned.
        Export::query()->where('created_at', '<=', $cutoff)->orderBy('id')->each(function (Export $export) use (&$pruned, &$failed): void {
            try {
                $export->deleteFileDirectory();
                $export->delete();
                $pruned++;
            } catch (Throwable $exception) {
                $failed++;
                Log::error('An old export could not be removed.', ['export_id' => $export->getKey(), 'exception' => $exception::class]);
            }
        });

        $this->info("Removed {$pruned} old export(s).");

        if ($failed > 0) {
            $this->error("{$failed} export(s) could not be removed.");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
