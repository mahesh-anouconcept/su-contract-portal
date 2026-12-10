<?php

namespace App\ContractEngine;

use App\Auth\ClientAccess;
use App\Auth\ClientPermissions;
use App\Emails\ContractEmails;
use App\Enums\AustralianState;
use App\Enums\DeliveryDestination;
use App\Enums\EmailType;
use App\Models\Contract;
use App\Models\Membership;
use App\Models\PersonAddress;
use App\Models\User;
use App\Notifications\AddressReminder;
use App\Support\AddressSuggestions;
use App\Support\ContractContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Lunar\Admin\Models\Staff;

/**
 * People's own delivery addresses (task 12D). Who may change a person's addresses:
 * - the person themselves (active, with MFA);
 * - a client admin above them in their own branches (see down, never sideways or up), holding
 *   "Add and change their team's delivery addresses" within the contract's ceiling;
 * - Southern Uniforms staff with "Change people's delivery addresses".
 * The same people may read them. Every write re-reads the actor and the person under row locks
 * and is audited; a refused or invalid write changes nothing.
 *
 * A person has at most one default address (the database enforces it too). Their first address
 * becomes the default, and deleting the default promotes their oldest remaining address.
 */
final class PersonAddresses
{
    public const STAFF_VIEW_PERMISSION = 'ViewAny:PersonAddress';

    public const STAFF_PERMISSION = 'Update:PersonAddress';

    public const MAX_PER_PERSON = 5;

    public const REMINDER_EVERY_DAYS = 7;

    /** How long the link in a reminder keeps working. */
    private const REMINDER_LINK_DAYS = 30;

    public function __construct(
        private readonly ClientAccess $access,
        private readonly AddressSuggestions $suggestions,
        private readonly ContractContext $context,
        private readonly ContractVersions $versions,
        private readonly ContractEmails $emails,
    ) {}

    /**
     * Adds an address for the person ($address null) or changes one of theirs.
     *
     * @param  array<mixed>  $input  PersonAddress::FIELDS, is_default and gnaf_pid
     * @param  bool  $firstOnly  refuse, under the lock, if the person already has an address (checkout)
     */
    public function save(Membership $person, ?PersonAddress $address, array $input, Membership|Staff $by, bool $firstOnly = false): PersonAddress
    {
        $valid = $this->validate($input);

        return DB::transaction(function () use ($person, $address, $valid, $by, $firstOnly): PersonAddress {
            $owner = $this->lockOwner($person, $by);

            if ($address === null) {
                if ($firstOnly && PersonAddress::query()->where('membership_id', $owner->id)->exists()) {
                    throw new ContractRulesRefused('This person already has a delivery address.');
                }

                if (PersonAddress::query()->where('membership_id', $owner->id)->count() >= self::MAX_PER_PERSON) {
                    throw new ContractRulesRefused('A person can keep up to '.self::MAX_PER_PERSON.' addresses. Change or delete one instead.');
                }

                $row = new PersonAddress;
                $row->forceFill(['membership_id' => $owner->id]);
            } else {
                $row = $this->lockAddressOf($owner, $address);
            }

            $makeDefault = $valid['is_default'] || $row->is_default
                || ! PersonAddress::query()->where('membership_id', $owner->id)->where('is_default', true)->exists();
            unset($valid['is_default']);

            if ($makeDefault) {
                $this->clearDefault($owner, $row->id);
            }

            $row->forceFill([...$valid, 'is_default' => $makeDefault])->save();

            return $row;
        });
    }

    public function makeDefault(PersonAddress $address, Membership|Staff $by): void
    {
        DB::transaction(function () use ($address, $by): void {
            $owner = $this->lockOwner($this->ownerOf($address), $by);
            $row = $this->lockAddressOf($owner, $address);

            if (! $row->is_default) {
                $this->clearDefault($owner, $row->id);
                $row->forceFill(['is_default' => true])->save();
            }
        });
    }

    public function delete(PersonAddress $address, Membership|Staff $by): void
    {
        DB::transaction(function () use ($address, $by): void {
            $owner = $this->lockOwner($this->ownerOf($address), $by);
            $row = $this->lockAddressOf($owner, $address);
            $wasDefault = $row->is_default;
            $row->delete();

            if ($wasDefault) {
                PersonAddress::query()->where('membership_id', $owner->id)->orderBy('id')->lockForUpdate()->first()
                    ?->forceFill(['is_default' => true])->save();
            }
        });
    }

    /**
     * The person's addresses, default first, for someone allowed to see them.
     *
     * @return Collection<int, PersonAddress>
     */
    public function of(Membership $person, Membership|Staff $by): Collection
    {
        if (! $this->maySee($person, $by)) {
            throw new AuthorizationException('You don’t have permission to do that.');
        }

        return PersonAddress::query()->where('membership_id', $person->id)->orderByDesc('is_default')->orderBy('id')->get();
    }

    /**
     * Should this person be asked for an address? Yes while the live contract version delivers to
     * people's own addresses and they have none. (Ordering is blocked in DeliveryRules too.)
     */
    public function needsAddress(Membership $person): bool
    {
        $version = $this->versions->live();

        return $version !== null
            && in_array(DeliveryDestination::Person, ContractSnapshot::deliveryDestinations($version->snapshot), true)
            && ! $this->hasAddress($person);
    }

    public function hasAddress(Membership $person): bool
    {
        return PersonAddress::query()->where('membership_id', $person->id)->exists();
    }

    /** May $by read or change this person's addresses? For hiding buttons; writes check again under locks. */
    public function maySee(Membership $person, Membership|Staff $by): bool
    {
        if ($by instanceof Staff) {
            return $by->can(self::STAFF_VIEW_PERMISSION) || $by->can(self::STAFF_PERMISSION);
        }

        return $by->is($person)
            ? $by->isActive()
            : $this->access->can($by, ClientPermissions::MANAGE_ADDRESSES) && $this->access->canSee($by, $person);
    }

    /**
     * Emails "Please add your delivery address" (Task 17's AddressReminder: the contract's switch,
     * brand and audit apply) to the people this admin can see who have none, skipping anyone
     * reminded in the last week. Returns how many were sent: none when the contract switched it off.
     */
    public function sendReminders(Membership $by): int
    {
        $reminded = DB::transaction(function () use ($by): Collection {
            $actor = $this->access->actor($by, ClientPermissions::MANAGE_ADDRESSES);

            if (! $this->emails->isEnabled(Contract::query()->findOrFail($this->context->id()), EmailType::AddressReminder)) {
                return new Collection;
            }

            $ids = $this->access->visibleTo($actor)->filter(fn (Membership $person): bool => $person->isActive() && ! $person->is_recipient)->pluck('id');
            $cutoff = now()->subDays(self::REMINDER_EVERY_DAYS);

            return Membership::query()->whereKey($ids)->whereDoesntHave('addresses')->orderBy('id')->lockForUpdate()->get()
                ->filter(fn (Membership $person): bool => $person->address_reminder_sent_at === null || $person->address_reminder_sent_at->lte($cutoff))
                ->filter(fn (Membership $person): bool => User::query()->whereKey($person->user_id)->whereNotNull('activated_at')->exists())
                ->each(fn (Membership $person): bool => $person->forceFill(['address_reminder_sent_at' => now()])->save())
                ->values();
        });

        if ($reminded->isNotEmpty()) {
            Notification::send(
                User::query()->whereKey($reminded->pluck('user_id'))->get(),
                new AddressReminder($this->context->id(), URL::temporarySignedRoute('filament.portal.pages.my-details', now()->addDays(self::REMINDER_LINK_DAYS))),
            );
        }

        return $reminded->count();
    }

    /**
     * The person re-read under a row lock, once the actor may change their addresses.
     */
    private function lockOwner(Membership $person, Membership|Staff $by): Membership
    {
        if ($by instanceof Staff) {
            StaffActor::require($by, self::STAFF_PERMISSION);

            return Membership::query()->whereKey($person->getKey())->lockForUpdate()->first()
                ?? throw new AuthorizationException('You don’t have permission to do that.');
        }

        if ($by->is($person)) {
            return $this->access->actor($by);
        }

        return $this->access->lockActorAndTarget($by, $person, ClientPermissions::MANAGE_ADDRESSES)[1];
    }

    private function ownerOf(PersonAddress $address): Membership
    {
        return Membership::query()->whereKey($address->membership_id)->first()
            ?? throw new AuthorizationException('You don’t have permission to do that.');
    }

    /** The address re-read under a lock, and only if it is this person's. */
    private function lockAddressOf(Membership $owner, PersonAddress $address): PersonAddress
    {
        return PersonAddress::query()->whereKey($address->getKey())->where('membership_id', $owner->id)->lockForUpdate()->first()
            ?? throw new AuthorizationException('You don’t have permission to do that.');
    }

    /** Clears the person's other default, one audited save at a time. */
    private function clearDefault(Membership $owner, ?int $except): void
    {
        PersonAddress::query()->where('membership_id', $owner->id)->where('is_default', true)
            ->when($except !== null, fn ($query) => $query->whereKeyNot($except))
            ->lockForUpdate()->get()
            ->each(fn (PersonAddress $other): bool => $other->forceFill(['is_default' => false])->save());
    }

    /** @return array<string, list<mixed>> */
    public static function rules(): array
    {
        return [
            'label' => ['required', 'string', 'max:30'],
            'recipient' => ['required', 'string', 'max:100'],
            'line_one' => ['required', 'string', 'max:100'],
            'line_two' => ['nullable', 'string', 'max:100'],
            'suburb' => ['required', 'string', 'max:60'],
            'state' => ['required', Rule::enum(AustralianState::class)],
            'postcode' => ['required', 'regex:/^\d{4}$/'],
            'phone' => ['nullable', 'string', 'max:20', 'regex:/^[0-9 +()-]+$/'],
            'instructions' => ['nullable', 'string', 'max:200'],
            'is_default' => ['boolean'],
            'gnaf_pid' => ['nullable', 'string', 'max:20', 'regex:/^[A-Z0-9]+$/'],
        ];
    }

    /**
     * Plain text, validated, with the postcode in the state and the suburb known to G-NAF. A
     * G-NAF id is kept only if the fields still match that address (never trusted from the browser).
     *
     * @param  array<mixed>  $input
     * @return array<string, mixed>
     */
    private function validate(array $input): array
    {
        $plain = array_map(fn (mixed $value): mixed => is_string($value) ? (ContractSnapshot::plain($value) ?: null) : $value, $input);

        $valid = Validator::make($plain, self::rules())
            ->after(function ($validator) use ($plain): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                $state = AustralianState::from((string) $plain['state']);

                if (! $state->hasPostcode((string) $plain['postcode'])) {
                    $validator->errors()->add('postcode', 'This postcode isn’t in '.$state->label().'.');
                } elseif (! $this->suggestions->suburbExists((string) $plain['suburb'], $state, (string) $plain['postcode'])) {
                    $validator->errors()->add('suburb', 'We can’t find this suburb with this postcode. Check the spelling or pick a suggestion.');
                }
            })
            ->validate();

        $fields = ['is_default' => (bool) ($valid['is_default'] ?? false)];

        foreach (PersonAddress::FIELDS as $field) {
            $fields[$field] = $valid[$field] ?? null;
        }

        $fields['gnaf_pid'] = $this->matchingGnafPid($valid);

        return $fields;
    }

    /** @param  array<string, mixed>  $valid */
    private function matchingGnafPid(array $valid): ?string
    {
        $picked = isset($valid['gnaf_pid']) ? $this->suggestions->find((string) $valid['gnaf_pid']) : null;

        $matches = $picked !== null
            && $picked['line_one'] === $valid['line_one']
            && mb_strtoupper($picked['suburb']) === mb_strtoupper((string) $valid['suburb'])
            && $picked['state'] === $valid['state']
            && $picked['postcode'] === $valid['postcode'];

        return $matches ? $picked['gnaf_pid'] : null;
    }
}
