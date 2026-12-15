<?php

namespace App\Filament\Staff\Pages;

use App\Allowances\StaffActor;
use App\Auth\StaffContracts;
use App\Filament\Outcome;
use App\Filament\Staff\Pages\Concerns\LivesInContract;
use App\Invoicing\InvoicePayments;
use App\Invoicing\InvoicePdf;
use App\Invoicing\InvoiceSender;
use App\Invoicing\InvoiceStatus;
use App\Invoicing\InvoiceVoids;
use App\Lunar\Staff\Cents;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Pages\Page;
use Illuminate\Auth\Access\AuthorizationException;
use InvalidArgumentException;
use Livewire\Attributes\Locked;
use Lunar\Admin\Models\Staff;
use Symfony\Component\HttpFoundation\StreamedResponse;
use UnitEnum;

/**
 * One invoice or adjustment note, for staff who may see its contract (`?contract=&invoice=`). The
 * contract is found through StaffContracts on every request (InStaffContract), and the invoice is
 * read inside it, so another contract's invoice is a 404 whatever its id. Each button calls a
 * service that checks the staff member again (permission, contract) and locks what it changes.
 */
class InvoiceRecord extends Page
{
    use ChecksDeskAccess;
    use InStaffContract;
    use LivesInContract;

    protected static ?string $title = 'Invoice';

    protected static bool $shouldRegisterNavigation = false;

    protected static string|UnitEnum|null $navigationGroup = 'Orders';

    protected string $view = 'filament.staff.pages.invoice-record';

    #[Locked]
    public ?int $invoiceId = null;

    protected static function pathInContract(): string
    {
        return 'invoices/{invoiceId}';
    }

    public static function canAccess(): bool
    {
        return StaffActor::allows(Filament::auth()->user(), InvoicesPage::PERMISSION);
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);

        $this->invoiceId = $this->addressedId('invoiceId', 'invoice');
        $slug = request()->route('contract') ?? request()->query('contract');
        $contract = is_string($slug) ? StaffContracts::findBySlug($slug) : null;
        abort_if($contract === null, 404);
        $this->settleAddress($contract, ['invoiceId' => $this->invoiceId]);
    }

    public function getTitle(): string
    {
        $invoice = $this->invoiceId === null || $this->contractId === null ? null : Invoice::query()->find($this->invoiceId);

        return $invoice === null ? 'Invoice' : $invoice->title().' '.($invoice->number ?? '(draft)');
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $invoice = $this->invoice();
        $lines = [];

        foreach ($invoice->lines()->orderBy('order_id')->orderBy('id')->get() as $line) {
            $lines[$line->order_id][] = $line;
        }

        return [
            'invoice' => $invoice,
            'lines' => $lines,
            'status' => InvoiceStatus::label($invoice),
            'paid' => $invoice->isCreditNote() ? 0 : InvoicePayments::paid($invoice),
            'balance' => $invoice->isCreditNote() ? 0 : InvoicePayments::balance($invoice),
            'payments' => $invoice->payments()->orderBy('id')->get(),
            'cites' => $invoice->isCreditNote() ? Invoice::query()->find($invoice->credits_invoice_id) : null,
            'notes' => $invoice->isCreditNote() ? collect() : Invoice::query()->where('credits_invoice_id', $invoice->id)->orderBy('id')->get(),
        ];
    }

    /** @return list<Action> */
    protected function getHeaderActions(): array
    {
        return [$this->sendAction(), $this->discardAction(), $this->paymentAction(), $this->reverseAction(), $this->voidAction(), $this->downloadAction()];
    }

    private function sendAction(): Action
    {
        return Action::make('send')->label('Send invoice')->icon('heroicon-m-paper-airplane')
            ->visible(fn (): bool => $this->isDraft() && StaffActor::allows(Filament::auth()->user(), InvoiceSender::PERMISSION))
            ->requiresConfirmation()
            ->modalHeading('Send this invoice?')
            ->modalDescription('It gets its number, is emailed to the contract’s billing contact with the PDF, and can no longer be changed.')
            ->action(fn () => Outcome::run(fn () => app(InvoiceSender::class)->send((int) $this->invoiceId, self::actor()), 'Invoice sent'));
    }

    private function discardAction(): Action
    {
        return Action::make('discard')->label('Discard draft')->icon('heroicon-m-trash')->color('danger')
            ->visible(fn (): bool => $this->isDraft() && StaffActor::allows(Filament::auth()->user(), InvoiceSender::PERMISSION))
            ->requiresConfirmation()
            ->modalDescription('The units on this draft are billed again by the next daily run.')
            ->action(fn () => Outcome::run(fn () => app(InvoiceSender::class)->discard((int) $this->invoiceId, self::actor()), 'Draft discarded'));
    }

    private function paymentAction(): Action
    {
        return Action::make('recordPayment')->label('Record payment')->icon('heroicon-m-banknotes')
            ->visible(fn (): bool => $this->isSent() && StaffActor::allows(Filament::auth()->user(), InvoicePayments::PERMISSION))
            ->schema([
                TextInput::make('amount')->label('Amount (dollars)')->required()->helperText('For example 1250.00. Up to what is still owed.'),
                DatePicker::make('paid_on')->label('Date received')->required()->default(now('Australia/Sydney')->toDateString())->native(false),
                TextInput::make('reference')->label('Reference')->maxLength(120),
            ])
            ->action(fn (array $data) => Outcome::run(function () use ($data): void {
                try {
                    $cents = Cents::fromDollars((string) $data['amount']);
                } catch (InvalidArgumentException $invalid) {
                    throw new AuthorizationException($invalid->getMessage());
                }

                app(InvoicePayments::class)->record((int) $this->invoiceId, $cents, (string) $data['paid_on'], $data['reference'] ?? null, self::actor());
            }, 'Payment recorded'));
    }

    private function reverseAction(): Action
    {
        return Action::make('reversePayment')->label('Reverse a payment')->icon('heroicon-m-arrow-uturn-left')->color('warning')
            ->visible(fn (): bool => $this->isSent() && $this->reversible() !== [] && StaffActor::allows(Filament::auth()->user(), InvoicePayments::PERMISSION))
            ->schema([
                Select::make('payment')->label('Payment')->required()->options(fn (): array => $this->reversible()),
                Textarea::make('note')->label('Why')->required()->minLength(3)->maxLength(500),
            ])
            ->action(fn (array $data) => Outcome::run(fn () => app(InvoicePayments::class)->reverse((int) $data['payment'], (string) $data['note'], self::actor()), 'Payment reversed'));
    }

    private function voidAction(): Action
    {
        return Action::make('void')->label('Void invoice')->icon('heroicon-m-x-circle')->color('danger')
            ->visible(fn (): bool => $this->isSent() && StaffActor::allows(Filament::auth()->user(), InvoiceVoids::PERMISSION))
            ->modalDescription('An adjustment note credits everything on this invoice. It can’t be voided while payments stand on it.')
            ->schema([
                Textarea::make('reason')->label('Why')->required()->minLength(3)->maxLength(500),
                Toggle::make('do_not_bill_again')->label('Do not bill these items again')->helperText('Off: the next daily run bills them on a new invoice. On: they are written off.'),
            ])
            ->action(fn (array $data) => Outcome::run(fn () => app(InvoiceVoids::class)->void((int) $this->invoiceId, (string) $data['reason'], (bool) ($data['do_not_bill_again'] ?? false), self::actor()), 'Invoice voided'));
    }

    private function downloadAction(): Action
    {
        return Action::make('download')->label('Download PDF')->icon('heroicon-m-arrow-down-tray')->color('gray')
            ->visible(fn (): bool => ! $this->isDraft() && $this->invoice()->pdf_path !== null && StaffActor::allows(Filament::auth()->user(), 'Export:Invoice'))
            ->action(function (): ?StreamedResponse {
                $response = null;

                Outcome::run(function () use (&$response): void {
                    StaffActor::assert(self::actor(), 'Export:Invoice');
                    $invoice = $this->invoice();
                    $bytes = app(InvoicePdf::class)->read($invoice);
                    $response = response()->streamDownload(function () use ($bytes): void {
                        echo $bytes;
                    }, $invoice->number.'.pdf', ['Content-Type' => 'application/pdf']);
                }, 'PDF ready');

                return $response;
            });
    }

    /** @return array<int, string> payments that can still be reversed, as id => label */
    private function reversible(): array
    {
        $reversed = InvoicePayment::query()->where('invoice_id', (int) $this->invoiceId)->whereNotNull('reverses_payment_id')->pluck('reverses_payment_id')->all();

        return InvoicePayment::query()->where('invoice_id', (int) $this->invoiceId)->where('kind', InvoicePayment::PAYMENT)->whereNotIn('id', $reversed)->orderBy('id')->get()
            ->mapWithKeys(fn (InvoicePayment $payment): array => [$payment->id => Cents::format($payment->amount_cents).' on '.$payment->paid_on->format('j M Y')])->all();
    }

    private function isDraft(): bool
    {
        return $this->invoice()->isDraft() && ! $this->invoice()->isCreditNote();
    }

    private function isSent(): bool
    {
        return $this->invoice()->status === Invoice::SENT && ! $this->invoice()->isCreditNote();
    }

    /** The invoice inside its contract (already set). Another contract's invoice is not found. */
    private function invoice(): Invoice
    {
        // No contract (none given, or one this person may not see) or no invoice in it: not found.
        abort_if($this->contractId === null || $this->invoiceId === null, 404);

        return Invoice::query()->whereKey((int) $this->invoiceId)->firstOrFail();
    }

    private static function actor(): Staff
    {
        $staff = Filament::auth()->user();

        return $staff instanceof Staff ? $staff : throw new AuthorizationException('You don’t have permission to do that.');
    }
}
