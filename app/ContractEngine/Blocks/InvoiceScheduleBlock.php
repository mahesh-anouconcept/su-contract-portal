<?php

namespace App\ContractEngine\Blocks;

use App\Enums\ContractPartName;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Illuminate\Validation\Rule;

/**
 * The billing cycle (14 or 30 days, counted from each order's delivery date), who receives the
 * invoice, and the payment terms. `frequency` is retired: old versions keep it, nothing reads it,
 * and it is never mapped to a cycle. An old version without `billing_cycle_days` shows "Cycle not set".
 */
final class InvoiceScheduleBlock extends Block
{
    public const FREQUENCIES = ['per_order' => 'After every order', 'weekly' => 'Weekly', 'fortnightly' => 'Fortnightly', 'monthly' => 'Monthly'];

    public const CYCLES = [14 => 'Every 14 days', 30 => 'Every 30 days'];

    public function type(): string
    {
        return 'invoice_schedule';
    }

    public function label(): string
    {
        return 'Invoice schedule and recipient';
    }

    public function description(): string
    {
        return 'How often the company is invoiced for what it pays, and who receives the invoice.';
    }

    public function part(): ContractPartName
    {
        return ContractPartName::Invoices;
    }

    public function singleton(): bool
    {
        return true;
    }

    public function required(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'frequency' => ['sometimes', Rule::in(array_keys(self::FREQUENCIES))],
            'billing_cycle_days' => ['required', 'integer', Rule::in(array_keys(self::CYCLES))],
            'recipient_name' => self::text(100, false),
            'recipient_email' => ['nullable', 'email:rfc', 'max:150'],
            'payment_terms_days' => ['nullable', 'integer', 'min:0', 'max:120'],
        ];
    }

    public function incompleteFields(array $data): array
    {
        return array_filter([
            'recipient_email' => blank($data['recipient_email'] ?? null) ? 'Add the invoice recipient’s email.' : null,
            'payment_terms_days' => ($data['payment_terms_days'] ?? null) === null || $data['payment_terms_days'] === '' ? 'Add the payment terms in days.' : null,
        ]);
    }

    public function fields(): array
    {
        return [
            Select::make('billing_cycle_days')->label('Billing cycle')->options(self::CYCLES)->default(30)->required()
                ->helperText('Employer-paid orders are billed this many days after delivery. Card-paid items are never billed to the employer.'),
            TextInput::make('recipient_name')->label('Send to (name, optional)')->maxLength(100),
            TextInput::make('recipient_email')->label('Send to (email)')->email()->maxLength(150)->helperText('Invoices are emailed here.'),
            TextInput::make('payment_terms_days')->label('Payment terms (days)')->integer()->minValue(0)->maxValue(120),
        ];
    }
}
