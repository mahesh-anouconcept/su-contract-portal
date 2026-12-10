<?php

namespace App\Enums;

/** The nine parts of a contract, in the order the contract is read. */
enum ContractPartName: string
{
    case BasicInfo = 'basic_info';
    case PeopleAccounts = 'people_accounts';
    case ClientAccess = 'client_access';
    case ProductsPrices = 'products_prices';
    case Ordering = 'ordering';
    case Payments = 'payments';
    case Delivery = 'delivery';
    case Returns = 'returns';
    case Invoices = 'invoices';

    public function label(): string
    {
        return match ($this) {
            self::BasicInfo => 'Basic info',
            self::PeopleAccounts => 'People and accounts',
            self::ClientAccess => 'What clients can do',
            self::ProductsPrices => 'Products and prices',
            self::Ordering => 'Ordering',
            self::Payments => 'Payments',
            self::Delivery => 'Delivery',
            self::Returns => 'Returns',
            self::Invoices => 'Invoices',
        };
    }

    /** What the part is for, shown at the top of its tab. */
    public function description(): string
    {
        return match ($this) {
            self::BasicInfo => 'Who the client is and when the contract runs.',
            self::PeopleAccounts => 'What we collect about each person, and how branches work.',
            self::ClientAccess => 'The most the client’s own admins can do in the portal.',
            self::ProductsPrices => 'What this contract sells, at what price, and any logos or decoration.',
            self::Ordering => 'Who can order, yearly allowances, and when an order needs approval.',
            self::Payments => 'Who pays: the company, the person, or both.',
            self::Delivery => 'Where orders can go, and who pays for freight.',
            self::Returns => 'How long people have to return items, and the reasons they can give.',
            self::Invoices => 'When and to whom invoices are sent.',
        };
    }

    /** The one-line reason shown while the part is empty. */
    public function emptyReason(): string
    {
        return match ($this) {
            self::BasicInfo => 'A contract can’t go live without the client’s details.',
            self::PeopleAccounts => 'A contract can’t go live until you say what we collect about people.',
            self::ClientAccess => 'A contract can’t go live without the list of what clients can do.',
            self::ProductsPrices => 'A contract can’t go live without products and prices.',
            self::Ordering => 'A contract can’t go live without an ordering rule.',
            self::Payments => 'A contract can’t go live without saying who pays.',
            self::Delivery => 'A contract can’t go live without a delivery rule.',
            self::Returns => 'A contract can’t go live without a returns rule.',
            self::Invoices => 'A contract can’t go live without an invoice rule.',
        };
    }

    public function icon(): string
    {
        return match ($this) {
            self::BasicInfo => 'heroicon-o-identification',
            self::PeopleAccounts => 'heroicon-o-user-group',
            self::ClientAccess => 'heroicon-o-key',
            self::ProductsPrices => 'heroicon-o-shopping-bag',
            self::Ordering => 'heroicon-o-shopping-cart',
            self::Payments => 'heroicon-o-credit-card',
            self::Delivery => 'heroicon-o-truck',
            self::Returns => 'heroicon-o-arrow-uturn-left',
            self::Invoices => 'heroicon-o-document-text',
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $part): string => $part->value, self::cases());
    }
}
