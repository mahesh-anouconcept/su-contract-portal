<?php

namespace App\Filament\Staff\Pages;

use App\Allowances\StaffActor;
use App\Filament\Concerns\HasOrderComments;
use App\Filament\Outcome;
use App\Filament\Staff\Pages\Concerns\LivesInContract;
use App\Models\Membership;
use App\Models\OrderBatch;
use App\Models\OrderDetail;
use App\Orders\BulkOrderPage;
use App\Orders\OrderApprovals;
use App\Orders\OrderRefused;
use App\Orders\StaffOrderReader;
use App\Support\ContractContext;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Textarea;
use Filament\Pages\Page;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\HtmlString;
use Livewire\Attributes\Locked;
use Lunar\Admin\Models\Staff;

/**
 * One bulk order for staff who may see its contract (`?batch=`): the people in it, the batch totals,
 * the approval, and the one comment thread the whole batch shares. The batch is found through the
 * staff reader on every request (its orders, limited to the contracts the person may see), so another
 * contract's batch is a 404. Approve and send back run on each order through OrderApprovals, which
 * checks the person and the order again under its own lock.
 */
class OrderBatchRecord extends Page
{
    use ChecksDeskAccess;
    use HasOrderComments {
        commentRows as private threadRows;
        commentViewData as private threadViewData;
    }
    use LivesInContract;
    use StaffAllowanceActor;

    protected static ?string $title = 'Bulk order';

    protected static bool $shouldRegisterNavigation = false;

    protected string $view = 'filament.staff.pages.order-batch-record';

    #[Locked]
    public ?int $batchId = null;

    /** @var array<string, mixed>|null the batch figures, read once per request */
    private ?array $summary = null;

    /** Whether the whole list of people shows, instead of the first six. */
    public bool $showAll = false;

    protected static function pathInContract(): string
    {
        return 'orders/batches/{batchId}';
    }

    public static function canAccess(): bool
    {
        return StaffActor::allows(Filament::auth()->user(), OrdersDesk::PERMISSION);
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);

        $this->batchId = $this->addressedId('batchId', 'batch');
        $this->enterBatch();
        $this->settleAddress(app(ContractContext::class)->contract(), ['batchId' => $this->batchId]);
        $this->commentOnBatch = true;
        $this->commentAudience = $this->commentViewData()['audiences'][0]->value ?? 'internal';
    }

    /** Every Livewire request, before any action or render: find the batch again and set its contract. */
    public function hydrate(): void
    {
        abort_unless(static::canAccess(), 403);
        $this->enterBatch();
        $this->commentOnBatch = true;
    }

    /** A browser update sent in the same request as postComment cannot move the comment off the batch. */
    public function updatedCommentOnBatch(): void
    {
        $this->commentOnBatch = true;
    }

    public function getTitle(): string
    {
        return $this->batchId === null ? 'Bulk order' : "Bulk order #{$this->batchId}";
    }

    public function getHeading(): string|Htmlable
    {
        $page = $this->summary();

        return new HtmlString(view('filament.staff.batch-heading', ['title' => $page['title'], 'state' => $page['state'], 'backUrl' => OrdersDesk::getUrl()])->render());
    }

    /** "Placed 11/12/2026 at 3:40 pm by Karen Lowe for 12 people · Bayside Schools · Senior campus" */
    public function getSubheading(): ?string
    {
        $page = $this->summary();

        return "Placed {$page['placed']} by {$page['placedBy']} for {$page['count']} ".($page['count'] === 1 ? 'person' : 'people')
            .' · '.app(ContractContext::class)->contract()->name.($page['branch'] === '' ? '' : ' · '.$page['branch']);
    }

    public function toggleAll(): void
    {
        $this->showAll = ! $this->showAll;
    }

    /**
     * The comments of the whole bulk order only; each order's own thread stays on its own page.
     *
     * @return list<array{id: int, author: string, organisation: string, mine: bool, when: string, body: string, audience: string, audience_label: string, edited: bool, minutes_left: int, on_batch: bool}>
     */
    protected function commentRows(): array
    {
        return array_values(array_filter($this->threadRows(), fn (array $row): bool => $row['on_batch']));
    }

    /** @return array<string, mixed> */
    protected function commentViewData(): array
    {
        return ['inBatch' => false] + $this->threadViewData();
    }

    protected function commentOrder(): OrderDetail
    {
        return OrderDetail::query()->where('order_batch_id', (int) $this->batchId)->orderBy('order_id')->firstOrFail();
    }

    protected function commentViewer(): Staff|Membership
    {
        return self::actor();
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $page = $this->summary();

        return [
            'page' => $page,
            'comments' => $this->commentViewData(),
            'contractName' => app(ContractContext::class)->contract()->name,
            'orderUrl' => fn (int $orderId): string => OrderDeskRecord::getUrl(['orderId' => $orderId]),
            'canApprove' => $page['waiting'] !== [] && StaffActor::allows(Filament::auth()->user(), OrderApprovals::APPROVE_PERMISSION),
            'showAll' => $this->showAll,
        ];
    }

    /** @return list<Action> */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('packingSlips')->label('Packing slips')->icon('heroicon-m-printer')->color('gray')
                ->url(fn (): string => OrderPackingSlip::getUrl(['batchId' => $this->batchId])),
            $this->approveAction(),
            $this->sendBackAction(),
        ];
    }

    private function approveAction(): Action
    {
        return Action::make('approveAll')
            ->label('Approve order')
            ->icon('heroicon-m-check')
            ->requiresConfirmation()
            ->modalHeading('Approve every order waiting in this bulk order?')
            ->modalDescription('Each order is checked again as it is approved. Any that can no longer be approved are left as they are.')
            ->visible(fn (): bool => $this->mayDecide())
            ->action(fn () => $this->eachWaiting(fn (int $orderId) => app(OrderApprovals::class)->approve($orderId, self::actor()), 'approved'));
    }

    private function sendBackAction(): Action
    {
        return Action::make('sendBackAll')
            ->label('Send back')
            ->color('gray')
            ->extraAttributes(['class' => 'hidden'])
            ->modalHeading('Reject every order waiting in this bulk order?')
            ->modalDescription('The allowance is given back and anything paid by card is refunded in full.')
            ->schema([Textarea::make('reason')->label('Why')->required()->minLength(3)->maxLength(500)])
            ->visible(fn (): bool => $this->mayDecide())
            ->action(fn (array $data) => $this->eachWaiting(fn (int $orderId) => app(OrderApprovals::class)->reject($orderId, self::actor(), (string) $data['reason']), 'rejected'));
    }

    private function mayDecide(): bool
    {
        return StaffActor::allows(Filament::auth()->user(), OrderApprovals::APPROVE_PERMISSION)
            && OrderDetail::query()->where('order_batch_id', (int) $this->batchId)->where('state', 'awaiting_approval')->exists();
    }

    /**
     * Runs one decision on each waiting order, one by one. One refused order never stops the rest.
     *
     * @param  callable(int): void  $decide
     */
    private function eachWaiting(callable $decide, string $verb): void
    {
        $done = 0;
        $left = [];

        foreach (OrderDetail::query()->where('order_batch_id', (int) $this->batchId)->where('state', 'awaiting_approval')->orderBy('order_id')->pluck('order_id') as $orderId) {
            try {
                $decide((int) $orderId);
                $done++;
            } catch (OrderRefused|AuthorizationException|ModelNotFoundException) {
                $left[] = '#'.$orderId;
            }
        }

        $this->summary = null;

        Outcome::run(function () use ($left): void {
            if ($left !== []) {
                throw new OrderRefused('Not changed: '.implode(', ', $left).'. Open each one to see why.');
            }
        }, $done === 1 ? "1 order {$verb}" : "{$done} orders {$verb}");
    }

    /** @return array<string, mixed> */
    private function summary(): array
    {
        return $this->summary ??= app(BulkOrderPage::class)->for($this->batch());
    }

    /** The batch inside its contract (the contract is already set). */
    private function batch(): OrderBatch
    {
        return OrderBatch::query()->whereKey((int) $this->batchId)->firstOrFail();
    }

    /** Finds the batch through the staff reader (its orders, limited to the staff member's contracts) and works inside its contract. */
    private function enterBatch(): void
    {
        abort_if($this->batchId === null, 404);

        $order = app(StaffOrderReader::class)->orders()->where('order_details.order_batch_id', $this->batchId)->first();
        abort_if($order === null, 404);

        app(ContractContext::class)->set($order->contract);
    }
}
