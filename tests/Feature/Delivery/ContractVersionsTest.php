<?php

use App\ContractEngine\ContractRulesRefused;
use App\ContractEngine\ContractVersions;
use App\ContractEngine\TimeWindows;
use App\Enums\AllowanceMode;
use App\Enums\ContractStatus;
use App\Exceptions\ContractMismatch;
use App\Exceptions\MissingContractContext;
use App\Models\Audit;
use App\Models\Contract;
use App\Models\ContractVersion;
use App\Models\OrderDetail;
use App\Support\ContractContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Lunar\Admin\Models\Staff;

/**
 * This file tests the version service and the snapshot checks themselves, below the builder, so it
 * freezes parts directly. No rule of the order engine is read from a version made here.
 *
 * @param  array<string, mixed>|null  $parts
 * @param  array<string, int>  $windows
 */
function publishSnapshotDirect(?array $parts = null, array $windows = [], ?string $on = null, AllowanceMode $mode = AllowanceMode::NextReset, ?Staff $by = null): ContractVersion
{
    $by ??= superAdmin();

    return asStaff($by, fn () => app(ContractVersions::class)->publish(
        $parts ?? contractParts(), $windows, $on ?? now('Australia/Sydney')->toDateString(), $mode, $by,
    ));
}

beforeEach(function () {
    $this->world = clientWorld(published: false);
    $this->versions = app(ContractVersions::class);
});

afterEach(fn () => Carbon::setTestNow());

describe('publishing', function () {
    it('numbers versions per contract, starts them at Sydney midnight and audits them', function () {
        Carbon::setTestNow('2027-01-05 03:00:00'); // 2:00 pm in Sydney
        $v1 = publishSnapshotDirect();
        $v2 = publishSnapshotDirect(on: '2027-01-20');

        expect($v1->number)->toBe(1)->and($v2->number)->toBe(2)
            ->and($v1->effective_from->toIso8601String())->toBe('2027-01-04T13:00:00+00:00') // midnight 5 Jan, Sydney (AEDT)
            ->and($v2->effective_from->toIso8601String())->toBe('2027-01-19T13:00:00+00:00')
            ->and($v1->published_by)->not->toBeNull()
            ->and($v1->snapshot['windows'])->toBe(['order_edit_hours' => 24, 'return_days' => 30, 'approval_expiry_days' => 14, 'cover_days' => 60]);

        $audit = Audit::query()->where('auditable_type', ContractVersion::class)->where('auditable_id', $v1->id)->sole();
        expect($audit->event)->toBe('created')->and($audit->contract_id)->toBe($this->world['contract']->id);

        $other = Contract::factory()->create();
        expect(inContract($other, fn () => publishSnapshotDirect())->number)->toBe(1);
    });

    it('refuses a start date in the past or not a date, and an ended contract', function (string $date) {
        Carbon::setTestNow('2027-01-05 03:00:00');
        publishSnapshotDirect(on: $date);
    })->with(['yesterday in Sydney' => '2027-01-04', 'not a date' => '2027-02-30', 'garbage' => 'soon'])
        ->throws(ContractRulesRefused::class);

    it('refuses publishing an ended or archived contract', function (ContractStatus $status) {
        $this->world['contract']->forceFill(['status' => $status])->save();
        publishSnapshotDirect();
    })->with([ContractStatus::Ended, ContractStatus::Archived])->throws(ContractRulesRefused::class, 'ended');

    it('lets only signed-in active staff with MFA and the publish permission publish', function () {
        $allowed = staffWith([ContractVersions::PUBLISH_PERMISSION]);
        expect(publishSnapshotDirect(by: $allowed)->number)->toBe(1);

        $refused = [
            'no permission' => staffWith([ContractVersions::VIEW_PERMISSION]),
            'no MFA' => staffWith([ContractVersions::PUBLISH_PERMISSION], ['app_authentication_secret' => null]),
            'deactivated' => staffWith([ContractVersions::PUBLISH_PERMISSION], ['deactivated_at' => now()]),
        ];

        foreach ($refused as $why => $staff) {
            expect(fn () => publishSnapshotDirect(by: $staff))->toThrow(AuthorizationException::class, $why === '' ? null : 'permission');
        }

        // Signed in as someone else: the actor must be the signed-in person.
        $other = staffWith([ContractVersions::PUBLISH_PERMISSION]);
        expect(fn () => asStaff($other, fn () => $this->versions->publish(contractParts(), [], now('Australia/Sydney')->toDateString(), AllowanceMode::NextReset, $allowed)))
            ->toThrow(AuthorizationException::class);

        expect(ContractVersion::query()->count())->toBe(1);
    });

    it('refuses a client person publishing', function () {
        actAs($this->world['owner']);
        $this->versions->publish(contractParts(), [], now('Australia/Sydney')->toDateString(), AllowanceMode::NextReset, superAdmin());
    })->throws(AuthorizationException::class);

    it('needs a contract context', function () {
        app(ContractContext::class)->clear();
        publishSnapshotDirect();
    })->throws(MissingContractContext::class);
});

describe('a published version never changes', function () {
    it('refuses changing or deleting a version through the model', function () {
        $version = publishSnapshotDirect();

        expect(fn () => $version->forceFill(['number' => 9])->save())->toThrow(LogicException::class, 'can’t be changed')
            ->and(fn () => $version->delete())->toThrow(LogicException::class, 'can’t be deleted');
    });

    it('refuses UPDATE, DELETE and TRUNCATE at the database', function (string $statement) {
        $version = publishSnapshotDirect();

        expect(fn () => DB::transaction(fn () => match ($statement) {
            'update' => DB::table('contract_versions')->where('id', $version->id)->update(['number' => 9]),
            'delete' => DB::table('contract_versions')->where('id', $version->id)->delete(),
            'truncate' => DB::table('contract_versions')->truncate(),
        }))->toThrow(QueryException::class, 'append-only');

        expect(DB::table('contract_versions')->where('id', $version->id)->value('number'))->toBe(1);
    })->with(['update', 'delete', 'truncate']);

    it('refuses TRUNCATE on order details at the database', function () {
        expect(fn () => DB::transaction(fn () => DB::table('order_details')->truncate()))
            ->toThrow(QueryException::class, 'never deleted');
    });

    it('gives the app database role no UPDATE, DELETE or TRUNCATE on versions', function () {
        $role = config('audit.app_role');

        if (! is_string($role) || $role === '' || DB::table('pg_roles')->where('rolname', $role)->doesntExist()) {
            $this->markTestSkipped('No app database role configured.');
        }

        foreach (['UPDATE', 'DELETE', 'TRUNCATE'] as $privilege) {
            expect(DB::table('information_schema.role_table_grants')->where('grantee', $role)->where('table_name', 'contract_versions')->where('privilege_type', $privilege)->exists())->toBeFalse();
        }
    });
});

describe('the live version', function () {
    it('is the highest-numbered version that has started; a scheduled one waits for its day', function () {
        Carbon::setTestNow('2027-01-05 03:00:00');
        expect($this->versions->live())->toBeNull();

        $v1 = publishSnapshotDirect();
        $v2 = publishSnapshotDirect(on: '2027-01-20');

        expect($this->versions->live()->id)->toBe($v1->id);

        Carbon::setTestNow('2027-01-19 12:59:59'); // 11:59:59 pm on 19 Jan in Sydney
        expect($this->versions->live()->id)->toBe($v1->id);

        Carbon::setTestNow('2027-01-19 13:00:00'); // midnight, 20 Jan in Sydney
        expect($this->versions->live()->id)->toBe($v2->id);
    });

    it('lets a newer version replace one still scheduled', function () {
        Carbon::setTestNow('2027-01-05 03:00:00');
        publishSnapshotDirect();
        publishSnapshotDirect(on: '2027-01-20');
        $v3 = publishSnapshotDirect();

        expect($this->versions->live()->id)->toBe($v3->id);
        Carbon::setTestNow('2027-02-01 00:00:00');
        expect($this->versions->live()->id)->toBe($v3->id);
    });

    it('is per contract', function () {
        $mine = publishSnapshotDirect();
        inContract(Contract::factory()->create(), fn () => publishSnapshotDirect());

        expect($this->versions->live()->id)->toBe($mine->id);
    });
});

describe('allowance changes on publish', function () {
    it('reports "apply now" changes only once the version is live, and never for "from next reset"', function () {
        Carbon::setTestNow('2027-01-05 03:00:00');
        publishSnapshotDirect(mode: AllowanceMode::NextReset);
        expect($this->versions->allowanceChangesDueNow())->toBeNull();

        $future = publishSnapshotDirect(on: '2027-01-20', mode: AllowanceMode::ApplyNow);
        expect($future->allowance_mode)->toBe(AllowanceMode::ApplyNow)
            ->and($this->versions->allowanceChangesDueNow())->toBeNull();

        Carbon::setTestNow('2027-01-20 00:00:00');
        expect($this->versions->allowanceChangesDueNow()?->id)->toBe($future->id);

        publishSnapshotDirect(mode: AllowanceMode::NextReset);
        expect($this->versions->allowanceChangesDueNow())->toBeNull();
    });
});

describe('orders keep their version', function () {
    it('pins an order to the live version and keeps judging it by that version after v2', function () {
        Carbon::setTestNow('2027-01-05 03:00:00');
        $v1 = publishSnapshotDirect(windows: ['approval_expiry_days' => 14]);
        actAs($this->world['eastUser']);
        $order = lunarOrder();

        $detail = $this->versions->pinOrder($order->id, []);
        expect($detail->contract_version_id)->toBe($v1->id);

        // v2 shortens approval expiry while the order waits for approval.
        $v2 = publishSnapshotDirect(windows: ['approval_expiry_days' => 3]);
        expect($this->versions->live()->id)->toBe($v2->id);

        $pinned = $this->versions->forOrder($order->id);
        $submitted = Carbon::parse('2027-01-05 03:00:00');
        expect($pinned->id)->toBe($v1->id)
            ->and(TimeWindows::of($pinned)->approvalExpiresAt($submitted)->toIso8601String())->toBe('2027-01-19T03:00:00+00:00');

        $audit = Audit::query()->where('auditable_type', OrderDetail::class)->where('auditable_id', $detail->id)->sole();
        expect($audit->contract_id)->toBe($this->world['contract']->id)->and($audit->new_values['contract_version_id'])->toBe($v1->id);
    });

    it('refuses moving an order to another version, through the model or the database', function () {
        $v1 = publishSnapshotDirect();
        actAs($this->world['eastUser']);
        $detail = $this->versions->pinOrder(lunarOrder()->id, []);
        $v2 = publishSnapshotDirect();

        expect(fn () => $detail->forceFill(['contract_version_id' => $v2->id])->save())->toThrow(ContractMismatch::class)
            ->and(fn () => DB::transaction(fn () => DB::table('order_details')->where('id', $detail->id)->update(['contract_version_id' => $v2->id])))->toThrow(QueryException::class, 'keeps the contract version')
            ->and(fn () => DB::transaction(fn () => DB::table('order_details')->where('id', $detail->id)->delete()))->toThrow(QueryException::class, 'never deleted')
            ->and(fn () => $detail->delete())->toThrow(LogicException::class)
            ->and(DB::table('order_details')->where('id', $detail->id)->value('contract_version_id'))->toBe($v1->id);
    });

    it('pins an order once only', function () {
        publishSnapshotDirect();
        actAs($this->world['eastUser']);
        $order = lunarOrder();
        $this->versions->pinOrder($order->id, []);

        expect(fn () => $this->versions->pinOrder($order->id, []))->toThrow(ContractRulesRefused::class)
            ->and(OrderDetail::query()->count())->toBe(1);
    });

    it('refuses pinning before any version is live, for a missing order, or for someone who can’t order', function () {
        // With no version in force, clients hold no permissions at all (deny by default).
        actAs($this->world['eastUser']);
        expect(fn () => $this->versions->pinOrder(lunarOrder()->id, []))->toThrow(AuthorizationException::class);

        publishSnapshotDirect();
        expect(fn () => $this->versions->pinOrder(999999, []))->toThrow(ContractRulesRefused::class);

        $this->world['userRole']->forceFill(['permissions' => []])->save();
        expect(fn () => $this->versions->pinOrder(lunarOrder()->id, []))->toThrow(AuthorizationException::class);

        auth('web')->logout();
        expect(fn () => $this->versions->pinOrder(lunarOrder()->id, []))->toThrow(AuthorizationException::class)
            ->and(OrderDetail::query()->count())->toBe(0);
    });
});

describe('two contracts', function () {
    beforeEach(function () {
        $this->a = $this->world['contract'];
        $this->versionA = publishSnapshotDirect();
        actAs($this->world['eastUser']);
        $this->orderA = lunarOrder();
        $this->detailA = $this->versions->pinOrder($this->orderA->id, []);
        $this->b = Contract::factory()->create();
        $this->versionB = inContract($this->b, fn () => publishSnapshotDirect());
    });

    it('cannot read another contract’s version or order details by id', function () {
        inContract($this->b, function () {
            expect(ContractVersion::query()->find($this->versionA->id))->toBeNull()
                ->and(OrderDetail::query()->find($this->detailA->id))->toBeNull()
                ->and(fn () => app(ContractVersions::class)->forOrder($this->orderA->id))->toThrow(ModelNotFoundException::class)
                ->and(fn () => $this->versionA->fresh())->toThrow(ContractMismatch::class);
        });
    });

    it('cannot update or delete another contract’s order details', function () {
        inContract($this->b, function () {
            expect(fn () => $this->detailA->forceFill(['checkout_fields' => [['key' => 'x', 'label' => 'Forged', 'type' => 'text', 'value' => 'y', 'shows_on' => []]]])->save())->toThrow(ContractMismatch::class)
                ->and(fn () => $this->detailA->delete())->toThrow(LogicException::class);
        });

        inContract($this->a, fn () => expect(OrderDetail::query()->findOrFail($this->detailA->id)->checkout_fields)->toBe([]));
    });

    it('cannot pin an order to another contract’s version, even at the database', function () {
        $detail = new OrderDetail;
        $detail->forceFill(['order_id' => lunarOrder()->id, 'contract_version_id' => $this->versionB->id, 'checkout_fields' => []]);

        expect(fn () => $detail->save())->toThrow(QueryException::class)
            ->and(OrderDetail::query()->count())->toBe(1);
    });

    it('cannot create a version or order details in another contract', function () {
        $version = new ContractVersion;
        $version->forceFill(['contract_id' => $this->b->id, 'number' => 5, 'effective_from' => now(), 'allowance_mode' => 'next_reset', 'published_by' => $this->versionA->published_by, 'published_at' => now(), 'snapshot' => $this->versionA->snapshot]);

        expect(fn () => $version->save())->toThrow(ContractMismatch::class);
    });
});

describe('time windows', function () {
    it('counts day windows on the Sydney calendar across daylight saving, and returns UTC', function () {
        $version = publishSnapshotDirect(windows: ['return_days' => 30, 'cover_days' => 60, 'approval_expiry_days' => 21, 'order_edit_hours' => 24]);
        $windows = TimeWindows::of($version);

        // Delivered 10 am, 20 March 2027 in Sydney (AEDT); daylight saving ends 4 April.
        $delivered = Carbon::parse('2027-03-19 23:00:00', 'UTC');
        expect($windows->returnClosesAt($delivered)->toIso8601String())->toBe('2027-04-19T13:59:59+00:00') // 11:59:59 pm, 19 April AEST
            ->and($windows->coverEndsAt($delivered)->toIso8601String())->toBe('2027-05-19T13:59:59+00:00')
            ->and($windows->approvalExpiresAt($delivered)->toIso8601String())->toBe('2027-04-10T00:00:00+00:00') // 10 am AEST, 10 April
            ->and($windows->editClosesAt($delivered)->toIso8601String())->toBe('2027-03-20T23:00:00+00:00')
            ->and($windows->editClosesAt($delivered, Carbon::parse('2027-03-20 01:00:00', 'UTC'))->toIso8601String())->toBe('2027-03-20T01:00:00+00:00');
    });
});
