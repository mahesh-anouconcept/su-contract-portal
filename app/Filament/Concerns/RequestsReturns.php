<?php

namespace App\Filament\Concerns;

use App\Filament\Outcome;
use App\Lunar\Models\OrderLine;
use App\Models\Membership;
use App\Models\OrderDetail;
use App\Models\OrderReturn;
use App\Returns\ReturnRequests;
use App\Returns\ReturnRules;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Livewire\Attributes\Locked;
use Lunar\Admin\Models\Staff;

/**
 * The "Return" action that the orders desk (staff), My orders and Team orders (client) share. The
 * form lists only the items that can still be returned (shipped, not returned, not in another return)
 * with how many. The server makes the form's one-time token; the service checks the person, the
 * contract's return terms and the units again under the locks. The screens never write.
 */
trait RequestsReturns
{
    /** The one-time token of the open return form (server-made, never taken from the browser). */
    #[Locked]
    public ?string $returnToken = null;

    /**
     * @param  Closure(mixed): int  $orderId  the order id from the action's record, or the page's own order
     * @param  Closure(): (Staff|Membership)  $by  the signed-in person
     * @param  Closure(mixed): bool  $visible  whether this person may be offered the action (the service checks again)
     */
    protected function returnAction(Closure $orderId, Closure $by, Closure $visible, bool $isStaff): Action
    {
        return Action::make('return')
            ->label('Return items')
            ->icon('heroicon-m-arrow-uturn-left')
            ->color('gray')
            ->visible(fn (mixed $record = null): bool => $visible($record) && app(ReturnRules::class)->returnable($orderId($record)) !== [])
            ->modalHeading(fn (mixed $record = null): string => 'Return items from order #'.$orderId($record))
            ->modalDescription('Only items that have shipped can be returned. Southern Uniforms reviews the request and emails the result.')
            ->mountUsing(function (): void {
                $this->returnToken = ReturnRequests::newToken();
            })
            ->schema(function (mixed $record = null) use ($orderId, $isStaff): array {
                $id = $orderId($record);
                $order = OrderDetail::query()->where('order_id', $id)->firstOrFail();
                $rules = app(ReturnRules::class);
                $reasons = array_combine($rules->reasons($order), $rules->reasons($order));
                $fields = [
                    Select::make('kind')->label('Why is it coming back?')->required()->live()
                        ->options([OrderReturn::CHANGE_OF_MIND => 'Change of mind', OrderReturn::FAULTY => 'Faulty item'])->default(OrderReturn::CHANGE_OF_MIND),
                    Select::make('reason')->label('Reason')->options($reasons)->visible(fn ($get): bool => $get('kind') === OrderReturn::CHANGE_OF_MIND)
                        ->required(fn ($get): bool => $get('kind') === OrderReturn::CHANGE_OF_MIND),
                    Textarea::make('note')->label($isStaff ? 'Note (needed for a faulty item after the return window)' : 'Tell us more (optional)')->maxLength(500),
                ];

                foreach ($rules->returnable($id) as $lineId => $units) {
                    $label = (string) OrderLine::query()->whereKey($lineId)->value('description');
                    $fields[] = TextInput::make("qty_{$lineId}")->label("{$label}: how many (up to {$units})")->numeric()->integer()->minValue(0)->maxValue($units)->default(0);
                }

                return $fields;
            })
            ->action(function (array $data, mixed $record = null) use ($orderId, $by): void {
                $id = $orderId($record);
                $units = [];

                foreach ($data as $key => $value) {
                    if (str_starts_with((string) $key, 'qty_') && is_numeric($value) && (int) $value > 0) {
                        $units[(int) substr((string) $key, 4)] = (int) $value;
                    }
                }

                $kind = (string) ($data['kind'] ?? '');
                $reason = $kind === OrderReturn::FAULTY ? ReturnRules::FAULTY_REASON : (string) ($data['reason'] ?? '');

                $done = Outcome::run(function () use ($id, $by, $kind, $reason, $data, $units): void {
                    app(ReturnRequests::class)->request($id, $by(), $kind, $reason, isset($data['note']) ? (string) $data['note'] : null, $units, (string) $this->returnToken);
                }, 'Return requested');

                if ($done) {
                    $this->returnToken = null;
                }
            });
    }
}
