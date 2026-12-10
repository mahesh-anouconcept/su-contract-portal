<?php

namespace App\Reports;

use App\Audit\ActivityLog;
use App\Models\Contract;
use App\Models\Membership;
use App\Models\RefundRequest;
use App\Orders\OrderSummary;
use App\Orders\SpendReport;
use Illuminate\Support\Carbon;

/**
 * The staff reports as plain lines of text, for the screen and for the CSV file, so the two never
 * differ. For the screen, money reads "$22.00"; for the file it reads "22.00". A report is one of
 * spend, allowances, refunds or people.
 *
 * @phpstan-import-type Row from SpendReport
 */
final class ReportLines
{
    public const REPORTS = ['spend', 'allowances', 'refunds', 'people'];

    public const LABELS = [
        'spend' => 'Spend by branch and month',
        'allowances' => 'Allowance use',
        'refunds' => 'Refunds',
        'people' => 'People',
    ];

    /** @return list<string> */
    public static function heads(string $report): array
    {
        return match ($report) {
            'allowances' => ['Contract', 'Item group', 'People', 'Units left', 'Units reserved', 'Units used'],
            'refunds' => ['Contract', 'Order', 'Amount', 'Status', 'Repaid another way', 'Reason it failed', 'Date (portal time)'],
            'people' => ['Contract', 'Name', 'Email', 'Branch', 'Role', 'Status'],
            default => ['Contract', 'Month', 'Branch', 'Orders', 'Employer paid', 'Paid by card', 'Refunded', 'Total'],
        };
    }

    /**
     * @param  Row  $row
     * @param  array<int, string>  $contracts  contract names by id
     * @return list<string>
     */
    public static function spend(array $row, array $contracts, bool $csv): array
    {
        $money = fn (int $cents): string => self::money($cents, $csv);

        return [
            $contracts[$row['contract_id'] ?? 0] ?? '',
            $csv ? $row['month'] : Carbon::createFromFormat('Y-m-d', $row['month'].'-01')->format('F Y'),
            $row['branch'],
            (string) $row['orders'],
            $money($row['employer_cents']),
            $money($row['card_cents']),
            $money($row['refunded_cents']),
            $money($row['employer_cents'] + $row['card_cents']),
        ];
    }

    /**
     * @param  array{contract: string, group: string, people: int, available: int, reserved: int, used: int}  $row
     * @return list<string>
     */
    public static function allowance(array $row): array
    {
        return [$row['contract'], $row['group'], (string) $row['people'], (string) $row['available'], (string) $row['reserved'], (string) $row['used']];
    }

    /**
     * Stripe's ids are never shown. The failure reason is Stripe's own text, so any id inside it is hidden.
     *
     * @return list<string>
     */
    public static function refund(RefundRequest $refund, bool $csv): array
    {
        return [
            (string) $refund->contract?->name,
            (string) $refund->order_id,
            self::money($refund->amount_cents, $csv),
            ucfirst($refund->status->value),
            $refund->alternative_refund_recorded_at === null ? 'No' : 'Yes',
            ActivityLog::maskedText($refund->failure_reason),
            $refund->created_at->timezone('Australia/Sydney')->format('d/m/Y H:i'),
        ];
    }

    /** @return list<string> */
    public static function person(Membership $person): array
    {
        return [
            (string) $person->contract?->name,
            (string) $person->user->name,
            $person->is_recipient ? 'Does not sign in' : (string) $person->user->email,
            (string) $person->account?->name,
            $person->is_main_admin ? 'Main admin' : (string) $person->role?->name,
            $person->isActive() ? 'Active' : 'Deactivated',
        ];
    }

    /**
     * Contract names by id, for the spend rows.
     *
     * @param  list<Row>  $rows
     * @return array<int, string>
     */
    public static function contractNames(array $rows): array
    {
        $ids = array_values(array_unique(array_filter(array_column($rows, 'contract_id'))));

        return $ids === [] ? [] : Contract::query()->whereKey($ids)->pluck('name', 'id')->all();
    }

    private static function money(int $cents, bool $csv): string
    {
        return $csv ? SpendReport::plain($cents) : OrderSummary::dollars($cents);
    }
}
