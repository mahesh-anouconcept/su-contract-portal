<?php

namespace App\Filament\Client\Pages;

use App\Auth\ClientAccess;
use App\Auth\ClientPermissions;
use App\Invoicing\InvoicePayments;
use App\Invoicing\InvoicePdf;
use App\Invoicing\InvoiceRefused;
use App\Invoicing\InvoiceStatus;
use App\Lunar\Staff\Cents;
use App\Models\Invoice;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Override;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The company's invoices and adjustment notes, with PDF downloads, for people whose role holds
 * `invoices.view` (and the contract allows it). Drafts and discarded drafts are never shown. The list
 * and every download read inside the signed-in person's contract, so another contract's invoice is
 * not found. The permission is checked again on every request and download.
 */
class ContractInvoices extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $slug = 'invoices';

    protected static ?string $title = 'Invoices';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-document-text';

    protected static ?int $navigationSort = 17;

    public static function canAccess(): bool
    {
        $access = app(ClientAccess::class);
        $me = $access->current();

        return $me !== null && $me->isActive() && $access->can($me, ClientPermissions::VIEW_INVOICES);
    }

    public function boot(): void
    {
        abort_unless(static::canAccess(), 403);
    }

    #[Override]
    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => Invoice::query()->whereIn('status', [Invoice::SENT, Invoice::VOID, Invoice::ISSUED]))
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('number')->label('Number')->searchable(),
                TextColumn::make('kind')->label('Type')->state(fn (Invoice $record): string => InvoiceStatus::kindLabel($record)),
                TextColumn::make('issued_on')->label('Issued')->date('j M Y'),
                TextColumn::make('due_on')->label('Due')->date('j M Y')->placeholder('—'),
                TextColumn::make('status')->label('Status')->badge()->color(fn (string $state, Invoice $record): string => InvoiceStatus::color($record))->state(fn (Invoice $record): string => InvoiceStatus::label($record)),
                TextColumn::make('total_cents')->label('Total')->state(fn (Invoice $record): string => Cents::format($record->total_cents)),
                TextColumn::make('balance')->label('Still owed')->state(fn (Invoice $record): string => $record->status === Invoice::SENT && ! $record->isCreditNote() ? Cents::format(InvoicePayments::balance($record)) : '—'),
            ])
            ->emptyStateHeading('No invoices yet')
            ->recordActions([$this->downloadAction()]);
    }

    private function downloadAction(): Action
    {
        return Action::make('download')->label('PDF')->icon('heroicon-m-arrow-down-tray')->color('gray')
            ->action(function (Invoice $record): ?StreamedResponse {
                abort_unless(static::canAccess(), 403);
                // Read again inside the contract, so only this company's sent or issued invoice is ever served.
                $invoice = Invoice::query()->whereKey($record->getKey())->whereIn('status', [Invoice::SENT, Invoice::VOID, Invoice::ISSUED])->firstOrFail();

                try {
                    $bytes = app(InvoicePdf::class)->read($invoice);
                } catch (InvoiceRefused|AuthorizationException $refused) {
                    Notification::make()->danger()->title('Not available')->body($refused->getMessage())->persistent()->send();

                    return null;
                }

                return response()->streamDownload(function () use ($bytes): void {
                    echo $bytes;
                }, $invoice->number.'.pdf', ['Content-Type' => 'application/pdf']);
            });
    }
}
