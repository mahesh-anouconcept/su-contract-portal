<?php

namespace App\Notifications;

use App\Emails\EmailContent;
use App\Emails\EmailFormat;
use App\Enums\EmailType;
use App\Invoicing\InvoicePdf;
use App\Invoicing\InvoiceRefused;
use Carbon\CarbonInterface;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\Storage;

/**
 * To the contract's billing contact (an address from the contract, not a portal user), with the PDF
 * attached when it is stored (Task 15: App\Invoicing\InvoiceSender). The PDF's SHA-256 is checked first.
 * The invoice's email time is set once the mail is sent (App\Listeners\MarkInvoiceEmailed). Required: it cannot be switched off.
 */
final class InvoiceSent extends QueuedPortalNotification
{
    public function __construct(
        int $contractId,
        private string $invoiceNumber,
        private int $totalCents,
        private CarbonInterface $dueOn,
        private string $url,
        bool $isTest = false,
        private ?string $pdfPath = null,
        private ?string $pdfSha256 = null,
        public ?int $invoiceId = null,
    ) {
        parent::__construct($contractId, $isTest);
    }

    public static function type(): EmailType
    {
        return EmailType::InvoiceSent;
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = parent::toMail($notifiable);

        if ($this->pdfPath !== null) {
            $mail->attachData($this->checkedPdf($this->pdfPath), "{$this->invoiceNumber}.pdf", ['mime' => 'application/pdf']);
        }

        return $mail;
    }

    /** The stored PDF, only if it is still the file that was drawn at Send. A missing or changed file fails the job loudly. */
    private function checkedPdf(string $path): string
    {
        $disk = Storage::disk(InvoicePdf::DISK);

        if (! $disk->exists($path)) {
            throw new InvoiceRefused("The PDF for invoice {$this->invoiceNumber} is missing, so the email was not sent.");
        }

        $bytes = (string) $disk->get($path);

        if ($this->pdfSha256 === null || ! hash_equals($this->pdfSha256, hash('sha256', $bytes))) {
            throw new InvoiceRefused("The PDF for invoice {$this->invoiceNumber} failed its check, so the email was not sent.");
        }

        return $bytes;
    }

    protected function subject(): string
    {
        return "Invoice {$this->invoiceNumber}";
    }

    protected function content(): EmailContent
    {
        return new EmailContent(
            'Your invoice is ready',
            ["Invoice {$this->invoiceNumber} is ready to view."],
            [['Amount due', EmailFormat::money($this->totalCents)], ['Due on', EmailFormat::date($this->dueOn)]],
            'View the invoice',
            $this->url,
        );
    }
}
