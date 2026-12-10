<?php

namespace App\Models;

use App\Exceptions\ContractMismatch;
use App\Models\Concerns\AuditsOwnContract;
use App\Models\Concerns\BelongsToContract;
use App\Models\Concerns\RefusesDeletion;
use App\Models\Contracts\ContractOwned;
use App\Models\Contracts\MoneyRecord;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use OwenIt\Auditing\Auditable;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

/**
 * An employer invoice or a credit note (an "Adjustment note" on the page and PDF). Money is integer
 * cents, GST included, with the GST inside it in gst_cents.
 *
 * Statuses: an invoice is draft, sent, void or discarded; a credit note is draft or issued. A draft
 * has no number. Sending (or issuing) gives it a number from the gap-free series, stores a copy of
 * our business details and the PDF, and locks the row: after that only a void, the email time and
 * the void details may change (this model and the database both refuse anything else). Written
 * only by the classes in App\Invoicing. Never deleted.
 *
 * @property int $id
 * @property int $contract_id
 * @property string $kind invoice or credit_note
 * @property string $status
 * @property string|null $number
 * @property CarbonImmutable $billing_day
 * @property int $contract_version_id the newest contract version among this invoice's orders
 * @property int|null $credits_invoice_id credit notes: the invoice being credited
 * @property string|null $credit_reason void or return
 * @property string $buyer_name
 * @property string|null $recipient_name
 * @property string|null $recipient_email
 * @property int $payment_terms_days
 * @property CarbonImmutable|null $issued_on
 * @property CarbonImmutable|null $due_on
 * @property int $total_cents
 * @property int $gst_cents
 * @property array<string, string|null>|null $seller our business details as at Send
 * @property string|null $pdf_path
 * @property string|null $pdf_sha256
 * @property CarbonImmutable|null $sent_at
 * @property CarbonImmutable|null $emailed_at
 * @property CarbonImmutable|null $voided_at
 * @property string|null $void_reason
 * @property bool $do_not_bill_again
 */
class Invoice extends Model implements AuditableContract, ContractOwned, MoneyRecord
{
    use Auditable, AuditsOwnContract {
        AuditsOwnContract::transformAudit insteadof Auditable;
    }
    use BelongsToContract {
        BelongsToContract::guardWrite as private guardContractWrite;
    }
    use RefusesDeletion;

    public const KIND_INVOICE = 'invoice';

    public const KIND_CREDIT_NOTE = 'credit_note';

    public const DRAFT = 'draft';

    public const SENT = 'sent';

    public const VOID = 'void';

    public const DISCARDED = 'discarded';

    public const ISSUED = 'issued';

    public const CREDIT_VOID = 'void';

    public const CREDIT_RETURN = 'return';

    /** The only columns that may change once an invoice has left draft. */
    private const MUTABLE_AFTER_SEND = ['status', 'void_reason', 'voided_at', 'do_not_bill_again', 'emailed_at', 'updated_at'];

    /** @var list<string> */
    protected $fillable = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'billing_day' => 'immutable_date',
            'issued_on' => 'immutable_date',
            'due_on' => 'immutable_date',
            'total_cents' => 'integer',
            'gst_cents' => 'integer',
            'seller' => 'array',
            'sent_at' => 'immutable_datetime',
            'emailed_at' => 'immutable_datetime',
            'voided_at' => 'immutable_datetime',
            'do_not_bill_again' => 'boolean',
        ];
    }

    /** @return HasMany<InvoiceLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(InvoiceLine::class);
    }

    /** @return HasMany<InvoicePayment, $this> */
    public function payments(): HasMany
    {
        return $this->hasMany(InvoicePayment::class);
    }

    /** @return BelongsTo<Invoice, $this> */
    public function credits(): BelongsTo
    {
        return $this->belongsTo(self::class, 'credits_invoice_id');
    }

    public function isCreditNote(): bool
    {
        return $this->kind === self::KIND_CREDIT_NOTE;
    }

    public function isDraft(): bool
    {
        return $this->status === self::DRAFT;
    }

    /** What the person sees on the page and the PDF: "Tax invoice" or "Adjustment note". */
    public function title(): string
    {
        return $this->isCreditNote() ? 'Adjustment note' : 'Tax invoice';
    }

    protected function guardWrite(): void
    {
        $this->guardContractWrite();

        $original = $this->getRawOriginal('status');

        if ($this->exists && $original !== self::DRAFT && array_diff(array_keys($this->getDirty()), self::MUTABLE_AFTER_SEND) !== []) {
            throw new ContractMismatch('A sent invoice is locked: its number, lines and totals can’t change.');
        }

        if ($this->exists && $this->isDirty('status') && ! in_array($original.'>'.$this->status, [
            'draft>sent', 'draft>issued', 'draft>discarded', 'sent>void',
        ], true)) {
            throw new ContractMismatch('An invoice can’t move from “'.$original.'” to “'.$this->status.'”.');
        }
    }
}
