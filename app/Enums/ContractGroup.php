<?php

namespace App\Enums;

/**
 * The nine groups of the contract editor, in reading order. A group is the screen arrangement: each block
 * of the nine stored parts belongs to exactly one group. Storage, versions and snapshots do not change.
 */
enum ContractGroup: string
{
    case Client = 'client';
    case Accounts = 'accounts';
    case People = 'people';
    case Catalogue = 'catalogue';
    case Ordering = 'ordering';
    case Payment = 'payment';
    case Delivery = 'delivery';
    case Returns = 'returns';
    case Invoicing = 'invoicing';

    public function number(): int
    {
        return array_search($this, self::cases(), true) + 1;
    }

    public function label(): string
    {
        return match ($this) {
            self::Client => 'Client',
            self::Accounts => 'Accounts and access',
            self::People => 'People',
            self::Catalogue => 'Catalogue and pricing',
            self::Ordering => 'Ordering',
            self::Payment => 'Payment',
            self::Delivery => 'Delivery',
            self::Returns => 'Returns',
            self::Invoicing => 'Invoicing',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Client => 'Who the client is, when the contract runs, and where people get help. Clients see the legal name; the internal label is for staff only.',
            self::Accounts => 'Head office and branches, who manages them, and the most the client’s own admins can do.',
            self::People => 'What we collect about each person, and how people join.',
            self::Catalogue => 'What this contract sells, at what price, and any decoration.',
            self::Ordering => 'Who can order, yearly allowances, approvals and checkout fields.',
            self::Payment => 'Who pays: the company, the person, or both.',
            self::Delivery => 'Where orders can go, and the default.',
            self::Returns => 'How long people have to return items, and the reasons they can give.',
            self::Invoicing => 'How often the client is invoiced, who receives the invoice, and the payment terms.',
        };
    }

    /**
     * The blocks this group holds, as part name => block types.
     *
     * @return array<string, list<string>>
     */
    public function blocks(): array
    {
        return match ($this) {
            self::Client => ['basic_info' => ['client_details', 'contract_dates', 'help_contact']],
            self::Accounts => ['people_accounts' => ['branches', 'structure_limits'], 'client_access' => ['access_ceiling']],
            self::People => ['people_accounts' => ['staff_details']],
            self::Catalogue => ['products_prices' => ['products', 'decoration']],
            self::Ordering => ['ordering' => ['who_can_order', 'allowance', 'approval', 'custom_fields']],
            self::Payment => ['payments' => ['who_pays']],
            self::Delivery => ['delivery' => ['delivery', 'freight']],
            self::Returns => ['returns' => ['returns']],
            self::Invoicing => ['invoices' => ['invoice_schedule']],
        };
    }

    /** Is this group's content edited inside the new editor (CB1), not only summarised? */
    public function editsHere(): bool
    {
        return in_array($this, [self::Client, self::Accounts, self::People, self::Catalogue, self::Ordering, self::Payment, self::Delivery, self::Returns, self::Invoicing], true);
    }

    /** Can the editor save this block, in this group? The allow-list an autosave is checked against. */
    public function holds(ContractPartName $part, string $type): bool
    {
        return $this->editsHere() && in_array($type, $this->blocks()[$part->value] ?? [], true);
    }

    public function next(): ?self
    {
        return self::cases()[$this->number()] ?? null;
    }

    public function previous(): ?self
    {
        return $this->number() === 1 ? null : self::cases()[$this->number() - 2];
    }

    /** The group that holds a part's blocks (the first, when two groups share a part). */
    public static function forPart(ContractPartName $part): self
    {
        foreach (self::cases() as $group) {
            if (array_key_exists($part->value, $group->blocks())) {
                return $group;
            }
        }

        return self::Client;
    }
}
