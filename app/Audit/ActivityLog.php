<?php

namespace App\Audit;

use App\Auth\ClientAccess;
use App\Auth\ClientPermissions;
use App\Auth\PanelAccess;
use App\Auth\StaffContracts;
use App\Models\Audit;
use App\Models\Membership;
use App\Models\Scopes\ContractScope;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Lunar\Admin\Models\Staff;

/**
 * The read-only activity pages' two readers (Task 11B). Nothing here writes: audit rows are append-only.
 *
 * - Staff: the contract scope is lifted by name. The super admin sees every row, including rows with
 *   no contract (sign-in and security events of any user carry none). Any other staff member sees only
 *   rows from the contracts they may see, never a row with no contract.
 * - Client: the ordinary scoped query, so only the current contract. Only rows written by people below
 *   the viewer (ClientAccess::visibleTo) count: never the viewer's own, staff or system rows. A person
 *   without `activity.view` gets an empty query. The screens show who, what, when and the record's
 *   label, never the values, addresses, browser or URL.
 *
 * It is on the contract-scope architecture test's allow-list.
 */
final class ActivityLog
{
    /** Keys whose values are never shown, whatever they hold. */
    private const HIDDEN_KEYS = '/password|secret|token|recovery|remember|api_?key|(^|_)key($|_)|stripe|payment_intent|session_id|refund_id|charge|signature|authorization/i';

    /** Stripe object ids and API keys that turn up inside a value. */
    private const STRIPE_ID = '/\b(?:pi|cs|re|ch|py|evt|cus|pm|seti|sk|pk|rk|whsec)_[A-Za-z0-9_]{6,}/';

    public const HIDDEN = '[hidden]';

    public function __construct(private readonly ClientAccess $access) {}

    /** @return Builder<Audit> */
    public function forStaff(?Staff $staff = null): Builder
    {
        $staff ??= StaffContracts::signedIn();
        $query = Audit::query()->withoutGlobalScope(ContractScope::class)->with('user')->latest('audits.created_at')->latest('audits.id');

        if (PanelAccess::isActiveSuperAdmin($staff)) {
            return $query;
        }

        $ids = StaffContracts::ids($staff);

        return $ids === null ? $query->whereNotNull('audits.contract_id') : $query->whereIn('audits.contract_id', $ids);
    }

    /** @return Builder<Audit> */
    public function forClient(?Membership $me): Builder
    {
        $query = Audit::query()->with('user')->latest('audits.created_at')->latest('audits.id');

        if ($me === null || ! $me->isActive() || ! $this->access->can($me, ClientPermissions::VIEW_ACTIVITY)) {
            return $query->whereIn('audits.id', []);
        }

        $people = $this->access->visibleTo($me)->pluck('user_id')->map(fn (mixed $id): int => (int) $id)->all();

        return $query->where('audits.user_type', (new User)->getMorphClass())->whereIn('audits.user_id', $people);
    }

    /** The person's name for the screens: a client user, a staff member, or "System". */
    public static function actorName(Audit $audit): string
    {
        $actor = $audit->user;

        return match (true) {
            $actor instanceof User => (string) $actor->name,
            $actor instanceof Staff => trim($actor->first_name.' '.$actor->last_name),
            default => 'System',
        };
    }

    /** What happened, in plain words: "Created", "Updated", or the event's own name. */
    public static function eventLabel(Audit $audit): string
    {
        return Str::of($audit->event)->replace('_', ' ')->ucfirst()->toString();
    }

    /** The record's label: its kind and number, for example "Order detail #12". */
    public static function recordLabel(Audit $audit): string
    {
        return Str::headline(class_basename((string) $audit->auditable_type)).' #'.$audit->auditable_id;
    }

    /**
     * The old or new values for staff: secrets and Stripe ids are hidden, also when nested.
     *
     * @param  array<string, mixed>|null  $values
     * @return array<string, mixed>
     */
    public static function masked(?array $values): array
    {
        $out = [];

        foreach ($values ?? [] as $key => $value) {
            $out[$key] = match (true) {
                is_string($key) && preg_match(self::HIDDEN_KEYS, $key) === 1 => self::HIDDEN,
                is_array($value) => self::masked($value),
                is_string($value) => preg_replace(self::STRIPE_ID, self::HIDDEN, $value) ?? self::HIDDEN,
                default => $value,
            };
        }

        return $out;
    }

    /** Text for one line of "what changed", masked, never long. */
    public static function maskedText(mixed $value): string
    {
        $text = is_array($value) ? (string) json_encode(self::masked($value)) : (string) (self::masked(['v' => $value])['v'] ?? '');

        return Str::limit($text, 200);
    }

    /**
     * "field: old → new" lines for staff, secrets hidden.
     *
     * @return list<string>
     */
    public static function changes(Audit $audit): array
    {
        $old = self::masked((array) $audit->old_values);
        $new = self::masked((array) $audit->new_values);
        $lines = [];

        foreach (array_unique([...array_keys($old), ...array_keys($new)]) as $field) {
            $before = array_key_exists($field, $old) ? self::maskedText($old[$field]) : '—';
            $after = array_key_exists($field, $new) ? self::maskedText($new[$field]) : '—';
            $lines[] = "{$field}: {$before} → {$after}";
        }

        return $lines;
    }
}
