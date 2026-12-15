<?php

use App\Auth\ClientPermissions as P;
use App\Emails\ContractEmails;
use App\Enums\EmailType;
use App\Filament\Client\Pages\MyOrders;
use App\Filament\Client\Pages\Returns;
use App\Filament\Client\Pages\TeamOrders;
use App\Filament\Staff\Pages\OrderDeskRecord;
use App\Filament\Staff\Pages\ReturnRecord;
use App\Filament\Staff\Pages\ReturnsDesk;
use App\Models\OrderDetail;
use App\Models\OrderReturn;
use App\Notifications\ReturnCompleted;
use App\Notifications\ReturnDecision;
use App\Notifications\ReturnReceived;
use App\Notifications\ReturnRequested;
use App\Returns\ReturnCompletion;
use App\Returns\ReturnRequests;
use App\Support\ContractContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

/*
 * Task 16B-1: the screens (returns desk, return record, client returns and slip, the Return action) and the emails.
 */

beforeEach(function () {
    Notification::fake();
    $this->w = returnWorld();
    $this->b = returnWorld();
    $this->bReturn = inContract($this->b['contract'], fn (): OrderReturn => askReturn($this->b['eastUser'], $this->b['orderId'], [$this->b['card'] => 1]));
    app(ContractContext::class)->set($this->w['contract']);
    $this->return = askReturn($this->w['eastUser'], $this->w['orderId'], [$this->w['card'] => 2]);
    usePanel('lunar');
});

function recordOf(int $returnId)
{
    return Livewire::withQueryParams(['return' => $returnId])->test(ReturnRecord::class);
}

describe('the returns desk', function () {
    it('opens only for a holder of ViewAny:OrderReturn', function () {
        signedIn(staffWith(['ViewAny:OrderReturn']));
        $this->get('/admin/returns-desk')->assertOk()->assertSee('Returns');

        foreach ([staffWith(['Approve:OrderReturn', 'Receive:OrderReturn', 'Create:OrderReturn', 'ViewAny:OrderDetail']), staffMember()] as $refused) {
            $this->flushSession();
            signedIn($refused);
            $this->get('/admin/returns-desk')->assertForbidden();
            $this->get("/admin/contracts/{$this->w['contract']->slug}/returns/{$this->return->id}")->assertForbidden();
        }

        $this->flushSession();
        actAs($this->w['owner']);
        expect($this->get('/admin/returns-desk')->status())->not->toBe(200);
    });

    it('lists only the contracts the staff member may see, and a super admin sees both', function () {
        signedIn(limitedStaff(['ViewAny:OrderReturn'], [$this->w['contract']]));
        $ids = fn () => collect(Livewire::test(ReturnsDesk::class)->instance()->getTableRecords()->modelKeys())->sort()->values()->all();

        expect($ids())->toBe([$this->return->id]);

        signedIn(superAdmin());
        expect($ids())->toBe(collect([$this->return->id, $this->bReturn->id])->sort()->values()->all());
    });

    it('gives limited staff a 404 for another contract’s return record, by id, and for a missing one', function () {
        signedIn(limitedStaff(['ViewAny:OrderReturn', 'Approve:OrderReturn'], [$this->w['contract']]));

        $this->get("/admin/contracts/{$this->b['contract']->slug}/returns/{$this->bReturn->id}")->assertNotFound();
        $this->get("/admin/contracts/{$this->w['contract']->slug}/returns/999999")->assertNotFound();
        $this->get('/admin/returns-desk/return')->assertNotFound();
        $this->get("/admin/contracts/{$this->w['contract']->slug}/returns/{$this->return->id}")->assertOk()->assertSee($this->return->rma);
    });
});

describe('the return record', function () {
    it('takes a return through every step with its buttons, each checked again by the service', function () {
        signedIn(limitedStaff(['ViewAny:OrderReturn', 'Approve:OrderReturn', 'Receive:OrderReturn'], [$this->w['contract']]));
        $id = $this->return->id;

        recordOf($id)->assertActionVisible('approve')->assertActionHidden('receive')->assertActionHidden('complete')
            ->callAction('approve')->assertNotified('Return approved');
        expect(DB::table('order_returns')->where('id', $id)->value('status'))->toBe('approved');

        recordOf($id)->assertActionVisible('receive')->assertActionHidden('approve')
            ->callAction('receive', ["received_{$this->w['card']}" => 2, "condition_{$this->w['card']}" => 'as_new'])->assertNotified('Items recorded as received');
        expect(DB::table('order_returns')->where('id', $id)->value('status'))->toBe('received');

        recordOf($id)->assertActionVisible('complete')->callAction('complete')->assertNotified('Return finished');
        expect(DB::table('order_returns')->where('id', $id)->value('status'))->toBe('completed')
            ->and(array_sum(refundCauses($this->w['orderId'])))->toBe(2200);
    });

    it('rejects with a reason, and refuses an empty one', function () {
        signedIn(staffWith(['ViewAny:OrderReturn', 'Approve:OrderReturn']));

        recordOf($this->return->id)->callAction('reject', ['reason' => ''])->assertHasActionErrors(['reason' => 'required']);
        recordOf($this->return->id)->callAction('reject', ['reason' => 'Not eligible'])->assertNotified('Return rejected');

        expect(DB::table('order_returns')->where('id', $this->return->id)->value('status'))->toBe('rejected');
    });

    it('hides and refuses a button from staff who do not hold its permission', function () {
        signedIn(staffWith(['ViewAny:OrderReturn', 'Receive:OrderReturn']));

        recordOf($this->return->id)->assertActionHidden('approve')->assertActionHidden('reject')->assertActionHidden('complete');
        $page = Livewire::withQueryParams(['return' => $this->return->id])->test(ReturnRecord::class);
        $page->call('mountAction', 'approve');
        expect($page->instance()->mountedActions)->toBe([]);
        expect(DB::table('order_returns')->where('id', $this->return->id)->value('status'))->toBe('requested');
    });

    it('does not let the return id be changed from the browser, and shows the slip', function () {
        signedIn(superAdmin());

        expect(fn () => recordOf($this->return->id)->set('returnId', $this->bReturn->id))->toThrow(CannotUpdateLockedPropertyException::class);
        recordOf($this->return->id)->assertSee('Returns slip '.$this->return->rma)->assertSee('Polo shirt');
    });
});

describe('staff without MFA', function () {
    it('are sent to set up MFA, and see nothing of the returns desk or a return record', function () {
        foreach (['/admin/returns-desk', "/admin/contracts/{$this->w['contract']->slug}/returns/{$this->return->id}"] as $path) {
            $this->flushSession();
            signedIn(staffMember(mfa: false, roles: ['super_admin']));
            $this->get($path)->assertRedirect('/admin/multi-factor-authentication/set-up');

            $this->flushSession();
            signedIn(staffWith(['ViewAny:OrderReturn', 'Approve:OrderReturn', 'Receive:OrderReturn'], ['app_authentication_secret' => null]));
            $this->get($path)->assertRedirect('/admin/multi-factor-authentication/set-up');
        }

        expect(DB::table('order_returns')->where('id', $this->return->id)->value('status'))->toBe('requested');
    });
});

describe('the client screens', function () {
    beforeEach(function () {
        usePanel('portal');
        app(ContractContext::class)->set($this->w['contract']);
    });

    it('lists my returns, a team’s returns for an admin who may see the team, and nobody else’s', function () {
        actAs($this->w['eastUser']);
        Livewire::test(Returns::class)->assertCanSeeTableRecords([$this->return])->assertCanNotSeeTableRecords([$this->bReturn]);

        actAs($this->w['westUser']);
        Livewire::test(Returns::class)->assertCanNotSeeTableRecords([$this->return]);

        actAs($this->w['eastAdmin']); // no orders.view-team or orders.request-returns: nothing of the team
        Livewire::test(Returns::class)->assertCanNotSeeTableRecords([$this->return]);

        grantClientPermissions($this->w['branchAdminRole'], [P::REQUEST_RETURNS]);
        Livewire::test(Returns::class)->assertCanSeeTableRecords([$this->return]);

        actAs($this->w['westAdmin']); // another branch: sideways
        Livewire::test(Returns::class)->assertCanNotSeeTableRecords([$this->return]);
    });

    it('opens the slip only for a return the person may see, with the RMA, items and how to send them back', function () {
        actAs($this->w['eastUser']);
        $this->get("/returns/slip?return={$this->return->id}")->assertOk()->assertSee($this->return->rma)->assertSee('Polo shirt')->assertSee('Pack the items');
        $this->get("/returns/slip?return={$this->bReturn->id}")->assertNotFound();
        $this->get('/returns/slip?return=999999')->assertNotFound();

        actAs($this->w['westUser']);
        $this->get("/returns/slip?return={$this->return->id}")->assertNotFound();
    });

    it('asks for a return from My orders with a one-time token, and a second click on the closed form changes nothing', function () {
        actAs($this->w['eastUser']);
        $record = OrderDetail::query()->where('order_id', $this->w['orderId'])->firstOrFail();
        $before = OrderReturn::query()->count();

        $page = Livewire::test(MyOrders::class)->mountTableAction('return', $record);
        $page->setTableActionData(['kind' => 'change_of_mind', 'reason' => 'Wrong size', "qty_{$this->w['funded']}" => 1, "qty_{$this->w['card']}" => 0])
            ->callMountedTableAction()->assertNotified('Return requested');
        $page->callMountedTableAction();

        expect(OrderReturn::query()->count())->toBe($before + 1);
        $return = OrderReturn::query()->latest('id')->firstOrFail();
        expect($return->lines->sole()->order_line_id)->toBe($this->w['funded'])->and($return->requested_by_type)->toBe('client');
    });

    it('hides the Return action from someone who may not ask, refuses a crafted one, and hides it once nothing is left to return', function () {
        $record = OrderDetail::query()->where('order_id', $this->w['orderId'])->firstOrFail();
        actAs($this->w['westUser']);
        assertTableActionRefused(MyOrders::class, 'return', $record, ['kind' => 'change_of_mind', 'reason' => 'Wrong size']);

        actAs($this->w['eastUser']);
        Livewire::test(MyOrders::class)->assertTableActionVisible('return', $record);
        DB::table('lunar_order_lines')->where('order_id', $this->w['orderId'])->update(['returned' => DB::raw('shipped')]);
        Livewire::test(MyOrders::class)->assertTableActionHidden('return', $record);
        expect(OrderReturn::query()->count())->toBe(1);
    });

    it('offers the Return action on Team orders only to an admin who holds orders.request-returns', function () {
        grantClientPermissions($this->w['branchAdminRole'], [P::VIEW_ORDERS]);
        $record = OrderDetail::query()->where('order_id', $this->w['orderId'])->firstOrFail();
        actAs($this->w['eastAdmin']);

        Livewire::test(TeamOrders::class)->assertTableActionHidden('return', $record);
        assertTableActionRefused(TeamOrders::class, 'return', $record, ['kind' => 'change_of_mind', 'reason' => 'Wrong size']);

        grantClientPermissions($this->w['branchAdminRole'], [P::REQUEST_RETURNS]);
        Livewire::test(TeamOrders::class)->assertTableActionVisible('return', $record);
    });
});

describe('the staff Return action', function () {
    it('asks for a return on the order page, needs Create:OrderReturn, and keeps a faulty item after the window for staff', function () {
        signedIn(limitedStaff(['ViewAny:OrderDetail'], [$this->w['contract']]));
        Livewire::withQueryParams(['order' => $this->w['orderId']])->test(OrderDeskRecord::class)->assertActionHidden('return');
        assertHeaderActionRefused(OrderDeskRecord::class, 'return', ['kind' => 'faulty', "qty_{$this->w['card']}" => 1]);
        expect(OrderReturn::query()->where('kind', 'faulty')->count())->toBe(0);

        signedIn(limitedStaff(['ViewAny:OrderDetail', 'Create:OrderReturn'], [$this->w['contract']]));
        $page = Livewire::withQueryParams(['order' => $this->w['orderId']])->test(OrderDeskRecord::class);

        $page->assertActionVisible('return')->callAction('return', ['kind' => 'faulty', 'note' => 'Zip broke', "qty_{$this->w['card']}" => 1])->assertNotified('Return requested');
        expect(OrderReturn::query()->where('kind', 'faulty')->count())->toBe(1);
    });
});

describe('emails', function () {
    it('emails the buyer when a return is requested, decided, received and completed, and never anyone else', function () {
        $buyer = $this->w['eastUser']->user;
        Notification::assertSentTo($buyer, ReturnRequested::class);

        $staff = returnStaff();
        app(ReturnRequests::class)->approve($this->return->id, $staff);
        Notification::assertSentTo($buyer, ReturnDecision::class);

        app(ReturnRequests::class)->receive($this->return->id, [$this->w['card'] => ['received' => 2, 'condition' => 'as_new']], $staff);
        Notification::assertSentTo($buyer, ReturnReceived::class);

        app(ReturnCompletion::class)->complete($this->return->id, $staff);
        Notification::assertSentTo($buyer, ReturnCompleted::class, fn ($mail) => true);
        Notification::assertSentTimes(ReturnRequested::class, 2); // contract B's buyer was emailed for B's own return
        Notification::assertNotSentTo($this->w['westUser']->user, ReturnRequested::class);
    });

    it('emails the buyer when a client admin or staff asked for the return', function () {
        $staff = returnStaff();
        askReturn($staff, $this->w['orderId'], [$this->w['funded'] => 1]);

        Notification::assertSentTo($this->w['eastUser']->user, ReturnRequested::class, fn ($mail, $channels) => true);
        Notification::assertSentToTimes($this->w['eastUser']->user, ReturnRequested::class, 2);
    });
});

describe('which emails the contract may switch off', function () {
    it('lets the contract switch off requested, decision and received, but the refunded email always goes', function () {
        $emails = app(ContractEmails::class);
        $switcher = staffWith(['View:ContractEmailsPage']);

        foreach ([EmailType::ReturnRequested, EmailType::ReturnDecision, EmailType::ReturnReceived] as $type) {
            $emails->set($this->w['contract'], $type, false, $switcher);
        }

        expect(fn () => $emails->set($this->w['contract'], EmailType::ReturnCompleted, false, $switcher))->toThrow(AuthorizationException::class);

        $buyer = $this->w['eastUser']->user;
        $second = askReturn($this->w['eastUser'], $this->w['orderId'], [$this->w['funded'] => 1]);
        $staff = returnStaff();
        app(ReturnRequests::class)->approve($second->id, $staff);
        app(ReturnRequests::class)->receive($second->id, [$this->w['funded'] => ['received' => 1, 'condition' => 'as_new']], $staff);
        app(ReturnCompletion::class)->complete($second->id, $staff);

        Notification::assertSentToTimes($buyer, ReturnRequested::class, 1); // only the first, asked before the switch
        Notification::assertNotSentTo($buyer, ReturnDecision::class);
        Notification::assertNotSentTo($buyer, ReturnReceived::class);
        Notification::assertSentToTimes($buyer, ReturnCompleted::class, 1);
    });

    it('still sends the refunded email when the other three are on', function () {
        expect(EmailType::ReturnCompleted->required())->toBeTrue()
            ->and(array_map(fn (EmailType $type): string => $type->value, array_values(array_filter(EmailType::switchableTypes(), fn (EmailType $type): bool => str_starts_with($type->value, 'return_')))))
            ->toBe(['return_requested', 'return_decision', 'return_received']);
    });
});
