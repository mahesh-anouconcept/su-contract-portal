<?php

namespace App\Filament\Staff\Pages;

use App\Allowances\StaffActor;
use App\Invoicing\Billables;
use App\Invoicing\DueOrder;
use App\Invoicing\InvoicePayments;
use App\Invoicing\InvoiceStatus;
use App\Lunar\Staff\Cents;
use App\Models\Invoice;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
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
 * A contract's invoices for Southern Uniforms staff with `ViewAny:Invoice`: drafts, sent, overdue,
 * adjustment notes, and the delivered orders that have no billing cycle (and so are never billed).
 * The contract is chosen with `?contract=` and found through StaffContracts on every request (see
 * InStaffContract), so a contract the person may not see is a 404. Every record is read inside
 * that contract.
 */
class InvoicesPage extends Page implements HasTable
{
    use ChecksDeskAccess;
    use InStaffContract;
    use InteractsWithTable;

    public const PERMISSION = 'ViewAny:Invoice';

    protected static ?string $slug = 'invoices';

    protected static ?string $title = 'Invoices';

    protected static ?string $navigationLabel = 'Invoices';

    protected static string|UnitEnum|null $navigationGroup = 'Work';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-document-text';

    protected static ?int $navigationSort = 4;

    public static function canAccess(): bool
    {
        return StaffActor::allows(Filament::auth()->user(), self::PERMISSION);
    }

    #[Override]
    public function content(Schema $schema): Schema
    {
        // A contract named in the address that this person may not see is not found (never a blank "choose" page).
        abort_if($this->contractId === null && request()->query('contract') !== null, 404);

        if ($this->contractId === null) {
            return $schema->components($this->noContractContent());
        }

        $noCycle = app(Billables::class)->withoutCycle();

        return $schema->components([
            ...($noCycle->isEmpty() ? [] : [Section::make('Orders with no billing cycle set')
                ->description('These orders are delivered but are never billed, because their contract version sets no 14 or 30 day cycle. Publish a version that sets one for new orders, or ask a developer to review these.')
                ->schema($noCycle->map(fn (DueOrder $due): Text => Text::make('Order #'.$due->order->order_id.', delivered '.$due->deliveredOn->format('j M Y')))->all())]),
            EmbeddedTable::make(),
        ]);
    }

    /** @return list<Action> */
    protected function getHeaderActions(): array
    {
        return [$this->chooseContractAction()];
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => Invoice::query()->where('status', '!=', Invoice::DISCARDED))
            ->defaultSort('id', 'desc')
            ->paginated([20])
            ->defaultPaginationPageOption(20)
            ->columns([
                TextColumn::make('number')->label('Number')->state(fn (Invoice $record): string => $record->number ?? 'Draft')->searchable(),
                TextColumn::make('kind')->label('Type')->state(fn (Invoice $record): string => InvoiceStatus::kindLabel($record)),
                TextColumn::make('billing_day')->label('Billing day')->date('j M Y'),
                TextColumn::make('status')->label('Status')->badge()->color(fn (string $state, Invoice $record): string => InvoiceStatus::color($record))->state(fn (Invoice $record): string => InvoiceStatus::label($record)),
                TextColumn::make('total_cents')->label('Total')->state(fn (Invoice $record): string => Cents::format($record->total_cents)),
                TextColumn::make('balance')->label('Still owed')->state(fn (Invoice $record): string => $record->status === Invoice::SENT && ! $record->isCreditNote() ? Cents::format(InvoicePayments::balance($record)) : '—'),
                TextColumn::make('due_on')->label('Due')->date('j M Y')->placeholder('—'),
            ])
            ->filters([
                SelectFilter::make('view')->label('Show')->options([
                    'drafts' => 'Drafts', 'sent' => 'Sent', 'overdue' => 'Overdue', 'credit_notes' => 'Adjustment notes', 'void' => 'Void',
                ])->query(fn (Builder $query, array $data): Builder => $this->narrow($query, $data['value'] ?? null)),
            ])
            ->recordUrl(fn (Invoice $record): string => InvoiceRecord::getUrl(['contract' => $this->contractId, 'invoice' => $record->id]))
            ->emptyStateHeading('No invoices yet')
            ->emptyStateDescription('Invoices appear here once delivered orders reach the end of their billing cycle.');
    }

    /**
     * @param  Builder<Invoice>  $query
     * @return Builder<Invoice>
     */
    private function narrow(Builder $query, mixed $view): Builder
    {
        return match ($view) {
            'drafts' => $query->where('kind', Invoice::KIND_INVOICE)->where('status', Invoice::DRAFT),
            'sent' => $query->where('kind', Invoice::KIND_INVOICE)->where('status', Invoice::SENT),
            'void' => $query->where('status', Invoice::VOID),
            'credit_notes' => $query->where('kind', Invoice::KIND_CREDIT_NOTE),
            'overdue' => $query->whereKey(Invoice::query()->where('kind', Invoice::KIND_INVOICE)->where('status', Invoice::SENT)
                ->whereDate('due_on', '<', InvoiceStatus::today()->toDateString())->get()
                ->filter(fn (Invoice $invoice): bool => InvoiceStatus::isOverdue($invoice))->pluck('id')->all()),
            default => $query,
        };
    }
}
