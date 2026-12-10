<?php

namespace App\ContractEngine\Blocks;

use App\Enums\ContractPartName;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Illuminate\Validation\Rule;

/** When invoices are sent, to whom, and the payment terms. Provisional until the invoices task (15). */
final class InvoiceScheduleBlock extends Block
{
    public const FREQUENCIES = ['per_order' => 'After every order', 'weekly' => 'Weekly', 'fortnightly' => 'Fortnightly', 'monthly' => 'Monthly'];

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
            'frequency' => ['required', Rule::in(array_keys(self::FREQUENCIES))],
            'recipient_name' => self::text(100),
            'recipient_email' => ['required', 'email:rfc', 'max:150'],
            'payment_terms_days' => ['required', 'integer', 'min:0', 'max:120'],
        ];
    }

    public function fields(): array
    {
        return [
            Select::make('frequency')->label('Send invoices')->options(self::FREQUENCIES)->default('monthly')->required(),
            TextInput::make('recipient_name')->label('Send to (name)')->required()->maxLength(100),
            TextInput::make('recipient_email')->label('Send to (email)')->email()->required()->maxLength(150)->helperText('Invoices are emailed here.'),
            TextInput::make('payment_terms_days')->label('Payment terms (days)')->integer()->minValue(0)->maxValue(120)->default(14)->required(),
        ];
    }
}
