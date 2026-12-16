<?php

namespace App\Filament\Staff\Pages;

use App\Allowances\StaffActor;
use App\Auth\StaffContracts;
use App\Enums\ContractStatus;
use App\Invoicing\Billables;
use App\Invoicing\DueOrder;
use App\Invoicing\InvoiceStatus;
use App\Lunar\Staff\Cents;
use App\Models\Invoice;
use App\Reports\StaffInboxReader;
use App\Support\ContractContext;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Override;
use UnitEnum;

/**
 * Invoices and adjustment notes across every contract the signed-in staff member may see, for staff with
 * `ViewAny:Invoice`: tabs for draft, issued, overdue, paid and adjustment notes, an ageing strip for what is
 * still owed, and a "Not invoiced" view of delivered orders whose contract sets no billing cycle (never
 * billed). The list is read only through StaffInboxReader, so a limited person never gets another
 * contract's invoice. What is owed on a row is worked out once for the whole page (not per row).
 */
class InvoicesPage extends Page implements HasTable
{
    use ChecksDeskAccess;
    use HasInboxTabs;
    use InteractsWithTable;

    public const PERMISSION = 'ViewAny:Invoice';

    private const NOT_INVOICED = 'not_invoiced';

    protected static ?string $slug = 'invoices';

    protected static ?string $title = 'Invoices';

    protected static ?string $navigationLabel = 'Invoices';

    protected static string|UnitEnum|null $navigationGroup = 'Work';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-document-text';

    protected static ?int $navigationSort = 4;

    /** @var array<int, int>|null what is owed on each sent invoice in the rows of this request */
    private ?array $owed = null;

    /** @var array<int, string>|null */
    private ?array $slugCache = null;

    public static function canAccess(): bool
    {
        return StaffActor::allows(Filament::auth()->user(), self::PERMISSION);
    }

    #[Override]
    public function content(Schema $schema): Schema
    {
        if ($this->currentTab() === self::NOT_INVOICED) {
            return $schema->components([$this->inboxTabsView(), $this->notInvoiced()]);
        }

        return $schema->components([
            $this->inboxTabsView(),
            View::make('filament.staff.invoice-ageing')->viewData(fn (): array => ['buckets' => app(StaffInboxReader::class)->ageing($this->chosenContract())]),
            EmbeddedTable::make(),
        ]);
    }

    /** @return array<int, string> */
    private function slugs(): array
    {
        return $this->slugCache ??= StaffContracts::slugs();
    }

    /** @return array<string, string> */
    protected function inboxTabs(): array
    {
        return [...StaffInboxReader::INVOICE_TABS, self::NOT_INVOICED => 'Not invoiced'];
    }

    protected function inboxTabCount(string $tab): ?int
    {
        return $tab === self::NOT_INVOICED ? null : app(StaffInboxReader::class)->invoices($tab, $this->chosenContract())->count();
    }

    private function notInvoiced(): Section
    {
        $rows = [];

        foreach (StaffContracts::query()->where('status', '!=', ContractStatus::Archived)
            ->when($this->chosenContract() !== null, fn (Builder $q) => $q->whereKey($this->chosenContract()))->orderBy('name')->get() as $contract) {
            foreach (app(ContractContext::class)->run($contract, fn () => app(Billables::class)->withoutCycle()) as $due) {
                /** @var DueOrder $due */
                $rows[] = Text::make($contract->name.': Order #'.$due->order->order_id.', delivered '.$due->deliveredOn->format('j M Y'));
            }
        }

        return Section::make('Orders with no billing cycle set')
            ->description('These orders are delivered but are never billed, because their contract version sets no 14 or 30 day cycle. Publish a version that sets one for new orders, or ask a developer to review these.')
            ->schema($rows === [] ? [Text::make('None. Every delivered order has a billing cycle.')] : $rows);
    }

    /** What is owed on this invoice, from one set of queries for the whole page. */
    private function balanceOf(Invoice $invoice): ?int
    {
        $this->owed ??= app(StaffInboxReader::class)->balances(app(StaffInboxReader::class)->invoices('all', $this->chosenContract()));

        return $this->owed[$invoice->id] ?? null;
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => app(StaffInboxReader::class)->invoices($this->currentTab() === self::NOT_INVOICED ? 'all' : $this->currentTab()))
            ->persistFiltersInSession()
            ->persistSearchInSession()
            ->persistSortInSession()
            ->defaultSort('invoices.id', 'desc')
            ->paginated([20])
            ->defaultPaginationPageOption(20)
            ->columns([
                TextColumn::make('contract.name')->label('Contract'),
                TextColumn::make('number')->label('Number')->state(fn (Invoice $record): string => $record->number ?? 'Draft')->searchable(),
                TextColumn::make('kind')->label('Type')->state(fn (Invoice $record): string => InvoiceStatus::kindLabel($record)),
                TextColumn::make('billing_day')->label('Billing day')->date('j M Y'),
                TextColumn::make('status')->label('Status')->badge()
                    ->color(fn (string $state, Invoice $record): string => InvoiceStatus::color($record, $this->balanceOf($record)))
                    ->state(fn (Invoice $record): string => InvoiceStatus::label($record, $this->balanceOf($record))),
                TextColumn::make('total_cents')->label('Total')->state(fn (Invoice $record): string => Cents::format($record->total_cents)),
                TextColumn::make('balance')->label('Still owed')->state(fn (Invoice $record): string => $record->status === Invoice::SENT && ! $record->isCreditNote() ? Cents::format($this->balanceOf($record) ?? $record->total_cents) : '—'),
                TextColumn::make('due_on')->label('Due')->date('j M Y')->placeholder('—'),
            ])
            ->filters([
                SelectFilter::make('contract')->label('Contract')
                    ->options(fn (): array => StaffContracts::query()->orderBy('name')->pluck('name', 'id')->all())
                    ->query(fn (Builder $query, array $data): Builder => is_numeric($data['value'] ?? null) ? $query->where('invoices.contract_id', (int) $data['value']) : $query),
            ])
            ->recordUrl(fn (Invoice $record): string => InvoiceRecord::getUrl(['contract' => $this->slugs()[$record->contract_id] ?? abort(404), 'invoiceId' => $record->id]))
            ->emptyStateHeading('No invoices to show')
            ->emptyStateDescription('Invoices appear here once delivered orders reach the end of their billing cycle.');
    }
}
