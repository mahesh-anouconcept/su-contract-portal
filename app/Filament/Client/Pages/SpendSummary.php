<?php

namespace App\Filament\Client\Pages;

use App\Auth\ClientAccess;
use App\Auth\ClientPermissions;
use App\Orders\OrderSummary;
use App\Orders\SpendReport;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\View;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Illuminate\Support\Carbon;
use Override;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Spend summary: what the employer and people paid, by branch and month, for the people the
 * viewer may see (see down, never sideways). The CSV is built on the server from the same rows
 * and goes straight to the person who asked; no file is stored or shared.
 */
class SpendSummary extends Page implements HasSchemas
{
    use InteractsWithSchemas;

    protected static ?string $slug = 'spend-summary';

    protected static ?string $title = 'Spend summary';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-chart-bar';

    protected static ?int $navigationSort = 16;

    protected ?string $subheading = 'Orders that are going ahead, by branch and month. Deeper reports come later.';

    /** @var array<string, mixed> */
    public ?array $data = [];

    public static function canAccess(): bool
    {
        $access = app(ClientAccess::class);
        $me = $access->current();

        return $me !== null && $me->isActive() && $access->can($me, ClientPermissions::VIEW_REPORTS);
    }

    public function mount(): void
    {
        $this->getSchema('form')->fill(['from' => now('Australia/Sydney')->subMonths(11)->startOfMonth()->toDateString(), 'until' => now('Australia/Sydney')->toDateString()]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->columns(2)->components([
            DatePicker::make('from')->label('From')->live()->native(false)->displayFormat('d/m/Y')->maxDate(fn (): ?string => $this->data['until'] ?? null),
            DatePicker::make('until')->label('Until')->live()->native(false)->displayFormat('d/m/Y')->minDate(fn (): ?string => $this->data['from'] ?? null),
        ]);
    }

    #[Override]
    public function content(Schema $schema): Schema
    {
        return $schema->components([
            EmbeddedSchema::make('form'),
            View::make('filament.orders.spend-summary')->viewData(fn (): array => ['rows' => $this->display()]),
        ]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('exportCsv')
                ->label('Download CSV')
                ->icon('heroicon-m-arrow-down-tray')
                ->action(function (): ?StreamedResponse {
                    if (! self::canAccess()) {
                        return null;
                    }

                    $csv = SpendReport::csv($this->rows());

                    return response()->streamDownload(fn () => print ($csv), 'spend-summary-'.now('Australia/Sydney')->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
                }),
        ];
    }

    /** @return list<array{month: string, branch: string, orders: int, employer_cents: int, card_cents: int, refunded_cents: int}> */
    private function rows(): array
    {
        $from = filled($this->data['from'] ?? null) ? Carbon::parse($this->data['from'], 'Australia/Sydney') : null;
        $until = filled($this->data['until'] ?? null) ? Carbon::parse($this->data['until'], 'Australia/Sydney') : null;

        return app(SpendReport::class)->rows(app(ClientAccess::class)->current(), $from, $until);
    }

    /** @return list<array{month: string, branch: string, orders: int, employer: string, card: string, total: string}> */
    private function display(): array
    {
        return array_map(fn (array $row): array => [
            'month' => Carbon::createFromFormat('Y-m-d', $row['month'].'-01')->format('F Y'),
            'branch' => $row['branch'],
            'orders' => $row['orders'],
            'employer' => OrderSummary::dollars($row['employer_cents']),
            'card' => OrderSummary::dollars($row['card_cents']),
            'total' => OrderSummary::dollars($row['employer_cents'] + $row['card_cents']),
        ], $this->rows());
    }
}
