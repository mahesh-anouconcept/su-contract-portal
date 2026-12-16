<?php

namespace App\Filament\Staff\Pages;

use App\Allowances\StaffActor;
use App\Filament\Outcome;
use App\Filament\Staff\Pages\Concerns\LivesInContract;
use App\Lunar\Models\OrderLine;
use App\Models\OrderReturn;
use App\Models\OrderReturnLine;
use App\Models\RefundRequest;
use App\Returns\ReturnCompletion;
use App\Returns\ReturnRequests;
use App\Returns\ReturnSlipData;
use App\Returns\StaffReturnReader;
use App\Support\ContractContext;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Pages\Page;
use Livewire\Attributes\Locked;
use UnitEnum;

/**
 * One return, for staff who may see its contract (`?return=`). The return is found through the staff
 * reader on every request, so a limited person gets a 404 for another contract's return, and access
 * taken away mid-session ends the page. Approve, reject, receive and complete each check the person
 * again, under the order and return locks (ReturnRequests, ReturnCompletion).
 */
class ReturnRecord extends Page
{
    use ChecksDeskAccess;
    use LivesInContract;
    use StaffAllowanceActor;

    protected static ?string $title = 'Return';

    protected static bool $shouldRegisterNavigation = false;

    protected static string|UnitEnum|null $navigationGroup = 'Orders';

    protected string $view = 'filament.staff.pages.return-record';

    #[Locked]
    public ?int $returnId = null;

    protected static function pathInContract(): string
    {
        return 'returns/{returnId}';
    }

    public static function canAccess(): bool
    {
        return StaffActor::allows(Filament::auth()->user(), ReturnsDesk::PERMISSION);
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);

        $this->returnId = $this->addressedId('returnId', 'return');
        $this->enterReturn();
        $this->settleAddress(app(ContractContext::class)->contract(), ['returnId' => $this->returnId]);
    }

    /** Every Livewire request, before any action or render: find the record again and set its contract. */
    public function hydrate(): void
    {
        $this->enterReturn();
    }

    public function getTitle(): string
    {
        return $this->returnId === null ? 'Return' : $this->record()->rma;
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $return = $this->record();

        return [
            'slip' => app(ReturnSlipData::class)->for($return),
            'return' => $return,
            'parts' => $return->lines,
            'conditions' => OrderReturnLine::CONDITIONS,
            'refunds' => RefundRequest::query()->where('order_id', $return->order_id)->where('cause', 'like', 'return:'.$return->rma.':%')->orderBy('id')->get(),
        ];
    }

    /** @return list<Action> */
    protected function getHeaderActions(): array
    {
        return [$this->approveAction(), $this->rejectAction(), $this->receiveAction(), $this->completeAction()];
    }

    private function approveAction(): Action
    {
        return Action::make('approve')->label('Approve return')->icon('heroicon-m-check')->color('success')
            ->visible(fn (): bool => $this->record()->status === OrderReturn::REQUESTED && StaffActor::allows(Filament::auth()->user(), ReturnRequests::APPROVE_PERMISSION))
            ->requiresConfirmation()
            ->modalDescription('The person is emailed and sends the items back. Nothing is refunded until the items are received and checked.')
            ->action(fn () => Outcome::run(fn () => app(ReturnRequests::class)->approve((int) $this->returnId, self::actor()), 'Return approved'));
    }

    private function rejectAction(): Action
    {
        return Action::make('reject')->label('Reject return')->icon('heroicon-m-x-mark')->color('danger')
            ->visible(fn (): bool => $this->record()->status === OrderReturn::REQUESTED && StaffActor::allows(Filament::auth()->user(), ReturnRequests::APPROVE_PERMISSION))
            ->schema([Textarea::make('reason')->label('Why')->required()->minLength(3)->maxLength(500)])
            ->action(fn (array $data) => Outcome::run(fn () => app(ReturnRequests::class)->reject((int) $this->returnId, self::actor(), (string) $data['reason']), 'Return rejected'));
    }

    private function receiveAction(): Action
    {
        return Action::make('receive')->label('Record items received')->icon('heroicon-m-inbox-arrow-down')->color('primary')
            ->visible(fn (): bool => $this->record()->status === OrderReturn::APPROVED && StaffActor::allows(Filament::auth()->user(), ReturnRequests::RECEIVE_PERMISSION))
            ->modalDescription('Count the items and say what condition they are in. Items damaged by the wearer, and items that did not arrive, get no refund or credit.')
            ->schema(function (): array {
                $fields = [];

                foreach ($this->record()->lines as $part) {
                    $label = (string) OrderLine::query()->whereKey($part->order_line_id)->value('description');
                    $fields[] = TextInput::make("received_{$part->order_line_id}")->label("{$label}: received (of {$part->quantity})")->numeric()->integer()->minValue(0)->maxValue($part->quantity)->default($part->quantity)->required();
                    $fields[] = Select::make("condition_{$part->order_line_id}")->label("{$label}: condition")->options(OrderReturnLine::CONDITIONS)->default(OrderReturnLine::AS_NEW);
                }

                return $fields;
            })
            ->action(function (array $data): void {
                $items = [];

                foreach ($this->record()->lines as $part) {
                    $items[$part->order_line_id] = ['received' => (int) ($data["received_{$part->order_line_id}"] ?? -1), 'condition' => $data["condition_{$part->order_line_id}"] ?? null];
                }

                Outcome::run(fn () => app(ReturnRequests::class)->receive((int) $this->returnId, $items, self::actor()), 'Items recorded as received');
            });
    }

    private function completeAction(): Action
    {
        return Action::make('complete')->label('Finish return (refund and allowance)')->icon('heroicon-m-banknotes')->color('warning')
            ->visible(fn (): bool => $this->record()->status === OrderReturn::RECEIVED && StaffActor::allows(Filament::auth()->user(), ReturnRequests::APPROVE_PERMISSION))
            ->requiresConfirmation()
            ->modalDescription('Refunds the card for returned card-paid items, gives allowance back, and lets the next billing run take employer-paid items off the invoice. This cannot be undone.')
            ->action(fn () => Outcome::run(fn () => app(ReturnCompletion::class)->complete((int) $this->returnId, self::actor()), 'Return finished'));
    }

    /** The return inside its contract (the contract is already set). */
    private function record(): OrderReturn
    {
        return OrderReturn::query()->whereKey((int) $this->returnId)->with('lines')->firstOrFail();
    }

    /** Finds the return through the staff reader (every request) and works inside its contract. */
    private function enterReturn(): void
    {
        if ($this->returnId === null) {
            abort(404);
        }

        $return = app(StaffReturnReader::class)->find($this->returnId);
        abort_if($return === null, 404);

        app(ContractContext::class)->set($return->contract);
    }
}
