<?php

namespace App\Comments;

use App\Allowances\StaffActor;
use App\Auth\ClientAccess;
use App\Auth\ClientPermissions;
use App\Emails\EmailLink;
use App\Enums\CommentAudience;
use App\Filament\Staff\Pages\OrdersDesk;
use App\Models\Membership;
use App\Models\OrderBatch;
use App\Models\OrderComment;
use App\Models\OrderDetail;
use App\Orders\OrderApprovals;
use App\Orders\OrderRefused;
use App\Orders\OrderViews;
use App\Notifications\OrderCommentPosted;
use App\Support\ContractContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Lunar\Admin\Models\Staff;

/**
 * Comments on orders and bulk orders, and the ONE place that decides who may read, post, edit or
 * delete them. Every read runs inside the order's contract (the model's global scope).
 *
 * Audiences (CommentAudience), fixed when the comment is posted:
 * - Internal: staff only. A client query never loads one (it is filtered in SQL), so an internal
 *   comment cannot reach a client page, Livewire call, email or export.
 * - Client admins only: the admins above the order's people. Not the person (unless they are
 *   themselves an admin), and not a branch manager of another branch (see down, never sideways).
 * - Person and their admins: the order's buyer and wearer, plus those admins.
 * A comment on a bulk order's thread has one "person": the person who placed the batch. Its other
 * wearers do not read it (it can name the whole batch).
 *
 * An admin is the main admin, or an active person holding `orders.view-team` or `orders.approve`
 * who may see one of the order's people through ClientAccess (below them, in their own branch).
 *
 * Staff post with a permission per audience. A client person's own comment is always "Person and
 * their admins". The author may edit or delete their own comment for 15 minutes; an edit keeps the
 * audience and is audited with the before and after text (that is the history), and so is a delete
 * (a soft delete).
 */
final class OrderComments
{
    public const MAX_LENGTH = 2000;

    public const WINDOW_MINUTES = 15;

    public const COMMENT_PERMISSION = 'Comment:Order';

    public const CLIENT_ADMINS_PERMISSION = 'CommentClientAdmins:Order';

    public const INTERNAL_PERMISSION = 'CommentInternal:Order';

    private const POSTS_PER_MINUTE = 10;

    public function __construct(
        private readonly ClientAccess $access,
        private readonly OrderViews $views,
        private readonly OrderApprovals $approvals,
        private readonly ContractContext $context,
    ) {}

    /** The staff permission needed to post to an audience. */
    public static function permissionFor(CommentAudience $audience): string
    {
        return match ($audience) {
            CommentAudience::PersonAndAdmins => self::COMMENT_PERMISSION,
            CommentAudience::ClientAdmins => self::CLIENT_ADMINS_PERMISSION,
            CommentAudience::Internal => self::INTERNAL_PERMISSION,
        };
    }

    /**
     * Every comment of the order and its batch, for staff who may see the order's contract.
     *
     * @return Collection<int, OrderComment>
     */
    public function forStaff(OrderDetail $order, Staff $staff): Collection
    {
        $this->assertSameContract($order);
        StaffActor::assert($staff, OrdersDesk::PERMISSION);

        return $this->thread($order)->get();
    }

    /**
     * The comments of the order and its batch that this client person may read. Internal comments
     * are never loaded. A person who may not open the order reads nothing.
     *
     * @return Collection<int, OrderComment>
     */
    public function forClient(OrderDetail $order, ?Membership $me): Collection
    {
        $this->assertSameContract($order);

        if ($me === null || ! $this->mayOpen($me, $order)) {
            return new Collection;
        }

        $visible = $this->visibleIds($me);

        return $this->thread($order)->where('visibility', '!=', CommentAudience::Internal->value)->get()
            ->filter(fn (OrderComment $comment): bool => $this->clientSees($me, $comment, $order, $visible))->values();
    }

    /** Whether a client person may open this order at all (their own, their team's, or one they approve). */
    public function mayOpen(Membership $me, OrderDetail $order): bool
    {
        if (! $me->isActive()) {
            return false;
        }

        if ($this->views->mine($me)->where('order_id', $order->order_id)->exists() || $this->views->team($me)->where('order_id', $order->order_id)->exists()) {
            return true;
        }

        $buyer = $order->buyer_membership_id === null ? null : Membership::query()->find($order->buyer_membership_id);

        return $buyer !== null && $this->approvals->mayApprove($me, $buyer, $order->wearer_membership_id);
    }

    /** Posts a comment as staff. Staff may pick any audience they hold the permission for. */
    public function postAsStaff(OrderDetail $order, Staff $by, CommentAudience $audience, string $body, bool $onBatch = false): OrderComment
    {
        $body = self::cleaned($body);
        $this->throttle('staff', $by->getKey());

        return DB::transaction(function () use ($order, $by, $audience, $body, $onBatch): OrderComment {
            $staff = StaffActor::assert($by, self::permissionFor($audience));
            $order = $this->fresh($order);
            $comment = $this->create($order, $onBatch, OrderComment::STAFF, (int) $staff->getKey(), $audience, $body);
            $this->notify($order, $comment, 'Southern Uniforms', null);

            return $comment;
        });
    }

    /** Posts a client person's comment. Always "Person and their admins". */
    public function postAsClient(OrderDetail $order, Membership $by, string $body, bool $onBatch = false): OrderComment
    {
        $body = self::cleaned($body);
        $this->throttle('client', $by->getKey());

        return DB::transaction(function () use ($order, $by, $body, $onBatch): OrderComment {
            $me = $this->access->actor($by);
            $order = $this->fresh($order);

            if (! $this->mayOpen($me, $order)) {
                throw new AuthorizationException('You don’t have permission to do that.');
            }

            $comment = $this->create($order, $onBatch, OrderComment::CLIENT, (int) $me->getKey(), CommentAudience::PersonAndAdmins, $body, $me);
            $this->notify($order, $comment, (string) $me->user?->name, $me);

            return $comment;
        });
    }

    /** Changes the text of the author's own comment, within 15 minutes. The audience stays. */
    public function edit(int $commentId, Staff|Membership $by, string $body): OrderComment
    {
        $body = self::cleaned($body);

        return DB::transaction(function () use ($commentId, $by, $body): OrderComment {
            $comment = $this->ownOpenComment($commentId, $by);
            $comment->forceFill(['body' => $body, 'edited_at' => now()])->save();

            return $comment;
        });
    }

    /** Deletes (soft) the author's own comment, within 15 minutes. The audit keeps the text. */
    public function delete(int $commentId, Staff|Membership $by): void
    {
        DB::transaction(function () use ($commentId, $by): void {
            $this->ownOpenComment($commentId, $by)->delete();
        });
    }

    /** Minutes left to edit or delete, 0 when the window is over. */
    public static function minutesLeft(OrderComment $comment): int
    {
        return max(0, (int) ceil(now()->diffInSeconds($comment->created_at->copy()->addMinutes(self::WINDOW_MINUTES), false) / 60));
    }

    /**
     * Plain values for a screen: names, time in Sydney, the audience, and whether this viewer may
     * edit or delete each one. Every value is shown escaped.
     *
     * @param  Collection<int, OrderComment>  $comments
     * @return list<array{id: int, author: string, organisation: string, mine: bool, when: string, body: string, audience: string, audience_label: string, edited: bool, minutes_left: int, on_batch: bool}>
     */
    public function present(Collection $comments, Staff|Membership $viewer): array
    {
        $staff = Staff::query()->whereIn('id', $comments->where('author_type', OrderComment::STAFF)->pluck('author_id')->unique())->get()->keyBy('id');
        $people = Membership::query()->with(['user', 'account'])->whereIn('id', $comments->where('author_type', OrderComment::CLIENT)->pluck('author_id')->unique())->get()->keyBy('id');
        $contract = (string) $this->context->contract()->name;
        $rows = [];

        foreach ($comments as $comment) {
            $isStaff = $comment->author_type === OrderComment::STAFF;
            $mine = $comment->author_type === ($viewer instanceof Staff ? OrderComment::STAFF : OrderComment::CLIENT) && $comment->author_id === $viewer->getKey();
            $rows[] = [
                'id' => $comment->id,
                'author' => $isStaff ? (string) ($staff->get($comment->author_id)?->full_name ?? 'Southern Uniforms') : (string) ($people->get($comment->author_id)?->user?->name ?? 'Former person'),
                'organisation' => $isStaff ? 'Southern Uniforms' : $contract,
                'mine' => $mine,
                'when' => $comment->created_at->timezone('Australia/Sydney')->format('j M Y g:ia'),
                'body' => $comment->body,
                'audience' => $comment->visibility->value,
                'audience_label' => $comment->visibility->label(),
                'edited' => $comment->edited_at !== null,
                'minutes_left' => $mine ? self::minutesLeft($comment) : 0,
                'on_batch' => $comment->order_batch_id !== null,
            ];
        }

        return $rows;
    }

    /** Trims and checks the text: 1 to 2,000 characters, no control characters. Plain text only. */
    public static function cleaned(string $body): string
    {
        $body = trim(preg_replace('/[^\P{C}\n]/u', '', str_replace("\r\n", "\n", $body)) ?? '');

        if ($body === '') {
            throw new OrderRefused('Write a comment first.');
        }

        if (mb_strlen($body) > self::MAX_LENGTH) {
            throw new OrderRefused('A comment can be up to '.number_format(self::MAX_LENGTH).' characters.');
        }

        return $body;
    }

    /**
     * Whether this client person may read this comment. The single audience rule for client readers.
     *
     * @param  list<int>  $visible  the people this person may see (ClientAccess::visibleTo)
     */
    public function clientSees(Membership $me, OrderComment $comment, OrderDetail $order, array $visible): bool
    {
        if ($comment->visibility === CommentAudience::Internal || ! $me->isActive()) {
            return false;
        }

        $subjects = $this->subjects($comment, $order);
        $isPerson = in_array($me->getKey(), $subjects, true);
        $isAdmin = $this->isAdmin($me, $subjects, $visible);

        return match ($comment->visibility) {
            CommentAudience::PersonAndAdmins => $isPerson || $isAdmin,
            CommentAudience::ClientAdmins => $isAdmin,
            CommentAudience::Internal => false,
        };
    }

    /** @return Builder<OrderComment> */
    private function thread(OrderDetail $order): Builder
    {
        return OrderComment::query()->where(function (Builder $mine) use ($order): void {
            $mine->where('order_id', $order->order_id);

            if ($order->order_batch_id !== null) {
                $mine->orWhere('order_batch_id', $order->order_batch_id);
            }
        })->orderBy('id');
    }

    /**
     * The people a comment is "about": an order's buyer and wearer, or a batch's placer.
     *
     * @return list<int>
     */
    private function subjects(OrderComment $comment, OrderDetail $order): array
    {
        if ($comment->order_batch_id === null) {
            return array_values(array_filter([$order->buyer_membership_id, $order->wearer_membership_id], fn (?int $id): bool => $id !== null));
        }

        $placer = OrderBatch::query()->whereKey($comment->order_batch_id)->value('placed_by_membership_id');

        return $placer === null ? [] : [(int) $placer];
    }

    /**
     * @param  list<int>  $subjects
     * @param  list<int>  $visible
     */
    private function isAdmin(Membership $me, array $subjects, array $visible): bool
    {
        if (! $me->isActive()) {
            return false;
        }

        if ($me->is_main_admin) {
            return true;
        }

        $holds = $this->access->can($me, ClientPermissions::VIEW_ORDERS) || $this->access->can($me, ClientPermissions::APPROVE_ORDERS);

        return $holds && (in_array($me->getKey(), $subjects, true) || array_intersect($subjects, $visible) !== []);
    }

    /** @return list<int> */
    private function visibleIds(Membership $me): array
    {
        return $this->access->visibleTo($me)->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();
    }

    private function create(OrderDetail $order, bool $onBatch, string $authorType, int $authorId, CommentAudience $audience, string $body, ?Membership $client = null): OrderComment
    {
        if ($onBatch && $order->order_batch_id === null) {
            throw new OrderRefused('This order is not part of a bulk order.');
        }

        $comment = new OrderComment;
        $comment->forceFill([
            'order_id' => $onBatch ? null : $order->order_id,
            'order_batch_id' => $onBatch ? $order->order_batch_id : null,
            'author_type' => $authorType,
            'author_id' => $authorId,
            'visibility' => $audience->value,
            'body' => $body,
        ]);

        // A client may post only where the readers would include them: a batch thread belongs to its placer and their admins.
        if ($client !== null && ! $this->clientSees($client, $comment, $order, $this->visibleIds($client))) {
            throw new AuthorizationException('You don’t have permission to do that.');
        }

        $comment->save();

        return $comment;
    }

    /** The author's own comment, locked, still inside its 15 minutes, and its author still allowed. */
    private function ownOpenComment(int $commentId, Staff|Membership $by): OrderComment
    {
        if ($by instanceof Staff) {
            StaffActor::assert($by, OrdersDesk::PERMISSION);
            $type = OrderComment::STAFF;
            $me = null;
        } else {
            $me = $this->access->actor($by);
            $type = OrderComment::CLIENT;
        }

        $comment = OrderComment::query()->whereKey($commentId)->lockForWrite()->first() ?? throw (new ModelNotFoundException)->setModel(OrderComment::class, [$commentId]);

        if ($comment->author_type !== $type || $comment->author_id !== $by->getKey()) {
            throw new AuthorizationException('You don’t have permission to do that.');
        }

        if ($me !== null) {
            $order = OrderDetail::query()->where('order_id', $comment->order_id ?? OrderDetail::query()->where('order_batch_id', $comment->order_batch_id)->value('order_id'))->first();

            if ($order === null || ! $this->mayOpen($me, $order)) {
                throw new AuthorizationException('You don’t have permission to do that.');
            }
        }

        if (self::minutesLeft($comment) === 0) {
            throw new OrderRefused('Comments can be changed for '.self::WINDOW_MINUTES.' minutes after posting. Add a new comment instead.');
        }

        return $comment;
    }

    /** At most ten comments a minute from one person: a stuck key or a script cannot flood a thread. */
    private function throttle(string $type, int|string $id): void
    {
        $key = "order-comment:{$type}:{$id}";

        if (! RateLimiter::attempt($key, self::POSTS_PER_MINUTE, fn (): bool => true, 60)) {
            throw new OrderRefused('You are posting too fast. Wait a minute and try again.');
        }
    }

    private function assertSameContract(OrderDetail $order): void
    {
        if ($order->contract_id !== $this->context->id()) {
            throw new AuthorizationException('You don’t have permission to do that.');
        }
    }

    /** The order read again inside the current contract (a missing one is "not found"). */
    private function fresh(OrderDetail $order): OrderDetail
    {
        $this->assertSameContract($order);

        return OrderDetail::query()->where('order_id', $order->order_id)->firstOrFail();
    }

    /** Emails everyone who may read the comment, except its author. Internal comments email nobody. */
    private function notify(OrderDetail $order, OrderComment $comment, string $authorName, ?Membership $author): void
    {
        if ($comment->visibility === CommentAudience::Internal) {
            return;
        }

        $url = EmailLink::to('orders', 30);
        $notification = fn (): OrderCommentPosted => new OrderCommentPosted(
            $order->contract_id, '#'.$order->order_id, $authorName, $comment->visibility->label(), Str::limit($comment->body, 300), $url,
        );

        foreach (Membership::query()->with(['user', 'role'])->get() as $candidate) {
            if (($author !== null && $candidate->is($author)) || $candidate->is_recipient || $candidate->user === null) {
                continue;
            }

            $involved = in_array($candidate->getKey(), [$order->buyer_membership_id, $order->wearer_membership_id], true) || $candidate->is_main_admin
                || array_intersect([ClientPermissions::VIEW_ORDERS, ClientPermissions::APPROVE_ORDERS], $this->access->permissionsOf($candidate)) !== [];

            if ($involved && $this->mayOpen($candidate, $order) && $this->clientSees($candidate, $comment, $order, $this->visibleIds($candidate))) {
                Notification::send($candidate->user, $notification());
            }
        }
    }
}
