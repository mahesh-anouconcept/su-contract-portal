<?php

namespace App\Filament\Client\Pages;

use App\Enums\FieldShowsOn;
use App\Enums\OrderState;
use App\Filament\Client\Pages\Concerns\ChecksShopAccess;
use App\Lunar\Models\OrderAddress;
use App\Models\OrderDetail;
use App\Orders\CardPayments;
use App\Orders\OrderSummary;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Livewire\Attributes\Locked;
use Override;

/**
 * The order confirmation: order number, state, what was ordered and who pays, where it goes and
 * what happens next. Only the person who placed the order, or the person it is for, can open it:
 * any other order, including one in another contract, is not found. (13B adds the full order
 * lists and the "ordering for others" views.)
 */
class OrderConfirmationPage extends Page
{
    use ChecksShopAccess;

    protected static ?string $title = 'Order placed';

    protected static bool $shouldRegisterNavigation = false;

    #[Locked]
    public int $order = 0;

    public static function getRoutePath(Panel $panel): string
    {
        return '/orders/{orderId}';
    }

    public function mount(int $orderId): void
    {
        $this->order = $orderId;
        abort_if($this->detail() === null, 404);
    }

    #[Override]
    public function content(Schema $schema): Schema
    {
        $detail = $this->detail() ?? abort(404);
        $address = OrderAddress::query()->where('order_id', $detail->order_id)->where('type', 'shipping')->first();

        return $schema->components([View::make('filament.shop.confirmation')->viewData([
            'summary' => app(OrderSummary::class)->for($detail->order_id),
            'state' => $detail->state,
            'address' => $address === null ? null : trim("{$address->first_name}, {$address->line_one}".($address->line_two ? ", {$address->line_two}" : '').", {$address->city} {$address->state} {$address->postcode}", ', '),
            'place' => $address?->company_name,
            'fields' => $detail->fieldsShownOn(FieldShowsOn::OrderForm),
            'payUrl' => $detail->state === OrderState::AwaitingPayment ? app(CardPayments::class)->startUrl($detail->order_id) : null,
            'shopUrl' => Shop::getUrl(),
        ])]);
    }

    /** The order, if the signed-in person placed it or it is for them. */
    private function detail(): ?OrderDetail
    {
        $me = self::me();

        if ($me === null) {
            return null;
        }

        return OrderDetail::query()->with(['buyer.user', 'wearer.user'])->where('order_id', $this->order)
            ->where(fn ($query) => $query->where('buyer_membership_id', $me->getKey())->orWhere('wearer_membership_id', $me->getKey()))
            ->first();
    }
}
