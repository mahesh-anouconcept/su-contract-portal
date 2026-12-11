<?php

use App\Auth\ClientAccess;
use App\Auth\ClientAccessRefused;
use App\Auth\ClientInvitations;
use App\Auth\ClientPermissions as P;
use App\Models\AllowanceAdjustmentRequest;
use App\Models\ClientRole;
use App\Models\Membership;
use App\Models\OrderApproval;
use App\Models\RefundRequest;
use App\Models\User;
use App\Models\UserInvitation;
use App\Notifications\ApprovalPassedToStaff;
use App\Notifications\ApprovalRequest;
use App\Orders\OrderApprovals;
use App\Orders\OrderSubmission;
use App\People\LeaverRefused;
use App\People\Leavers;
use App\Restore\RestoreRefused;
use App\Support\ContractContext;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/*
 * Task 11C: "Mark as leaver". Who may, what it does to sign-in, orders, approvals, allowances and
 * addresses, that money nets to zero, and that a repeat changes nothing.
 */

beforeEach(function () {
    Notification::fake();
    $this->travelTo(CarbonImmutable::parse('2026-12-14 10:00', 'Australia/Sydney'));
    $this->w = leaverWorld();
    $this->tops = fn (Membership $person): array => figures($person, $this->w['tops']);
});

describe('who may mark a person (both directions)', function () {
    it('lets a client holder mark a person below them, and records the leaver', function () {
        $before = (int) User::query()->findOrFail($this->w['eastUser']->user_id)->session_version;
        $outcome = markAsClient($this->w['eastAdmin'], $this->w['eastUser']);
        $row = leaverRow($this->w['eastUser']);

        expect($outcome->changed)->toBeTrue()
            ->and($row->left_on)->toBe('2026-12-14')
            ->and($row->left_by_type)->toBe('client')
            ->and($row->deactivated_at)->not->toBeNull()
            ->and((bool) $row->can_restore)->toBeFalse()
            ->and((int) User::query()->findOrFail($this->w['eastUser']->user_id)->session_version)->toBe($before + 1);

        $audit = leaverAudits('left');
        expect($audit)->toHaveCount(1)
            ->and($audit[0]->contract_id)->toBe($this->w['contract']->id)
            ->and($audit[0]->new_values['left_by'])->toBe('client');
    });

    it('refuses a peer, a higher person, the main admin, oneself and a person without the permission', function () {
        $w = $this->w;
        $peer = clientMember($w['east'], $w['branchAdminRole']);
        $noPermission = clientMember($w['east'], ClientRole::factory()->create(['name' => 'Viewer', 'level' => 40, 'permissions' => [P::ORDER_OWN, P::VIEW_PEOPLE]]));
        $before = leaverData();

        foreach ([
            [$w['eastAdmin'], $peer],          // a peer
            [$w['eastUser'], $w['eastAdmin']], // a higher person
            [$w['eastAdmin'], $w['owner']],    // the main admin
            [$w['eastAdmin'], $w['eastAdmin']], // themselves
            [$noPermission, $w['eastUser']],   // without people.deactivate
            [$w['westAdmin'], $w['eastUser']], // another branch (sideways)
        ] as [$by, $target]) {
            expect(fn () => markAsClient($by, $target))->toBeRefused();
        }

        expect(leaverData())->toBe($before);
    });

    it('refuses a deactivated actor and an actor without an app code', function () {
        $w = $this->w;
        $w['eastAdmin']->forceFill(['deactivated_at' => now()])->save();
        $before = leaverData();

        expect(fn () => markAsClient($w['eastAdmin'], $w['eastUser']))->toThrow(AuthorizationException::class);

        $w['eastAdmin']->forceFill(['deactivated_at' => null])->save();
        User::query()->findOrFail($w['eastAdmin']->user_id)->forceFill(['app_authentication_secret' => null])->save();
        $before = leaverData();

        expect(fn () => markAsClient($w['eastAdmin'], $w['eastUser']))->toThrow(AuthorizationException::class)
            ->and(leaverData())->toBe($before);
    });

    it('lets staff with Leave:Membership mark anyone, including a main admin; no other staff, and nobody without MFA', function () {
        $staff = leaverStaff();
        $outcome = markAsStaff($this->w['owner'], $staff);

        expect($outcome->changed)->toBeTrue()
            ->and(leaverRow($this->w['owner'])->left_by_type)->toBe('staff')
            ->and(leaverRow($this->w['owner'])->deactivated_at)->not->toBeNull();

        $others = [
            staffWith(['Cancel:Order', 'Approve:Order', 'ViewAny:Membership', 'Adjust:Allowance']),
            staffMember(mfa: false, roles: [roleWith(['Leave:Membership'])->name]),
        ];
        $before = leaverData();

        foreach ($others as $refused) {
            expect(fn () => markAsStaff($this->w['eastUser'], $refused))->toThrow(AuthorizationException::class);
        }

        expect(leaverData())->toBe($before);
    });

    it('refuses limited staff for a contract they may not see', function () {
        $other = Membership::query()->first();
        $staff = limitedStaff(['Leave:Membership'], []);
        $before = leaverData();

        expect(fn () => markAsStaff($this->w['eastUser'], $staff))->toThrow(AuthorizationException::class)
            ->and(leaverData())->toBe($before)
            ->and($other)->not->toBeNull();

        $staff = limitedStaff(['Leave:Membership'], [$this->w['contract']]);
        expect(markAsStaff($this->w['eastUser'], $staff)->changed)->toBeTrue();
    });

    it('refuses a leaving date in the future and takes an earlier one', function () {
        expect(fn () => markAsClient($this->w['eastAdmin'], $this->w['eastUser'], now('Australia/Sydney')->addDay()))->toThrow(LeaverRefused::class);

        markAsClient($this->w['eastAdmin'], $this->w['eastUser'], CarbonImmutable::parse('2026-12-01', 'Australia/Sydney'));
        expect(leaverRow($this->w['eastUser'])->left_on)->toBe('2026-12-01');
    });
});

describe('sign-in, invitations and addresses', function () {
    it('signs the person out, ends the allowance request queue and removes their addresses', function () {
        $w = $this->w;
        leaverAddress($w['eastUser']);
        leaverAddress($w['eastUser'], 'Work');
        $request = new AllowanceAdjustmentRequest;
        $request->forceFill(['membership_id' => $w['eastUser']->id, 'allowance_group_id' => $w['tops']->id, 'quantity' => 1, 'reason' => 'Worn out', 'requested_by_membership_id' => $w['eastAdmin']->id, 'status' => 'pending'])->save();

        $outcome = markAsClient($w['eastAdmin'], $w['eastUser']);

        expect($outcome->addresses)->toBe(2)->and($outcome->declinedRequests)->toBe(1)
            ->and(DB::table('person_addresses')->where('membership_id', $w['eastUser']->id)->whereNull('deleted_at')->count())->toBe(0)
            ->and(DB::table('person_addresses')->where('membership_id', $w['eastUser']->id)->count())->toBe(2)
            ->and(AllowanceAdjustmentRequest::query()->sole()->status)->toBe('declined')
            ->and(collect(leaverAudits('deleted'))->count())->toBeGreaterThanOrEqual(2);
    });

    it('revokes an open invitation', function () {
        $w = $this->w;
        actAs($w['eastAdmin']);
        $invited = app(ClientInvitations::class)->inviteNew('New Person', 'new@example.com', $w['east']->id, $w['userRole']->id, $w['eastAdmin']);
        expect(UserInvitation::query()->active()->count())->toBe(1);

        markAsClient($w['eastAdmin'], $invited);

        expect(UserInvitation::query()->active()->count())->toBe(0);
    });

    it('refuses to reactivate a leaver, to resend an invitation to one, and to restore one from the recycle bin', function () {
        $w = $this->w;
        actAs($w['eastAdmin']);
        $invited = app(ClientInvitations::class)->inviteNew('New Person', 'new@example.com', $w['east']->id, $w['userRole']->id, $w['eastAdmin']);
        markAsClient($w['eastAdmin'], $w['eastUser']);
        markAsClient($w['eastAdmin'], $invited);
        $before = leaverData();

        expect(fn () => app(ClientAccess::class)->setActive($w['eastUser'], true, $w['eastAdmin']))->toThrow(ClientAccessRefused::class, 'has left')
            ->and(fn () => app(ClientInvitations::class)->resend($invited, $w['eastAdmin']))->toThrow(ClientAccessRefused::class, 'has left')
            ->and(fn () => Membership::query()->findOrFail($w['eastUser']->id)->checkRestore(null))->toThrow(RestoreRefused::class, 'has left')
            ->and(leaverData())->toBe($before);
    });

    it('refuses ordering for a leaver', function () {
        $w = $this->w;
        markAsClient($w['eastAdmin'], $w['eastUser']);
        $id = placeOrder($w['owner'], $w['eastUser'], [plannedLine($w['product'], 1, group: $w['tops']->id)]);
        actAs($w['owner']);

        expect(fn () => app(OrderSubmission::class)->submit($id, $w['eastUser']->fresh()))->toBeRefused();
    });

    it('leaves a repeat change nothing', function () {
        $w = $this->w;
        leaverOrder($w, $w['eastUser']);
        markAsClient($w['eastAdmin'], $w['eastUser']);
        $before = leaverData();

        expect(markAsClient($w['eastAdmin'], $w['eastUser'])->changed)->toBeFalse()
            ->and(leaverData())->toBe($before);
    });
});

describe('orders and money', function () {
    it('cancels the open orders of the leaver, gives the allowance back and refunds exactly the card lines, once', function () {
        $w = $this->w;
        $paid = leaverOrder($w, $w['eastUser']);
        $unpaid = leaverOrder($w, $w['eastUser'], paid: false, funded: 0);
        $approvedId = leaverOrder($w, $w['eastUser'], funded: 0);
        actAs($w['eastAdmin']);
        app(OrderApprovals::class)->approve($approvedId, $w['eastAdmin']);

        expect(($this->tops)($w['eastUser']))->toBe([4, 2, 0]);

        $outcome = markAsClient($w['eastAdmin'], $w['eastUser']);

        expect($outcome->cancelledOrders)->toBe([$paid, $unpaid, $approvedId])
            ->and([stateOf($paid), stateOf($unpaid), stateOf($approvedId)])->toBe(['cancelled', 'cancelled', 'cancelled'])
            ->and(($this->tops)($w['eastUser']))->toBe([6, 0, 0])
            ->and(RefundRequest::query()->orderBy('order_id')->get()->map->only(['order_id', 'cause', 'amount_cents'])->all())->toBe([
                ['order_id' => $paid, 'cause' => 'exit:cancelled', 'amount_cents' => 1100],
                ['order_id' => $approvedId, 'cause' => 'exit:cancelled', 'amount_cents' => 1100],
            ])
            ->and(DB::table('allowance_entries')->where('type', 'release')->count())->toBe(2);

        // Reserve then release nets to zero: every reserve of the person has its release.
        expect((int) DB::table('allowance_entries')->where('type', 'reserve')->sum('quantity') + (int) DB::table('allowance_entries')->where('type', 'release')->sum('quantity'))->toBe(0);

        $before = leaverData();
        markAsClient($w['eastAdmin'], $w['eastUser']);
        expect(leaverData())->toBe($before);
    });

    it('writes no allowance ledger entry for the leaver itself, and leaves the balance frozen', function () {
        $w = $this->w;
        $entries = DB::table('allowance_entries')->count();

        markAsClient($w['eastAdmin'], $w['eastUser']);

        expect(DB::table('allowance_entries')->count())->toBe($entries)->and(($this->tops)($w['eastUser']))->toBe([6, 0, 0]);
    });

    it('keeps orders the leaver placed for other people, and lists orders already with the warehouse without changing them', function () {
        $w = $this->w;
        grantClientPermissions($w['branchAdminRole'], [P::ORDER_FOR_OTHERS]);
        $forOther = submitOrder($w['eastAdmin'], $w['eastUser'], [plannedLine($w['product'], 1, group: $w['tops']->id)]);
        $warehouse = leaverOrder($w, $w['eastAdmin']);
        forceState($warehouse, 'sent_to_shipstation');
        $partly = leaverOrder($w, $w['eastAdmin']);
        forceState($partly, 'partially_shipped');

        $outcome = markAsClient($w['owner'], $w['eastAdmin']);

        expect($outcome->warehouseOrders)->toBe([$warehouse, $partly])
            ->and($outcome->cancelledOrders)->toBe([])
            ->and(stateOf($warehouse))->toBe('sent_to_shipstation')->and(stateOf($partly))->toBe('partially_shipped')
            ->and(stateOf($forOther))->toBe('awaiting_approval')
            ->and(RefundRequest::query()->count())->toBe(0);
    });

    it('takes the locks in the planned order: person, orders ascending, then allowance accounts once', function () {
        $w = $this->w;
        leaverOrder($w, $w['eastUser']);
        leaverOrder($w, $w['eastUser']);
        leaverOrder($w, $w['westUser']); // an open client step in the contract: also locked, in order
        $locks = [];
        DB::listen(function ($query) use (&$locks): void {
            if (preg_match('/for (no key )?update/', $query->sql) === 1) {
                preg_match('/from "(\w+)"/', $query->sql, $table);
                $locks[] = $table[1] ?? '?';
            }
        });

        markAsClient($w['eastAdmin'], $w['eastUser']);

        $firstAccount = array_search('allowance_accounts', $locks, true);
        $lastOrder = array_keys($locks, 'order_details', true)[2]; // the three orders, locked together, before anything else
        // Every order is locked before the audit chain head and the accounts: the same order OrderExits uses.
        expect($firstAccount)->toBeGreaterThan($lastOrder)
            ->and(array_search('audit_chain_head', $locks, true))->toBeLessThan($firstAccount)
            ->and(array_search('audit_chain_head', $locks, true))->toBeGreaterThan($lastOrder)
            ->and(array_search('contract_user', $locks, true))->toBeLessThan(array_search('order_details', $locks, true))
            ->and(array_keys($locks, 'allowance_accounts', true))->not->toBe([]);
    });

    it('cancels both leavers’ orders when two people leave one after the other, and the books balance', function () {
        $w = $this->w;
        $a = leaverOrder($w, $w['eastUser']);
        $b = leaverOrder($w, $w['westUser']);

        markAsClient($w['eastAdmin'], $w['eastUser']);
        markAsClient($w['westAdmin'], $w['westUser']);

        expect([stateOf($a), stateOf($b)])->toBe(['cancelled', 'cancelled'])
            ->and(($this->tops)($w['eastUser']))->toBe([6, 0, 0])->and(($this->tops)($w['westUser']))->toBe([6, 0, 0])
            ->and((int) RefundRequest::query()->sum('amount_cents'))->toBe(2200)
            ->and(DB::table('allowance_entries')->where('type', 'release')->count())->toBe(4);
    });

    it('never touches another contract’s people or orders', function () {
        $a = $this->w;
        $orderA = leaverOrder($a, $a['eastUser']);
        $b = leaverWorld();
        $orderB = leaverOrder($b, $b['eastUser']);
        $beforeB = DB::table('order_details')->where('order_id', $orderB)->first();
        app(ContractContext::class)->set($a['contract']);

        // Contract A's admin tries contract B's person by id: not found, nothing changes.
        actAs($a['eastAdmin']);
        expect(fn () => app(Leavers::class)->markAsClient($b['eastUser'], $a['eastAdmin']))->toBeRefused();

        markAsClient($a['eastAdmin'], $a['eastUser']);

        expect(stateOf($orderA))->toBe('cancelled')->and(stateOf($orderB))->toBe('awaiting_approval')
            ->and(DB::table('order_details')->where('order_id', $orderB)->first())->toEqual($beforeB)
            ->and(leaverRow($b['eastUser'])->left_on)->toBeNull();
    });
});

describe('approvals', function () {
    it('keeps an open client step with the others when an approver remains', function () {
        $w = $this->w;
        $id = leaverOrder($w, $w['eastUser']);

        $outcome = markAsClient($w['owner'], $w['eastAdmin']);

        expect($outcome->reroutedOrders)->toBe([])->and(OrderApproval::query()->where('order_id', $id)->sole()->kind)->toBe('client_admin');
    });

    it('re-routes every open client step in the contract to Southern Uniforms when the last approver leaves, and tells the staff', function () {
        $w = $this->w;
        $approver = staffWith(['Approve:Order']);
        $east = leaverOrder($w, $w['eastUser']);
        $west = leaverOrder($w, $w['westUser']);
        markAsClient($w['owner'], $w['eastAdmin']);
        markAsClient($w['owner'], $w['westAdmin']);
        expect(OrderApproval::query()->where('kind', 'client_admin')->count())->toBe(2); // the main admin is still there

        $step = OrderApproval::query()->where('order_id', $west)->sole();
        $step->forceFill(['expires_at' => now()->addHour()])->save();
        $expectedExpiry = now()->addDays(14);

        $outcome = markAsStaff($w['owner'], leaverStaff());

        expect($outcome->reroutedOrders)->toBe([$east, $west])
            ->and(OrderApproval::query()->pluck('kind')->unique()->all())->toBe(['su'])
            ->and($step->fresh()->expires_at->gt(now()->addDays(13)))->toBeTrue()
            ->and($step->fresh()->expires_at->lte($expectedExpiry->addMinute()))->toBeTrue();

        // Staff get the staff email (not the client's "approval needed"), and it links to the staff approvals inbox.
        $other = staffWith(['Cancel:Order']);
        Notification::assertNotSentTo($approver, ApprovalRequest::class);
        Notification::assertNotSentTo($other, ApprovalPassedToStaff::class);
        Notification::assertSentTo($approver, ApprovalPassedToStaff::class, function (ApprovalPassedToStaff $mail) use ($approver, $east): bool {
            $message = $mail->toMail($approver);
            $content = $message->viewData['content'];
            $this->get($content->actionUrl)->assertRedirect(route('filament.lunar.pages.order-approvals'));

            return $mail->contractId === $this->w['contract']->id
                && str_contains($message->subject, "order #{$east}")
                && str_contains(implode(' ', $content->lines), 'no approver left');
        });
        $audit = leaverAudits('left')[2]->new_values;
        expect($audit['rerouted_orders'])->toBe([$east, $west]);
    });

    it('re-routes after a plain deactivation too', function () {
        $w = $this->w;
        $regional = clientMember($w['main'], ClientRole::factory()->create(['name' => 'Regional', 'level' => 80, 'permissions' => [P::VIEW_PEOPLE, P::DEACTIVATE_PEOPLE]]));
        $w['owner']->forceFill(['deactivated_at' => now()])->save();
        $id = leaverOrder($w, $w['eastUser']);

        actAs($regional);
        app(ClientAccess::class)->setActive($w['eastAdmin'], false, $regional);

        expect(OrderApproval::query()->where('order_id', $id)->sole()->kind)->toBe('su');
    });

    it('refuses an approval from a person who has left, and the order waits for the next approver', function () {
        $w = $this->w;
        $id = leaverOrder($w, $w['eastUser']);
        markAsClient($w['owner'], $w['eastAdmin']);
        actAs($w['eastAdmin']);

        expect(fn () => app(OrderApprovals::class)->approve($id, $w['eastAdmin']))->toThrow(AuthorizationException::class)
            ->and(stateOf($id))->toBe('awaiting_approval');
    });

    it('applies the leaving first when an approver leaves mid-approval, then refuses their decision', function () {
        $w = $this->w;
        $id = leaverOrder($w, $w['eastUser']);
        actAs($w['eastAdmin']);
        $stale = $w['eastAdmin']->fresh(); // the approver opened the order before they were marked
        markAsStaff($w['eastAdmin'], leaverStaff());
        actAs($stale);

        expect(fn () => app(OrderApprovals::class)->approve($id, $stale))->toThrow(AuthorizationException::class)
            ->and(stateOf($id))->toBe('awaiting_approval')
            ->and(OrderApproval::query()->where('order_id', $id)->where('decision', 'pending')->count())->toBe(1)
            ->and(leaverAudits('left'))->toHaveCount(1);
    });

    it('locks the person, then the orders, then the audit head when deactivating', function () {
        $w = $this->w;
        leaverOrder($w, $w['eastUser']);
        leaverOrder($w, $w['westUser']);
        $regional = clientMember($w['main'], ClientRole::factory()->create(['name' => 'Regional', 'level' => 80, 'permissions' => [P::VIEW_PEOPLE, P::DEACTIVATE_PEOPLE]]));
        $w['owner']->forceFill(['deactivated_at' => now()])->save();
        $locks = [];
        DB::listen(function ($query) use (&$locks): void {
            if (preg_match('/for (no key )?update/', $query->sql) === 1) {
                preg_match('/from "(\w+)"/', $query->sql, $table);
                $locks[] = $table[1] ?? '?';
            }
        });
        actAs($regional);

        app(ClientAccess::class)->setActive($w['eastAdmin'], false, $regional);

        $head = array_search('audit_chain_head', $locks, true);
        expect(array_search('order_details', $locks, true))->not->toBeFalse()
            ->and(array_search('users', $locks, true))->toBeLessThan(array_search('order_details', $locks, true))
            ->and($head)->not->toBeFalse()
            // Both orders are locked before the audit head (a later lock of an order already held is a no-op).
            ->and(array_keys(array_slice($locks, 0, $head), 'order_details', true))->toHaveCount(2);
    });

    it('takes the leaver’s own user row before the audit head', function () {
        $w = $this->w;
        leaverOrder($w, $w['eastUser']);
        $locks = [];
        DB::listen(function ($query) use (&$locks): void {
            if (preg_match('/for (no key )?update/', $query->sql) === 1) {
                preg_match('/from "(\w+)"/', $query->sql, $table);
                $locks[] = $table[1] ?? '?';
            }
        });

        markAsClient($w['eastAdmin'], $w['eastUser']);

        expect(array_search('users', $locks, true))->toBeLessThan(array_search('audit_chain_head', $locks, true));
    });

    it('makes a concurrent audited writer wait while a leaver is being marked (real second connection)', function () {
        $w = $this->w;
        leaverOrder($w, $w['eastUser']);
        markAsClient($w['eastAdmin'], $w['eastUser']); // this transaction now holds the audit head, which every cancel needs too

        config(['database.connections.second_writer' => config('database.connections.'.config('database.default'))]);
        $second = DB::connection('second_writer');
        $second->statement("set lock_timeout = '300ms'");

        try {
            expect(fn () => $second->transaction(fn () => $second->table('audit_chain_head')->where('id', 1)->lockForUpdate()->value('hash')))
                ->toThrow(QueryException::class, 'lock timeout');
        } finally {
            $second->disconnect();
            DB::purge('second_writer');
        }
    });
});

describe('undo', function () {
    it('lets staff undo leaving: the person stays deactivated, nothing else comes back', function () {
        $w = $this->w;
        $id = leaverOrder($w, $w['eastUser']);
        leaverAddress($w['eastUser']);
        markAsClient($w['eastAdmin'], $w['eastUser']);
        $staff = leaverStaff();

        app(Leavers::class)->undo($w['eastUser'], signedIn($staff));

        $row = leaverRow($w['eastUser']);
        expect($row->left_on)->toBeNull()->and($row->left_by_type)->toBeNull()->and($row->deactivated_at)->not->toBeNull()
            ->and(stateOf($id))->toBe('cancelled')
            ->and(DB::table('person_addresses')->where('membership_id', $w['eastUser']->id)->whereNull('deleted_at')->count())->toBe(0)
            ->and(leaverAudits('left_undone'))->toHaveCount(1);

        // And a client admin may now reactivate.
        actAs($w['eastAdmin']);
        app(ClientAccess::class)->setActive($w['eastUser'], true, $w['eastAdmin']);
        expect(leaverRow($w['eastUser'])->deactivated_at)->toBeNull();
    });

    it('refuses staff without Leave:Membership, and a client admin has no way to undo', function () {
        $w = $this->w;
        markAsClient($w['eastAdmin'], $w['eastUser']);
        $cancelOnly = signedIn(staffWith(['Cancel:Order']));
        $before = leaverData();

        expect(fn () => app(Leavers::class)->undo($w['eastUser'], $cancelOnly))->toThrow(AuthorizationException::class)
            ->and(method_exists(Leavers::class, 'undoAsClient'))->toBeFalse()
            ->and(leaverData())->toBe($before);
    });

    it('refuses to bring back a main admin when a new main admin exists', function () {
        $w = $this->w;
        $staff = leaverStaff();
        markAsStaff($w['owner'], $staff);
        $newAdmin = clientMember($w['main'], null, mainAdmin: true);
        $before = leaverData();
        signedIn($staff);

        expect(fn () => app(Leavers::class)->undo($w['owner'], $staff))->toThrow(LeaverRefused::class, 'new main admin')
            ->and(leaverData())->toBe($before)
            ->and($newAdmin)->not->toBeNull();
    });
});
