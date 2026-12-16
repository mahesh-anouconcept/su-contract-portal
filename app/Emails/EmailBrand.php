<?php

namespace App\Emails;

use App\ContractEngine\ClientIdentity;
use App\Models\Contract;

/**
 * The look of one email: logo, colour and who it is "for". Contract emails say which contract
 * they belong to. The contract's own logo and colours replace the placeholder when task 7 stores them.
 */
final readonly class EmailBrand
{
    public function __construct(
        public string $name,
        public string $logoUrl,
        public string $colour,
        public ?string $contractName = null,
    ) {}

    public static function for(?Contract $contract): self
    {
        return new self(
            (string) config('emails.brand.name'),
            asset((string) config('emails.brand.logo')),
            (string) config('emails.brand.colour'),
            $contract === null ? null : app(ClientIdentity::class)->legalName($contract),
        );
    }
}
