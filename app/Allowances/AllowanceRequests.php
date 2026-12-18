<?php

namespace App\Allowances;

use App\Auth\ClientAccess;
use App\Auth\ClientPermissions;
use App\ContractEngine\ContractVersions;
use App\Enums\Payer;
use App\Lunar\Models\OrderLine;
use App\Models\AllowanceAdjustmentRequest;
use App\Models\AllowanceEntry;
use App\Models\AllowanceGroup;
use App\Models\Membership;
use App\Models\OrderDetail;
use App\Orders\OrderRules;
use Illuminate\Support\Facades\DB;
use Lunar\Admin\Models\Staff;

/**
 * Client admins can't change an allowance: they ask, here, and Southern Uniforms staff decide.
 * A request names the person (someone the admin can see: below their level, in their subtree),
 * the group, how many, why, and optionally a paid order line to cover. Approving posts the
 * adjustment; an approved request naming a line is also the client's approval to cover it.
 */
final class AllowanceRequests
{
    public function __construct(private readonly ClientAccess $access, private readonly Allowances $allowances) {}

    public function request(Membership $person, int $groupId, int $quantity, string $reason, ?int $orderLineId, Membership $by): AllowanceAdjustmentRequest
    {
        return DB::transaction(function () use ($person, $groupId, $quantity, $reason, $orderLineId, $by): AllowanceAdjustmentRequest {
            [$actor, $target] = $this->access->lockActorAndTarget($by, $person, ClientPermissions::REQUEST_ALLOWANCES);
            $reason = trim($reason);

            $group = AllowanceGroup::query()->whereKey($groupId)->first();

            if ($group === null) {
                throw new AllowanceRefused('Choose one of this contract’s allowance groups.');
            }

            // A money limit can't be adjusted by hand (Allowances::adjust refuses it), so a request for one could never be applied.
            if ($group->isMoney()) {
                throw new AllowanceRefused('A spending limit can’t be changed by a request. Southern Uniforms changes its rules instead.');
            }

            if ($quantity === 0 || abs($quantity) > 999) {
                throw new AllowanceRefused('Ask for between 1 and 999 items, up or down.');
            }

            if (mb_strlen($reason) < 3 || mb_strlen($reason) > 500) {
                throw new AllowanceRefused('Give a reason (up to 500 characters).');
            }

            if ($orderLineId !== null && ($quantity < 0 || $orderLineId < 1)) {
                throw new AllowanceRefused('Only an increase can be applied to a paid order.');
            }

            // "Apply to a paid order": the line must be this person's own and paid for by card.
            if ($orderLineId !== null && ! OrderLine::query()->whereKey($orderLineId)->where('membership_id', $target->getKey())->where('payer', Payer::Employee->value)->exists()) {
                throw new AllowanceRefused('Choose one of this person’s own items that they paid for by card.');
            }

            // A contract where each person pays for everything has no allowance to cover items with. The order's own
            // version decides. An order with no saved terms (only stubbed orders in tests) falls back to the live
            // version, as Allowances::pinnedVersion does, so the check is never skipped.
            if ($orderLineId !== null) {
                $orderId = (int) OrderLine::query()->whereKey($orderLineId)->value('order_id');
                $detail = OrderDetail::query()->where('order_id', $orderId)->first();
                $version = $detail !== null ? $detail->version : app(ContractVersions::class)->live();

                if ($version !== null && OrderRules::personPaysEverything($version)) {
                    throw new AllowanceRefused('This contract has each person pay for everything by card, so an item on it can’t be covered by an allowance.');
                }
            }

            $request = new AllowanceAdjustmentRequest;
            $request->forceFill([
                'membership_id' => $target->getKey(),
                'allowance_group_id' => $groupId,
                'quantity' => $quantity,
                'reason' => $reason,
                'order_line_id' => $orderLineId,
                'requested_by_membership_id' => $actor->getKey(),
                'status' => AllowanceAdjustmentRequest::PENDING,
            ])->save();

            return $request;
        });
    }

    /** Approves a pending request and posts its adjustment. */
    public function approve(AllowanceAdjustmentRequest $request, Staff $by, ?string $note = null): AllowanceEntry
    {
        return DB::transaction(function () use ($request, $by, $note): AllowanceEntry {
            $actor = StaffActor::assert($by, StaffActor::ADJUST);
            $locked = $this->lockPending($request);
            $requester = Membership::query()->with('user')->find($locked->requested_by_membership_id);
            $person = Membership::query()->findOrFail($locked->membership_id);

            $entry = $this->allowances->adjust(
                $person,
                $locked->allowance_group_id,
                $locked->quantity,
                $locked->reason,
                'Client request #'.$locked->getKey().' by '.($requester?->user->name ?? 'a client admin'),
                null,
                $actor,
                $locked,
            );

            $this->decide($locked, AllowanceAdjustmentRequest::APPROVED, $actor, $note);

            return $entry;
        });
    }

    public function decline(AllowanceAdjustmentRequest $request, Staff $by, string $note): void
    {
        DB::transaction(function () use ($request, $by, $note): void {
            $actor = StaffActor::assert($by, StaffActor::ADJUST);
            $locked = $this->lockPending($request);

            if (mb_strlen(trim($note)) < 3) {
                throw new AllowanceRefused('Say why the request is declined.');
            }

            $this->decide($locked, AllowanceAdjustmentRequest::DECLINED, $actor, $note);
        });
    }

    private function lockPending(AllowanceAdjustmentRequest $request): AllowanceAdjustmentRequest
    {
        $locked = AllowanceAdjustmentRequest::query()->whereKey($request->getKey())->lockForWrite()->firstOrFail();

        if ($locked->status !== AllowanceAdjustmentRequest::PENDING) {
            throw new AllowanceRefused('This request has already been decided.');
        }

        return $locked;
    }

    private function decide(AllowanceAdjustmentRequest $request, string $status, Staff $actor, ?string $note): void
    {
        $note = $note === null ? null : trim($note);

        if ($note !== null && mb_strlen($note) > 500) {
            throw new AllowanceRefused('Keep the note to 500 characters.');
        }

        $request->forceFill([
            'status' => $status,
            'decided_by_staff_id' => $actor->getKey(),
            'decided_at' => now(),
            'decision_note' => $note === '' ? null : $note,
        ])->save();
    }
}
