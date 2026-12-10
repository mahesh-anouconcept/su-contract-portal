<?php

namespace App\Filament\Staff\Pages;

use App\Allowances\StaffActor;
use App\Auth\StaffContracts;
use App\Filament\Outcome;
use App\Models\Membership;
use App\Models\RefundRequest;
use App\Reports\ReportLines;
use App\Reports\ReportsExport;
use App\Reports\StaffReportReader;
use BackedEnum;
use Carbon\Exceptions\InvalidFormatException;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\View;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Override;
use Symfony\Component\HttpFoundation\StreamedResponse;
use UnitEnum;

/**
 * Spend, allowance use, refunds and people across the contracts the signed-in staff member may see
 * (`View:Reports`), each with a CSV export (`Export:Reports`). Everything is read through
 * StaffReportReader, so a limited person never gets another contract's row, whatever they pick.
 * The people report also needs `ViewAny:Membership`, as the people directory does. It has no
 * last-sign-in column, because the portal does not record one.
 */
class StaffReports extends Page implements HasSchemas, HasTable
{
    use ChecksDeskAccess;
    use InteractsWithSchemas;
    use InteractsWithTable;
    use StaffAllowanceActor;

    public const PERMISSION = 'View:Reports';

    protected static ?string $slug = 'reports';

    protected static ?string $title = 'Reports';

    protected static ?string $navigationLabel = 'Reports';

    protected static string|UnitEnum|null $navigationGroup = 'Reports and activity';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-chart-bar';

    protected static ?int $navigationSort = 1;

    /** @var array<string, mixed> */
    public ?array $data = [];

    public static function canAccess(): bool
    {
        return StaffActor::allows(Filament::auth()->user(), self::PERMISSION);
    }

    public function mount(): void
    {
        $this->getSchema('form')->fill([
            'report' => 'spend',
            'from' => now('Australia/Sydney')->subMonths(11)->startOfMonth()->toDateString(),
            'until' => now('Australia/Sydney')->toDateString(),
        ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->columns(4)->components([
            Select::make('report')->label('Report')->live()->native(false)->selectablePlaceholder(false)
                ->options(fn (): array => $this->reportOptions()),
            Select::make('contract')->label('Contract')->live()->native(false)->placeholder('All contracts I may see')
                ->options(fn (): array => StaffContracts::query()->orderBy('name')->pluck('name', 'id')->all()),
            DatePicker::make('from')->label('From')->live()->native(false)->displayFormat('d/m/Y'),
            DatePicker::make('until')->label('Until')->live()->native(false)->displayFormat('d/m/Y'),
        ]);
    }

    /** @return array<string, string> the reports this person may open */
    private function reportOptions(): array
    {
        $options = ReportLines::LABELS;

        if (! StaffActor::allows(Filament::auth()->user(), 'ViewAny:Membership')) {
            unset($options['people']);
        }

        return $options;
    }

    /** The report chosen, never one the person may not open or an unknown name. */
    public function report(): string
    {
        $asked = $this->data['report'] ?? 'spend';

        return is_string($asked) && array_key_exists($asked, $this->reportOptions()) ? $asked : 'spend';
    }

    #[Override]
    public function content(Schema $schema): Schema
    {
        return $schema->components([
            EmbeddedSchema::make('form'),
            in_array($this->report(), ['refunds', 'people'], true)
                ? EmbeddedTable::make()
                : View::make('filament.reports.lines')->viewData(fn (): array => $this->screenLines()),
        ]);
    }

    /** @return array{heads: list<string>, lines: list<list<string>>, empty: string} */
    private function screenLines(): array
    {
        $report = $this->report();
        $reader = app(StaffReportReader::class);
        $lines = [];

        if ($report === 'allowances') {
            $lines = array_map(ReportLines::allowance(...), $reader->allowanceUse(null, $this->contract()));
        } else {
            $rows = $reader->spend(null, $this->contract(), $this->date('from'), $this->date('until'));
            $names = ReportLines::contractNames($rows);
            $lines = array_map(fn (array $row): array => ReportLines::spend($row, $names, false), $rows);
        }

        return ['heads' => ReportLines::heads($report), 'lines' => $lines, 'empty' => 'No orders in this period.'];
    }

    public function table(Table $table): Table
    {
        // The table is set up before Livewire applies the page's changed fields, so the columns and the query
        // read the chosen report lazily, each time they are used.
        $columns = [];

        foreach (range(0, 6) as $index) {
            $columns[] = TextColumn::make('c'.$index)
                ->label(fn (): string => $this->tableHeads()[$index] ?? '')
                ->hidden(fn (): bool => $index >= count($this->tableHeads()))
                ->state(fn (Model $record): string => self::cells($record)[$index] ?? '');
        }

        return $table
            ->query(fn (): Builder => $this->report() === 'people'
                ? app(StaffReportReader::class)->people(null, $this->contract())->latest('contract_user.id')
                : app(StaffReportReader::class)->refunds(null, $this->contract(), $this->date('from'), $this->date('until'))->latest('refund_requests.id'))
            ->paginated([20])
            ->defaultPaginationPageOption(20)
            ->columns($columns)
            ->emptyStateHeading('Nothing to show')
            ->emptyStateDescription('Rows from the contracts you may see appear here.');
    }

    /** @return list<string> */
    private function tableHeads(): array
    {
        return ReportLines::heads($this->report() === 'people' ? 'people' : 'refunds');
    }

    /** @return list<string> */
    private static function cells(Model $record): array
    {
        return match (true) {
            $record instanceof Membership => ReportLines::person($record),
            $record instanceof RefundRequest => ReportLines::refund($record, false),
            default => [],
        };
    }

    /** @return list<Action> */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('export')
                ->label('Export CSV')
                ->icon('heroicon-m-arrow-down-tray')
                ->color('gray')
                ->visible(fn (): bool => StaffActor::allows(Filament::auth()->user(), ReportsExport::PERMISSION))
                ->tooltip('Downloads the report you can see here, with the contract and dates you have set. Up to '.number_format(ReportsExport::CAP).' rows.')
                ->action(function (): ?StreamedResponse {
                    $response = null;

                    Outcome::run(function () use (&$response): void {
                        $response = app(ReportsExport::class)->download(self::actor(), $this->report(), $this->contract(), $this->date('from'), $this->date('until'));
                    }, 'Export ready');

                    return $response;
                }),
        ];
    }

    private function contract(): ?int
    {
        $id = $this->data['contract'] ?? null;

        return is_numeric($id) ? (int) $id : null;
    }

    /** A date the form holds, or null when it is empty or not a real date (never an error page). */
    private function date(string $field): ?Carbon
    {
        $value = $this->data[$field] ?? null;

        if (! is_string($value) || $value === '') {
            return null;
        }

        try {
            return Carbon::createFromFormat('Y-m-d', $value, 'Australia/Sydney')->startOfDay();
        } catch (InvalidFormatException) {
            return null;
        }
    }
}
