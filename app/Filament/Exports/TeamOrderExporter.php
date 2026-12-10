<?php

namespace App\Filament\Exports;

use App\Models\OrderDetail;
use App\Orders\SpendReport;
use Filament\Actions\Exports\ExportColumn;
use Filament\Actions\Exports\Models\Export;
use Illuminate\Support\Number;

/** The CSV of the team orders list: exactly the rows the list shows, with the same filters. */
class TeamOrderExporter extends ContractExporter
{
    protected static ?string $model = OrderDetail::class;

    /** @return array<int, ExportColumn> */
    public static function getColumns(): array
    {
        return [
            ExportColumn::make('order_id')->label('Order'),
            ExportColumn::make('created_at')->label('Date')->state(fn (OrderDetail $record): string => $record->created_at->timezone('Australia/Sydney')->format('d/m/Y')),
            ExportColumn::make('state')->label('Status')->state(fn (OrderDetail $record): string => $record->state->label()),
            ExportColumn::make('buyer.user.name')->label('Placed by')->formatStateUsing(fn (?string $state): string => self::safe($state)),
            ExportColumn::make('wearer.user.name')->label('For')->formatStateUsing(fn (?string $state): string => self::safe($state)),
            ExportColumn::make('wearer.account.name')->label('Branch')->formatStateUsing(fn (?string $state): string => self::safe($state)),
            ExportColumn::make('employer_total_cents')->label('Employer pays')->state(fn (OrderDetail $record): string => self::plain($record->employer_total_cents)),
            ExportColumn::make('card_total_cents')->label('Paid by card')->state(fn (OrderDetail $record): string => self::plain($record->card_total_cents)),
            ExportColumn::make('gst_total_cents')->label('GST included')->state(fn (OrderDetail $record): string => self::plain($record->gst_total_cents)),
        ];
    }

    public static function getCompletedNotificationBody(Export $export): string
    {
        return 'Your team orders export is ready: '.Number::format($export->successful_rows).' '.str('order')->plural($export->successful_rows).'.';
    }

    public static function safe(?string $text): string
    {
        return SpendReport::safe((string) $text);
    }

    public static function plain(int $cents): string
    {
        return SpendReport::plain($cents);
    }
}
