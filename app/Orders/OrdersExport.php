<?php

namespace App\Orders;

use App\Allowances\StaffActor;
use App\Audit\AuditRow;
use App\Models\OrderDetail;
use App\Reports\StaffInboxReader;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Lunar\Admin\Models\Staff;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The orders desk's CSV export (Task 11A). Synchronous and streamed: no queued job and no stored file
 * (Filament's queued export keeps its records in a table that belongs to client users).
 *
 * - The person is re-read: active, with MFA, holding `Export:OrderDetail`.
 * - The rows come from StaffOrderReader, so only the contracts the person may see, with the desk's
 *   own filters and search.
 * - More than the cap is refused, never truncated: the person narrows the list first.
 * - The audit row (who, which filters, how many rows) is written before the first byte is sent.
 * - A few downloads a minute per person.
 * - Cells that start with = + - @ (or a tab or carriage return) get a leading apostrophe, so a
 *   spreadsheet never runs them as a formula.
 */
final class OrdersExport
{
    public const PERMISSION = 'Export:OrderDetail';

    public const CAP = 5000;

    public const PER_MINUTE = 5;

    public function __construct(private readonly StaffOrderReader $reader, private readonly int $cap = self::CAP) {}

    public function download(Staff $by, mixed $contractId, mixed $state, string $search, string $tab = 'all'): StreamedResponse
    {
        $staff = StaffActor::assert($by, self::PERMISSION);
        $key = 'orders-export:'.$staff->getKey();

        // Count first, then check: hit() increments atomically, so parallel requests cannot all
        // slip under the limit, and a refused (over-cap) export still counts.
        if (RateLimiter::hit($key, 60) > self::PER_MINUTE) {
            throw new OrderRefused('You have exported several times in the last minute. Wait a moment and try again.');
        }

        $response = (function () use ($staff, $contractId, $state, $search, $tab): StreamedResponse {
            $orders = $this->reader->matching($this->reader->filtered(app(StaffInboxReader::class)->orders($tab, null, $staff), $contractId, $state), $search);
            $rows = $orders->count();

            if ($rows > $this->cap) {
                throw new OrderRefused("That is {$rows} orders, and an export holds at most {$this->cap}. Choose a contract or a status first, or search.");
            }

            DB::transaction(fn () => AuditRow::write($staff, 'orders_exported', $staff, [], [
                'rows' => $rows,
                'contract_id' => is_numeric($contractId) ? (int) $contractId : null,
                'state' => is_string($state) && $state !== '' ? $state : null,
                'tab' => $tab,
                'search' => mb_substr(trim($search), 0, 100),
            ]));

            return $this->stream($orders);
        })();

        return $response;
    }

    /** @param  Builder<OrderDetail>  $orders */
    private function stream(Builder $orders): StreamedResponse
    {
        return response()->streamDownload(function () use ($orders): void {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Contract', 'Order', 'Person', 'Status', 'Employer pays', 'Card pays', 'Delivered (portal time)', 'Billable from'], ',', '"', '');

            /** @var OrderDetail $order */
            foreach ($orders->lazyById(500, 'order_details.id', 'id') as $order) {
                $billable = BillableFrom::of($order);
                fputcsv($out, array_map(self::safe(...), [
                    (string) $order->contract?->name,
                    (string) $order->order_id,
                    (string) $order->wearer?->user->name,
                    $order->state->label(),
                    self::dollars($billable->employerCents),
                    self::dollars($order->card_total_cents),
                    $billable->deliveredLabel(),
                    $billable->label(),
                ]), ',', '"', '');
            }

            fclose($out);
        }, 'orders-'.now('Australia/Sydney')->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** Stops a spreadsheet running a cell as a formula. */
    public static function safe(string $cell): string
    {
        return $cell !== '' && in_array($cell[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$cell : $cell;
    }

    private static function dollars(int $cents): string
    {
        return intdiv($cents, 100).'.'.str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }
}
