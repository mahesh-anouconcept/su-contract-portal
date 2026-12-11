<?php

namespace App\Filament\Staff\Pages;

use App\Allowances\StaffActor;
use App\Enums\OrderState;
use App\Enums\Payer;
use App\Enums\RefundStatus;
use App\Filament\Concerns\RequestsReturns;
use App\Filament\OrderScreens;
use App\Filament\Outcome;
use App\Lunar\Staff\Cents;
use App\Models\OrderApproval;
use App\Models\OrderDetail;
use App\Models\RefundRequest;
use App\Orders\BillableFrom;
use App\Orders\OrderApprovals;
use App\Orders\OrderExits;
use App\Orders\OrderSummary;
use App\Orders\PlacedLine;
use App\Orders\PlacedLines;
use App\Orders\RefundCap;
use App\Orders\StaffOrderReader;
use App\Orders\StaffRefunds;
use App\Returns\ReturnRequests;
use App\Shipping\OrderShipping;
use App\Support\ContractContext;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Pages\Page;
use Illuminate\Auth\Access\AuthorizationException;
use InvalidArgumentException;
use Livewire\Attributes\Locked;
use Lunar\Admin\Models\Staff;
use UnitEnum;

/**
 * One order, for staff who may see its contract (`?order=`). The order is found through the staff
 * reader on every request, so a limited person gets a 404 for another contract's order, and access
 * taken away mid-session ends the page. The page then works inside that order's own contract.
 *
 * Approve and reject (OrderScreens), cancel (OrderExits) and refunds (StaffRefunds) each check the
 * person again, under the order lock.
 */
class OrderDeskRecord extends Page
{
    use ChecksDeskAccess;
    use RequestsReturns;
    use StaffAllowanceActor;

    protected static ?string $slug = 'order-desk/order';

    protected static ?string $title = 'Order';

    protected static bool $shouldRegisterNavigation = false;

    protected static string|UnitEnum|null $navigationGroup = 'Orders';

    protected string $view = 'filament.staff.pages.order-desk-record';

    #[Locked]
    public ?int $orderId = null;

    /** The one-time token of the open refund form (server-made, never taken from the browser). */
    #[Locked]
    public ?string $refundToken = null;

    public static function canAccess(): bool
    {
        return StaffActor::allows(Filament::auth()->user(), OrdersDesk::PERMISSION);
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);

        $this->orderId = request()->integer('order') ?: null;
        $this->enterOrder();
    }

    /** Every Livewire request, before any action or render: find the record again and set its contract. */
    public function hydrate(): void
    {
        $this->enterOrder();
    }

    public function getTitle(): string
    {
        return $this->orderId === null ? 'Order' : "Order #{$this->orderId}";
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $order = $this->detail();

        return [
            'summary' => app(OrderSummary::class)->for($this->orderId ?? 0),
            'contractName' => app(ContractContext::class)->contract()->name,
            'billable' => BillableFrom::of($this->located()),
            'shipping' => app(OrderShipping::class)->for($order->order_id),
            'refunds' => RefundRequest::query()->where('order_id', $order->order_id)->orderBy('id')->get(),
            'order' => $order,
        ];
    }

    /** @return list<Action> */
    protected function getHeaderActions(): array
    {
        return [$this->approveAction(), $this->rejectAction(), $this->cancelAction(), $this->refundAction(), $this->alternativeAction(), $this->returnItemsAction()];
    }

    private function approveAction(): Action
    {
        return OrderScreens::approveAction(fn () => self::actor())
            ->record(fn (): OrderDetail => $this->detail())
            ->visible(fn (): bool => $this->waitsForUs() && StaffActor::allows(Filament::auth()->user(), OrderApprovals::APPROVE_PERMISSION));
    }

    private function rejectAction(): Action
    {
        return OrderScreens::rejectAction(fn () => self::actor())
            ->record(fn (): OrderDetail => $this->detail())
            ->visible(fn (): bool => $this->waitsForUs() && StaffActor::allows(Filament::auth()->user(), OrderApprovals::APPROVE_PERMISSION));
    }

    private function cancelAction(): Action
    {
        return Action::make('cancel')
            ->label(fn (): string => $this->partlyShipped() ? 'Cancel the rest' : 'Cancel order')
            ->icon('heroicon-m-x-circle')
            ->color('danger')
            ->visible(fn (): bool => ($this->detail()->state->canMoveTo(OrderState::Cancelled) || $this->partlyShipped()) && StaffActor::allows(Filament::auth()->user(), OrderExits::CANCEL_PERMISSION))
            ->modalHeading(fn (): string => $this->partlyShipped() ? "Cancel the rest of order #{$this->orderId}?" : "Cancel order #{$this->orderId}?")
            ->modalDescription(fn (): string => $this->partlyShipped()
                ? 'What has shipped stays shipped and is still billed. Items not yet shipped are cancelled, their allowance is given back and anything the person paid by card for them is refunded.'
                : 'The allowance is given back and anything the person paid by card for unshipped items is refunded.')
            ->schema([Textarea::make('reason')->label('Why')->required()->minLength(3)->maxLength(500)])
            ->action(fn (array $data) => Outcome::run(
                fn () => $this->partlyShipped()
                    ? app(OrderExits::class)->cancelRest((int) $this->orderId, self::actor(), (string) $data['reason'])
                    : app(OrderExits::class)->cancel((int) $this->orderId, self::actor(), (string) $data['reason']),
                $this->partlyShipped() ? 'The rest of the order is cancelled' : 'Order cancelled',
            ));
    }

    private function returnItemsAction(): Action
    {
        return $this->returnAction(
            fn (): int => (int) $this->orderId,
            fn (): Staff => self::actor(),
            fn (): bool => StaffActor::allows(Filament::auth()->user(), ReturnRequests::CREATE_PERMISSION),
            true,
        );
    }

    private function partlyShipped(): bool
    {
        return $this->detail()->state === OrderState::PartiallyShipped;
    }

    private function refundAction(): Action
    {
        return Action::make('refund')
            ->label('Refund an item')
            ->icon('heroicon-m-receipt-refund')
            ->color('warning')
            ->visible(fn (): bool => $this->refundableLines() !== [] && StaffActor::allows(Filament::auth()->user(), StaffRefunds::PERMISSION))
            ->modalHeading(fn (): string => "Refund an item on order #{$this->orderId}")
            ->modalDescription('Refunds go back to the person’s card, for items that have shipped. Allowance is not changed here.')
            ->mountUsing(function (): void {
                $this->refundToken = StaffRefunds::newToken();
            })
            ->schema([
                Select::make('line')->label('Item')->required()->options(fn (): array => $this->refundableLines()),
                TextInput::make('amount')->label('Amount (dollars)')->required()->helperText('For example 12.50. Up to what was paid for the shipped units.'),
                Textarea::make('reason')->label('Why')->required()->minLength(3)->maxLength(500),
            ])
            ->action(function (array $data): void {
                $done = Outcome::run(function () use ($data): void {
                    try {
                        $cents = Cents::fromDollars((string) $data['amount']);
                    } catch (InvalidArgumentException $invalid) {
                        throw new AuthorizationException($invalid->getMessage());
                    }

                    app(StaffRefunds::class)->refund((int) $this->orderId, (int) $data['line'], $cents, (string) $data['reason'], (string) $this->refundToken, self::actor());
                }, 'Refund requested');

                if ($done) {
                    $this->refundToken = null;
                }
            });
    }

    private function alternativeAction(): Action
    {
        return Action::make('alternativeRefund')
            ->label('Record another way of repaying')
            ->icon('heroicon-m-banknotes')
            ->color('gray')
            ->visible(fn (): bool => $this->failedRefunds() !== [] && StaffActor::allows(Filament::auth()->user(), StaffRefunds::PERMISSION))
            ->modalHeading('A refund failed: record how it was repaid')
            ->schema([
                Select::make('refund')->label('Failed refund')->required()->options(fn (): array => $this->failedRefunds()),
                TextInput::make('reference')->label('Bank transfer reference')->required()->maxLength(120),
            ])
            ->action(fn (array $data) => Outcome::run(
                fn () => app(StaffRefunds::class)->recordAlternative((int) $this->orderId, (int) $data['refund'], (string) $data['reference'], self::actor()),
                'Recorded',
            ));
    }

    /** @return array<int, string> card-paid items that have shipped, as line id => label */
    private function refundableLines(): array
    {
        $options = [];

        foreach (app(PlacedLines::class)->ofOrder((int) $this->orderId) as $line) {
            $shipped = $line->lineTotalCents - $line->unshippedCents();

            if ($line->payer === Payer::Employee && RefundCap::left($line) > 0) {
                $options[$line->id] = $this->lineLabel($line, $shipped);
            }
        }

        return $options;
    }

    private function lineLabel(PlacedLine $line, int $shipped): string
    {
        return "{$line->label} (paid ".Cents::format($line->lineTotalCents).', shipped value '.Cents::format($shipped).')';
    }

    /** @return array<int, string> */
    private function failedRefunds(): array
    {
        return RefundRequest::query()->where('order_id', (int) $this->orderId)->where('status', RefundStatus::Failed->value)
            ->whereNull('alternative_refund_recorded_at')->orderBy('id')->get()
            ->mapWithKeys(fn (RefundRequest $refund): array => [$refund->id => 'Refund #'.$refund->id.' for '.Cents::format($refund->amount_cents)])->all();
    }

    private function waitsForUs(): bool
    {
        return $this->detail()->state === OrderState::AwaitingApproval
            && OrderApproval::query()->where('order_id', (int) $this->orderId)->where('kind', OrderApproval::SU)->where('decision', OrderApproval::PENDING)->exists();
    }

    /** The order inside its contract (the contract is already set). */
    private function detail(): OrderDetail
    {
        return OrderDetail::query()->where('order_id', (int) $this->orderId)->firstOrFail();
    }

    /** The order as the staff reader returns it, for the delivery and billing figures. */
    private function located(): OrderDetail
    {
        return app(StaffOrderReader::class)->order((int) $this->orderId) ?? abort(404);
    }

    /** Finds the order through the staff reader (every request) and works inside its contract. */
    private function enterOrder(): void
    {
        if ($this->orderId === null) {
            abort(404);
        }

        $order = app(StaffOrderReader::class)->order($this->orderId);
        abort_if($order === null, 404);

        app(ContractContext::class)->set($order->contract);
    }
}
