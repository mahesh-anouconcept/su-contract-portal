<?php

namespace App\Notifications;

use App\Emails\EmailContent;
use App\Emails\EmailFormat;
use App\Enums\EmailType;
use Carbon\CarbonInterface;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\Storage;

/**
 * To the contract's billing contact (an address from the contract, not a portal user), with the PDF
 * attached when it is stored (Task 15: App\Invoicing\InvoiceSender). Required: it cannot be switched off.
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

        if ($this->pdfPath !== null && Storage::disk('local')->exists($this->pdfPath)) {
            $mail->attachData(Storage::disk('local')->get($this->pdfPath), "{$this->invoiceNumber}.pdf", ['mime' => 'application/pdf']);
        }

        return $mail;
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
