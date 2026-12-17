<?php

namespace App\ContractEngine\Blocks;

use App\Enums\ContractPartName;
use Filament\Forms\Components\Radio;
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

    public const MAIN_CONTACT = 'main_contact';

    public const SOMEONE_ELSE = 'someone_else';

    public const RECIPIENT_TIPS = [
        self::MAIN_CONTACT => 'Invoices go to the name and email in Client details. If that contact changes, so does the invoice address.',
        self::SOMEONE_ELSE => 'Invoices go to the name and email you enter here, for example an accounts team.',
    ];

    public const NO_CONTACT_EMAIL = 'Add the main contact’s email in Client details, or choose “Someone else” to send invoices to.';

    public const RECIPIENTS = [self::MAIN_CONTACT => 'Main contact', self::SOMEONE_ELSE => 'Someone else'];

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
            'recipient_mode' => ['nullable', Rule::in(array_keys(self::RECIPIENTS))],
            'recipient_name' => ['nullable', 'required_unless:recipient_mode,'.self::MAIN_CONTACT, 'string', 'max:100'],
            'recipient_email' => ['nullable', 'required_unless:recipient_mode,'.self::MAIN_CONTACT, 'email:rfc', 'max:150'],
            'payment_terms_days' => ['required', 'integer', 'min:0', 'max:120'],
        ];
    }

    /**
     * "Main contact" keeps no name or email of its own (they come from Client details when an invoice is made); "Someone else" keeps both.
     * A version saved before the choice existed has no mode: it keeps its values and the mode is read from them (modeOf).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function normalise(array $data): array
    {
        if (($data['recipient_mode'] ?? null) === null) {
            unset($data['recipient_mode']);

            return $data;
        }

        if ($data['recipient_mode'] === self::MAIN_CONTACT) {
            $data['recipient_name'] = null;
            $data['recipient_email'] = null;
        }

        return $data;
    }

    /**
     * Who receives the invoice. One rule for sending, the contract overview and the form: "Main contact" is Client details' contact (its name,
     * else the client's name) and email; "Someone else" is the stored name and email. A block saved before the choice existed has no mode: it
     * is "Main contact" when its name and email are the main contact's, otherwise "Someone else" with its own values.
     *
     * @param  array<string, mixed>  $data  the invoice schedule block's data
     * @param  array<string, mixed>  $client  the client details block's data
     * @return array{mode: string, name: string|null, email: string|null}
     */
    public static function recipient(array $data, array $client): array
    {
        $mode = self::modeOf($data, $client);

        if ($mode === self::SOMEONE_ELSE) {
            return ['mode' => $mode, 'name' => isset($data['recipient_name']) ? (string) $data['recipient_name'] : null, 'email' => isset($data['recipient_email']) ? (string) $data['recipient_email'] : null];
        }

        $name = trim((string) ($client['contact_name'] ?? '')) ?: trim((string) ($client['client_name'] ?? ''));
        $email = trim((string) ($client['contact_email'] ?? ''));

        return ['mode' => $mode, 'name' => $name === '' ? null : $name, 'email' => $email === '' ? null : $email];
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $client
     */
    public static function modeOf(array $data, array $client): string
    {
        $stored = $data['recipient_mode'] ?? null;

        if (is_string($stored) && isset(self::RECIPIENTS[$stored])) {
            return $stored;
        }

        $email = mb_strtolower(trim((string) ($data['recipient_email'] ?? '')));
        $contact = mb_strtolower(trim((string) ($client['contact_email'] ?? '')));
        $name = mb_strtolower(trim((string) ($data['recipient_name'] ?? '')));
        $contactName = mb_strtolower(trim((string) ($client['contact_name'] ?? '')));

        return $email !== '' && $email === $contact && ($contactName === '' || $name === $contactName) ? self::MAIN_CONTACT : self::SOMEONE_ELSE;
    }

    /**
     * Invoices go to the main contact but Client details holds no contact email: the invoice could not be sent.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $client
     */
    public static function lacksContactEmail(array $data, array $client): bool
    {
        $recipient = self::recipient($data, $client);

        return $recipient['mode'] === self::MAIN_CONTACT && $recipient['email'] === null;
    }

    public function fields(): array
    {
        return [
            Select::make('billing_cycle_days')->label('Billing cycle')->options(self::CYCLES)->default(30)->required()
                ->hintIcon('heroicon-o-information-circle', tooltip: 'Employer-paid orders are billed this many days after delivery. Card-paid items are never billed to the employer.'),
            Radio::make('recipient_mode')->label('Send invoices to')->options(OptionHints::options(self::RECIPIENTS, self::RECIPIENT_TIPS))->default(self::MAIN_CONTACT)->required()->live()
                ->hintIcon('heroicon-o-information-circle', tooltip: 'Main contact uses the name and email in Client details. Invoices are emailed to the address chosen here.'),
            TextInput::make('recipient_name')->label('Name')->maxLength(100)
                ->visible(fn ($get): bool => $get('recipient_mode') === self::SOMEONE_ELSE)->required(fn ($get): bool => $get('recipient_mode') === self::SOMEONE_ELSE),
            TextInput::make('recipient_email')->label('Email')->email()->maxLength(150)
                ->visible(fn ($get): bool => $get('recipient_mode') === self::SOMEONE_ELSE)->required(fn ($get): bool => $get('recipient_mode') === self::SOMEONE_ELSE),
            TextInput::make('payment_terms_days')->label('Payment terms (days)')->integer()->minValue(0)->maxValue(120)->default(14)->required(),
        ];
    }
}
