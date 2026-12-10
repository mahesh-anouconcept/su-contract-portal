<?php

namespace App\Reports;

use App\Allowances\StaffActor;
use App\Audit\AuditRow;
use App\Orders\OrdersExport;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Lunar\Admin\Models\Staff;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The staff reports' CSV export (Task 11B), built the way the orders desk's is (OrdersExport):
 * synchronous and streamed, no queued job and no stored file.
 *
 * - The person is re-read: active, with MFA, holding `View:Reports` and `Export:Reports` (and
 *   `ViewAny:Membership` for the people report).
 * - Rows come from StaffReportReader, so only the contracts the person may see.
 * - More than the cap is refused, never cut short.
 * - Each attempt is counted before the work, so parallel requests cannot all slip under the limit.
 * - The audit row (who, which report, filters, rows) is written before the first byte is sent.
 * - Cells that start with = + - @ (or a tab or carriage return) get a leading apostrophe.
 */
final class ReportsExport
{
    public const PERMISSION = 'Export:Reports';

    public const CAP = 5000;

    public const PER_MINUTE = 5;

    public function __construct(private readonly StaffReportReader $reader, private readonly int $cap = self::CAP) {}

    public function download(Staff $by, string $report, mixed $contractId, ?Carbon $from, ?Carbon $until): StreamedResponse
    {
        $staff = StaffActor::assert($by, self::PERMISSION);
        StaffActor::assert($staff, 'View:Reports');

        if (! in_array($report, ReportLines::REPORTS, true)) {
            throw new ReportRefused('Choose a report to export.');
        }

        if ($report === 'people') {
            StaffActor::assert($staff, 'ViewAny:Membership');
        }

        if (RateLimiter::hit('reports-export:'.$staff->getKey(), 60) > self::PER_MINUTE) {
            throw new ReportRefused('You have exported several times in the last minute. Wait a moment and try again.');
        }

        [$rows, $lines] = $this->source($staff, $report, $contractId, $from, $until);

        if ($rows > $this->cap) {
            throw new ReportRefused("That is {$rows} rows, and an export holds at most {$this->cap}. Choose a contract or a shorter period first.");
        }

        DB::transaction(fn () => AuditRow::write($staff, 'report_exported', $staff, [], [
            'report' => $report,
            'rows' => $rows,
            'contract_id' => is_numeric($contractId) ? (int) $contractId : null,
            'from' => $from?->toDateString(),
            'until' => $until?->toDateString(),
        ]));

        return response()->streamDownload(function () use ($report, $lines): void {
            $out = fopen('php://output', 'w');
            fputcsv($out, ReportLines::heads($report), ',', '"', '');

            foreach ($lines() as $line) {
                fputcsv($out, array_map(OrdersExport::safe(...), $line), ',', '"', '');
            }

            fclose($out);
        }, "report-{$report}-".now('Australia/Sydney')->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * The row count, and a generator of the lines.
     *
     * @return array{0: int, 1: Closure(): iterable<list<string>>}
     */
    private function source(Staff $staff, string $report, mixed $contractId, ?Carbon $from, ?Carbon $until): array
    {
        if ($report === 'spend') {
            $rows = $this->reader->spend($staff, $contractId, $from, $until);
            $names = ReportLines::contractNames($rows);

            return [count($rows), fn () => array_map(fn (array $row): array => ReportLines::spend($row, $names, true), $rows)];
        }

        if ($report === 'allowances') {
            $rows = $this->reader->allowanceUse($staff, $contractId);

            return [count($rows), fn () => array_map(ReportLines::allowance(...), $rows)];
        }

        if ($report === 'refunds') {
            $query = $this->reader->refunds($staff, $contractId, $from, $until);

            return [$query->count(), function () use ($query) {
                foreach ($query->lazyById(500, 'refund_requests.id', 'id') as $refund) {
                    yield ReportLines::refund($refund, true);
                }
            }];
        }

        $query = $this->reader->people($staff, $contractId);

        return [$query->count(), function () use ($query) {
            foreach ($query->lazyById(500, 'contract_user.id', 'id') as $person) {
                yield ReportLines::person($person);
            }
        }];
    }
}
