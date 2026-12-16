<?php

namespace App\ContractEngine;

use App\Models\BusinessDetails;
use App\Models\Contract;
use App\Support\ContractContext;

/**
 * One name for clients. Everything a client sees (emails, slips, the top bar, the sign-in page, invoices, the help menu) reads
 * the contract's LIVE version here. The internal label (contracts.name) never reaches a client, and a draft rename
 * does not reach them before it is published. Before the first publish nobody outside staff uses the contract, so staff
 * previews show the draft legal name. A help block saved before the "use Southern Uniforms' details" switch holds its own
 * contact; with no help block at all, Business details are used; if those are empty, people are told to contact Southern Uniforms.
 *
 * @phpstan-type Help array{email: string|null, phone: string|null, hours: string|null, note: string|null, own: bool}
 */
final class ClientIdentity
{
    public const FALLBACK_NAME = 'Southern Uniforms';

    public const FALLBACK_HELP = 'Contact Southern Uniforms';

    public function __construct(private readonly ContractContext $context, private readonly ContractVersions $versions) {}

    /** The client's legal name, as clients see it. */
    public function legalName(Contract $contract): string
    {
        $snapshot = $this->liveSnapshot($contract);

        if ($snapshot === null) {
            return self::text($contract->client_name) ?? self::FALLBACK_NAME;
        }

        return self::text($this->block($snapshot, 'client_details')['client_name'] ?? null) ?? self::FALLBACK_NAME;
    }

    /** The main contact's email in the live version, or null. */
    public function contactEmail(Contract $contract): ?string
    {
        $snapshot = $this->liveSnapshot($contract);

        return $snapshot === null ? null : self::text($this->block($snapshot, 'client_details')['contact_email'] ?? null);
    }

    /**
     * Who people contact for help, from the live version, and whether it is the contract's own contact.
     *
     * @return Help
     */
    public function helpContact(Contract $contract): array
    {
        $snapshot = $this->liveSnapshot($contract);
        $help = $snapshot === null ? null : $this->block($snapshot, 'help_contact');

        if ($help !== null && ($help['use_business_details'] ?? false) !== true) {
            return [
                'email' => self::text($help['email'] ?? null), 'phone' => self::text($help['phone'] ?? null),
                'hours' => self::text($help['hours'] ?? null), 'note' => self::text($help['note'] ?? null), 'own' => true,
            ];
        }

        $business = BusinessDetails::query()->first();

        return [
            'email' => self::text($business?->email), 'phone' => self::text($business?->phone), 'hours' => null,
            'note' => $help === null ? null : self::text($help['note'] ?? null), 'own' => false,
        ];
    }

    /** @return array<string, mixed>|null */
    private function liveSnapshot(Contract $contract): ?array
    {
        // An unsaved contract has no versions.
        return $contract->getKey() === null ? null : $this->context->run($contract, fn (): ?array => $this->versions->live()?->snapshot);
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @return array<string, mixed>|null
     */
    private function block(array $snapshot, string $type): ?array
    {
        foreach ((array) ($snapshot['parts'] ?? []) as $blocks) {
            foreach ((array) $blocks as $block) {
                if (($block['type'] ?? null) === $type) {
                    return (array) ($block['data'] ?? []);
                }
            }
        }

        return null;
    }

    private static function text(mixed $value): ?string
    {
        $text = is_string($value) ? trim((string) preg_replace('/\p{Cc}/u', '', $value)) : '';

        return $text === '' ? null : $text;
    }
}
