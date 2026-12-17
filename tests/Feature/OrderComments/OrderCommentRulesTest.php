<?php

use App\Allowances\Allowances;
use App\Auth\ClientPermissions as P;
use App\Comments\OrderComments;
use App\Enums\CommentAudience;
use App\Models\Audit;
use App\Models\Membership;
use App\Models\OrderComment;
use App\Models\OrderDetail;
use App\Notifications\OrderCommentPosted;
use App\Orders\BulkOrders;
use App\Orders\OrderRefused;
use App\Support\ContractContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

describe('editing and deleting', function () {
    beforeEach(function () {
        $this->w = commentWorld();
        $this->staff = commentStaff();
        $this->comment = app(OrderComments::class)->postAsStaff($this->w['order'], $this->staff, CommentAudience::PersonAndAdmins, 'First wording');
    });

    it('lets the author edit within 15 minutes, keeps the audience and keeps the history in the audit', function () {
        $edited = app(OrderComments::class)->edit($this->comment->id, $this->staff, 'Better wording');

        expect($edited->body)->toBe('Better wording')->and($edited->edited_at)->not->toBeNull()->and($edited->visibility)->toBe(CommentAudience::PersonAndAdmins);

        $audit = Audit::query()->where('auditable_type', (new OrderComment)->getMorphClass())->where('auditable_id', $this->comment->id)->where('event', 'updated')->sole();
        expect($audit->old_values['body'])->toBe('First wording')->and($audit->new_values['body'])->toBe('Better wording');
    });

    it('refuses an edit or delete after 15 minutes', function () {
        Carbon::setTestNow(now()->addMinutes(16));

        expect(fn () => app(OrderComments::class)->edit($this->comment->id, $this->staff, 'Too late'))->toThrow(OrderRefused::class)
            ->and(fn () => app(OrderComments::class)->delete($this->comment->id, $this->staff))->toThrow(OrderRefused::class)
            ->and(OrderComment::query()->find($this->comment->id)?->body)->toBe('First wording');
        Carbon::setTestNow();
    });

    it('refuses anyone but the author, even another staff member with every right', function () {
        $other = commentStaff();

        expect(fn () => app(OrderComments::class)->edit($this->comment->id, $other, 'Mine now'))->toThrow(AuthorizationException::class)
            ->and(fn () => app(OrderComments::class)->delete($this->comment->id, $other))->toThrow(AuthorizationException::class);
    });

    it('refuses a client person editing a staff comment, and never changes the audience', function () {
        app(ContractContext::class)->set($this->w['contract']);
        actAs($this->w['eastUser']);

        expect(fn () => app(OrderComments::class)->edit($this->comment->id, $this->w['eastUser'], 'Hacked'))->toThrow(AuthorizationException::class);
        $row = OrderComment::query()->findOrFail($this->comment->id);
        $row->visibility = CommentAudience::Internal;

        expect(fn () => $row->save())->toThrow(Exception::class);
    });

    it('soft deletes the author\'s own comment, audited, and hides it from every reader', function () {
        app(OrderComments::class)->delete($this->comment->id, $this->staff);

        expect(OrderComment::query()->find($this->comment->id))->toBeNull()
            ->and(OrderComment::withTrashed()->find($this->comment->id)?->trashed())->toBeTrue()
            ->and(Audit::query()->where('auditable_type', (new OrderComment)->getMorphClass())->where('auditable_id', $this->comment->id)->where('event', 'deleted')->exists())->toBeTrue()
            ->and(clientReads($this->w, $this->w['eastUser']))->toBe([]);
    });

    it('lets a client person edit and delete their own comment within the window only', function () {
        app(ContractContext::class)->set($this->w['contract']);
        actAs($this->w['eastUser']);
        $mine = app(OrderComments::class)->postAsClient($this->w['order'], $this->w['eastUser'], 'Typo hrre');
        app(OrderComments::class)->edit($mine->id, $this->w['eastUser'], 'Typo here');

        expect(OrderComment::query()->findOrFail($mine->id)->body)->toBe('Typo here');
        Carbon::setTestNow(now()->addMinutes(20));
        expect(fn () => app(OrderComments::class)->delete($mine->id, $this->w['eastUser']))->toThrow(OrderRefused::class);
        Carbon::setTestNow();
    });

    it('refuses empty, over-long and flooded comments', function () {
        $comments = app(OrderComments::class);

        expect(fn () => $comments->postAsStaff($this->w['order'], $this->staff, CommentAudience::Internal, "  \n "))->toThrow(OrderRefused::class)
            ->and(fn () => $comments->postAsStaff($this->w['order'], $this->staff, CommentAudience::Internal, str_repeat('a', 2001)))->toThrow(OrderRefused::class);

        $count = 0;
        expect(function () use ($comments, &$count) {
            for ($i = 0; $i < 12; $i++) {
                $comments->postAsStaff($this->w['order'], $this->staff, CommentAudience::Internal, "Note $i");
                $count++;
            }
        })->toThrow(OrderRefused::class)->and($count)->toBeLessThan(11);
    });
});

describe('two clients', function () {
    it('keeps contract B\'s comments out of contract A by id, and the database refuses a cross-contract attach', function () {
        $b = commentWorld();
        $staffB = commentStaff();
        $commentB = app(OrderComments::class)->postAsStaff($b['order'], $staffB, CommentAudience::PersonAndAdmins, 'For B');
        $a = commentWorld();
        $staffA = commentStaff();

        expect(OrderComment::query()->find($commentB->id))->toBeNull()
            ->and(fn () => app(OrderComments::class)->edit($commentB->id, $staffA, 'Hijack'))->toThrow(ModelNotFoundException::class)
            ->and(fn () => app(OrderComments::class)->delete($commentB->id, $staffA))->toThrow(ModelNotFoundException::class)
            ->and(fn () => app(OrderComments::class)->forStaff($b['order'], $staffA))->toThrow(AuthorizationException::class)
            ->and(fn () => app(OrderComments::class)->postAsStaff($b['order'], $staffA, CommentAudience::Internal, 'Hijack'))->toThrow(AuthorizationException::class)
            ->and(fn () => app(OrderComments::class)->forClient($b['order'], $a['eastUser']))->toThrow(AuthorizationException::class);

        actAs($a['eastAdmin']);
        expect(fn () => app(OrderComments::class)->postAsClient($b['order'], $a['eastAdmin'], 'Hijack'))->toThrow(AuthorizationException::class);

        $attach = fn () => DB::table('order_comments')->insert([
            'contract_id' => $a['contract']->id, 'order_id' => $b['orderId'], 'author_type' => 'staff', 'author_id' => $staffA->id,
            'visibility' => 'internal', 'body' => 'Cross', 'created_at' => now(), 'updated_at' => now(),
        ]);
        expect(dbRefuses($attach))->toBeTrue();
    });
});

describe('notifications', function () {
    beforeEach(function () {
        $this->w = commentWorld();
        $this->staff = commentStaff();
    });

    it('emails exactly the readers of a client-visible comment and nobody for an internal one', function () {
        $comments = app(OrderComments::class);
        $comments->postAsStaff($this->w['order'], $this->staff, CommentAudience::Internal, 'Secret');
        Notification::assertNothingSent();

        $comments->postAsStaff($this->w['order'], $this->staff, CommentAudience::ClientAdmins, 'Admins only');
        Notification::assertSentTo($this->w['eastAdmin']->user, OrderCommentPosted::class);
        Notification::assertSentTo($this->w['owner']->user, OrderCommentPosted::class);
        Notification::assertNotSentTo($this->w['eastUser']->user, OrderCommentPosted::class);
        Notification::assertNotSentTo($this->w['westAdmin']->user, OrderCommentPosted::class);
        Notification::assertNotSentTo($this->w['westUser']->user, OrderCommentPosted::class);
    });

    it('emails the person too for "Person and their admins", but not another branch', function () {
        app(OrderComments::class)->postAsStaff($this->w['order'], $this->staff, CommentAudience::PersonAndAdmins, 'Hello');

        Notification::assertSentTo($this->w['eastUser']->user, OrderCommentPosted::class);
        Notification::assertSentTo($this->w['eastAdmin']->user, OrderCommentPosted::class);
        Notification::assertNotSentTo($this->w['westAdmin']->user, OrderCommentPosted::class);
    });
});

describe('bulk orders', function () {
    it('shows the batch thread on every order of the batch, only to the placer and their admins, and nowhere else', function () {
        $w = shopWorld(approvals: ['mode' => 'client_admin'], legacy: true);
        giveAddress($w['east'], subAgent: true);
        giveAddress($w['west'], subAgent: true);
        grantClientPermissions($w['branchAdminRole'], [P::ORDER_FOR_OTHERS, P::VIEW_ORDERS]);
        usePanel('portal');
        $two = clientMember($w['east'], $w['userRole']);
        app(Allowances::class)->start($two);
        Notification::fake();

        actAs($w['eastAdmin']);
        $rows = array_map(fn (Membership $wearer): array => ['wearer_id' => $wearer->id, 'items' => [['variant_id' => $w['tops']->id, 'quantity' => 1]]], [$w['eastUser'], $two]);
        $results = app(BulkOrders::class)->place($rows, [], (string) Str::uuid());
        $orders = OrderDetail::query()->whereIn('order_id', array_column($results, 'order_id'))->get();

        expect($orders->pluck('order_batch_id')->unique()->count())->toBe(1)->and($orders->first()->order_batch_id)->not->toBeNull();

        $staff = commentStaff();
        $second = $orders->firstWhere('wearer_membership_id', $two->id);
        $batchComment = app(OrderComments::class)->postAsStaff($orders->first(), $staff, CommentAudience::PersonAndAdmins, 'Deliver all bags to the front office', onBatch: true);
        app(OrderComments::class)->postAsStaff($second, $staff, CommentAudience::PersonAndAdmins, 'Only this order');

        expect($batchComment->order_id)->toBeNull();

        // the placer reads the batch thread on either order; the second wearer reads only their own order's thread
        foreach ($orders as $order) {
            expect(app(OrderComments::class)->forStaff($order, $staff)->pluck('body')->contains('Deliver all bags to the front office'))->toBeTrue();
            actAs($w['eastAdmin']);
            expect(app(OrderComments::class)->forClient($order, $w['eastAdmin'])->pluck('body')->contains('Deliver all bags to the front office'))->toBeTrue();
        }

        actAs($two);
        expect(app(OrderComments::class)->forClient($second, $two)->pluck('body')->all())->toBe(['Only this order']);

        // an order outside the batch never shows the batch thread
        $outside = OrderDetail::query()->where('order_id', placeShopOrder($w['eastAdmin'], $w['eastAdmin'], $w['tops'], 1)->order_id)->first();
        expect($outside->order_batch_id)->toBeNull()
            ->and(app(OrderComments::class)->forStaff($outside, $staff)->pluck('body')->all())->toBe([]);
    });
});
