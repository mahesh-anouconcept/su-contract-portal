<?php

namespace App\Filament\Concerns;

use App\Comments\OrderComments;
use App\Enums\CommentAudience;
use App\Filament\Outcome;
use App\Models\Membership;
use App\Models\OrderDetail;
use App\Orders\OrderRefused;
use Livewire\Attributes\Locked;
use Lunar\Admin\Models\Staff;

/**
 * The comment section of an order page (staff and client). The page names the order and who is
 * signed in; every action goes to App\Comments\OrderComments, which checks the person again. What a
 * person can read is decided there, never here: the page only shows what it is given.
 */
trait HasOrderComments
{
    public string $commentBody = '';

    /** Staff only. A client person's comment is always "Person and their admins" (the server ignores this for them). */
    public string $commentAudience = 'internal';

    /** Whether the comment goes on the whole bulk order instead of this one order. */
    public bool $commentOnBatch = false;

    public string $commentFilter = 'all';

    #[Locked]
    public ?int $editingCommentId = null;

    public string $editBody = '';

    abstract protected function commentOrder(): OrderDetail;

    abstract protected function commentViewer(): Staff|Membership;

    public function postComment(): void
    {
        $this->validate(['commentBody' => ['required', 'string', 'max:'.OrderComments::MAX_LENGTH]]);

        $posted = Outcome::run(function (): void {
            $viewer = $this->commentViewer();
            $comments = app(OrderComments::class);

            if ($viewer instanceof Staff) {
                $audience = CommentAudience::tryFrom($this->commentAudience) ?? throw new OrderRefused('Choose who can read this comment.');
                $comments->postAsStaff($this->commentOrder(), $viewer, $audience, $this->commentBody, $this->commentOnBatch);
            } else {
                $comments->postAsClient($this->commentOrder(), $viewer, $this->commentBody, $this->commentOnBatch);
            }
        }, 'Comment posted');

        if ($posted) {
            $this->commentBody = '';
        }
    }

    public function startEditingComment(int $id): void
    {
        $row = collect($this->commentRows())->firstWhere('id', $id);

        if ($row !== null && $row['mine'] && $row['minutes_left'] > 0) {
            $this->editingCommentId = $id;
            $this->editBody = $row['body'];
        }
    }

    public function cancelEditingComment(): void
    {
        $this->editingCommentId = null;
        $this->editBody = '';
    }

    public function saveEditedComment(): void
    {
        $this->validate(['editBody' => ['required', 'string', 'max:'.OrderComments::MAX_LENGTH]]);

        if ($this->editingCommentId !== null && Outcome::run(fn () => app(OrderComments::class)->edit($this->editingCommentId, $this->commentViewer(), $this->editBody), 'Comment changed')) {
            $this->cancelEditingComment();
        }
    }

    public function deleteComment(int $id): void
    {
        Outcome::run(fn () => app(OrderComments::class)->delete($id, $this->commentViewer()), 'Comment deleted');
    }

    public function setCommentFilter(string $filter): void
    {
        $this->commentFilter = in_array($filter, ['all', ...array_column(CommentAudience::cases(), 'value')], true) ? $filter : 'all';
    }

    /**
     * What the comment section shows: only comments this person may read (the service filters).
     *
     * @return list<array{id: int, author: string, organisation: string, mine: bool, when: string, body: string, audience: string, audience_label: string, edited: bool, minutes_left: int, on_batch: bool}>
     */
    protected function commentRows(): array
    {
        $viewer = $this->commentViewer();
        $comments = app(OrderComments::class);
        $order = $this->commentOrder();

        return $comments->present($viewer instanceof Staff ? $comments->forStaff($order, $viewer) : $comments->forClient($order, $viewer), $viewer);
    }

    /**
     * The values the comment view needs.
     *
     * @return array<string, mixed>
     */
    protected function commentViewData(): array
    {
        $viewer = $this->commentViewer();
        $order = $this->commentOrder();
        $rows = $this->commentRows();
        $isStaff = $viewer instanceof Staff;
        $allowed = $isStaff
            ? array_values(array_filter(CommentAudience::cases(), fn (CommentAudience $audience): bool => $viewer->can(OrderComments::permissionFor($audience))))
            : [CommentAudience::PersonAndAdmins];

        return [
            'rows' => $rows,
            'counts' => collect($rows)->countBy('audience')->all(),
            'isStaff' => $isStaff,
            'audiences' => $allowed,
            'inBatch' => $order->order_batch_id !== null,
            'filter' => $this->commentFilter,
            'editingId' => $this->editingCommentId,
            'windowMinutes' => OrderComments::WINDOW_MINUTES,
        ];
    }
}
