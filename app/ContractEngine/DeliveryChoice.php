<?php

namespace App\ContractEngine;

use App\Enums\DeliveryDestination;
use App\Models\Account;
use App\Models\PersonAddress;

/** One place an order may be sent, worked out on the server by DeliveryRules. */
final readonly class DeliveryChoice
{
    /**
     * @param  string  $key  what the browser sends back, e.g. "branch:12"
     * @param  array{recipient: string, line_one: string, line_two: ?string, suburb: string, state: string, postcode: string, phone: ?string, instructions: ?string}  $address
     */
    public function __construct(
        public string $key,
        public DeliveryDestination $destination,
        public string $name,
        public array $address,
        public bool $needsAddress = false,
        public bool $masked = false,
    ) {}

    /** The wearer has no address yet: checkout shows the address form, then DeliveryRules::saveAddress(). */
    public static function needsAddress(string $personName): self
    {
        return new self('person:new', DeliveryDestination::Person, $personName, [
            'recipient' => '', 'line_one' => '', 'line_two' => null, 'suburb' => '', 'state' => '',
            'postcode' => '', 'phone' => null, 'instructions' => null,
        ], true);
    }

    /** The same choice, shown to someone who may not see the wearer's home address: the key and the saved order address don't change. */
    public function mask(): self
    {
        return new self($this->key, $this->destination, $this->name, $this->address, $this->needsAddress, true);
    }

    /** What the screen shows for the address: the full address, or "Home address on file" and the suburb only. */
    public function addressLabel(): string
    {
        if ($this->masked) {
            return self::maskedLabel($this->address['suburb']);
        }

        $a = $this->address;

        return ($a['recipient'] !== '' ? $a['recipient'].', ' : '').$a['line_one'].($a['line_two'] ? ', '.$a['line_two'] : '')
            .", {$a['suburb']} {$a['state']} {$a['postcode']}";
    }

    public static function maskedLabel(string $suburb): string
    {
        return trim('Home address on file'.($suburb !== '' ? ", {$suburb}" : ''));
    }

    public static function forAccount(DeliveryDestination $destination, Account $account): self
    {
        return new self("{$destination->value}:{$account->id}", $destination, $account->name, [
            'recipient' => (string) $account->address_recipient,
            'line_one' => (string) $account->address_line_one,
            'line_two' => $account->address_line_two,
            'suburb' => (string) $account->address_suburb,
            'state' => (string) $account->address_state?->value,
            'postcode' => (string) $account->address_postcode,
            'phone' => $account->address_phone,
            'instructions' => $account->address_instructions,
        ]);
    }

    public static function forPerson(PersonAddress $address, string $personName): self
    {
        return new self("person:{$address->id}", DeliveryDestination::Person, $personName, [
            'recipient' => $address->recipient,
            'line_one' => $address->line_one,
            'line_two' => $address->line_two,
            'suburb' => $address->suburb,
            'state' => $address->state->value,
            'postcode' => $address->postcode,
            'phone' => $address->phone,
            'instructions' => $address->instructions,
        ]);
    }

    /**
     * The copy kept on the order, in Lunar's order address columns (13A adds order_id and
     * country_id). Later edits to the source address never change it.
     *
     * @return array<string, string|null>
     */
    public function toOrderAddress(): array
    {
        return [
            'type' => 'shipping',
            'first_name' => $this->address['recipient'],
            'company_name' => $this->name,
            'line_one' => $this->address['line_one'],
            'line_two' => $this->address['line_two'],
            'city' => $this->address['suburb'],
            'state' => $this->address['state'],
            'postcode' => $this->address['postcode'],
            'contact_phone' => $this->address['phone'],
            'delivery_instructions' => $this->address['instructions'],
        ];
    }
}
