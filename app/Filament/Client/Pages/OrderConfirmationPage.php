<?php

namespace App\Filament\Client\Pages;

use App\Branding\ContractBrand;
use App\Comments\OrderComments;
use App\ContractEngine\DeliveryChoice;
use App\ContractEngine\PersonAddresses;
use App\Enums\FieldShowsOn;
use App\Enums\OrderState;
use App\Exceptions\ActingRefused;
use App\Filament\Client\Pages\Concerns\ChecksShopAccess;
use App\Filament\Client\Shell\AllowanceMeter;
use App\Filament\Client\Shell\OrderProgress;
use App\Filament\Concerns\HasOrderComments;
use App\Lunar\Models\OrderAddress;
use App\Models\Membership;
use App\Models\OrderDetail;
use App\Models\PersonAddress;
use App\Orders\OrderSummary;
use App\Payments\PaymentAlreadyMade;
use App\Payments\PaymentIntentService;
use App\Returns\ReturnRequests;
use App\Settings\Integrations;
use App\Support\ContractContext;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Log;
use Livewire\Attributes\Locked;
use Lunar\Admin\Models\Staff;
use Override;
use Throwable;

/**
 * The order confirmation: order number, state, what was ordered and who pays, where it goes and
 * what happens next. Only the person who placed the order, or the person it is for, can open it:
 * any other order, including one in another contract, is not found. (13B adds the full order
 * lists and the "ordering for others" views.)
 */
class OrderConfirmationPage extends Page
{
    use ChecksShopAccess;
    use HasOrderComments;

    protected static ?string $title = 'Order';

    /** The page also opens from My orders later, so the title is the order number, not "placed". */
    #[Override]
    public function getTitle(): string|Htmlable
    {
        return "Order #{$this->order}";
    }

    /** The page draws its own heading (the number, the state and when it was placed). */
    #[Override]
    public function getHeading(): string|Htmlable
    {
        return '';
    }

    protected static bool $shouldRegisterNavigation = false;

    #[Locked]
    public int $order = 0;

    /** Stripe's one-time secret for this order's card form. Set only for the buyer, by preparePayment(). */
    #[Locked]
    public ?string $clientSecret = null;

    /** True once Stripe says the payment went through or is processing, before our webhook has moved the order on. */
    #[Locked]
    public bool $paymentReceived = false;

    public static function getRoutePath(Panel $panel): string
    {
        return '/orders/{orderId}';
    }

    public function mount(int $orderId): void
    {
        $this->order = $orderId;
        abort_if($this->detail() === null, 404);
    }

    /**
     * Opens the card form: only the person who placed the order, only while it waits for payment.
     * The amount is the order's card total on the server; nothing from the browser is used.
     */
    public function preparePayment(): void
    {
        $detail = $this->detail();
        $me = self::me();

        if ($detail === null || $me === null || $detail->state !== OrderState::AwaitingPayment || $detail->buyer_membership_id !== $me->getKey()) {
            return;
        }

        try {
            $this->clientSecret = app(PaymentIntentService::class)->forOrder($detail->order_id)->clientSecret;
            $this->dispatch('card-form-ready', secret: $this->clientSecret);
        } catch (ActingRefused $refused) {
            Notification::make()->warning()->title('Card payments are turned off while you act for this person')->body($refused->getMessage())->send();
        } catch (PaymentAlreadyMade) {
            $this->paymentReceived = true;
        } catch (Throwable $failure) {
            Log::warning('Card form could not be opened.', ['order_id' => $detail->order_id, 'error' => $failure->getMessage()]);
            Notification::make()->danger()->title('Card payment isn’t available right now')->body('Nothing was charged. Please try again in a moment.')->send();
        }
    }

    #[Override]
    public function content(Schema $schema): Schema
    {
        $detail = $this->detail() ?? abort(404);
        $address = OrderAddress::query()->where('order_id', $detail->order_id)->where('type', 'shipping')->first();

        return $schema->components([View::make('filament.shop.confirmation')->viewData([
            'summary' => app(OrderSummary::class)->for($detail->order_id),
            'progress' => app(OrderProgress::class)->for($detail, $address?->company_name),
            'state' => $detail->state,
            'address' => $address === null ? null : ($this->hidesHome($detail, $address) ? DeliveryChoice::maskedLabel((string) $address->city) : trim("{$address->first_name}, {$address->line_one}".($address->line_two ? ", {$address->line_two}" : '').", {$address->city} {$address->state} {$address->postcode}", ', ')),
            'place' => $address?->company_name,
            'fields' => $detail->fieldsShownOn(FieldShowsOn::OrderForm),
            'isBuyer' => $detail->buyer_membership_id === self::me()?->getKey(),
            'canPay' => $detail->state === OrderState::AwaitingPayment && $detail->buyer_membership_id === self::me()?->getKey()
                && app(Integrations::class)->has('stripe.publishable_key'),
            'clientSecret' => $detail->state === OrderState::AwaitingPayment ? $this->clientSecret : null,
            'paymentReceived' => $this->paymentReceived,
            'publishableKey' => (string) app(Integrations::class)->get('stripe.publishable_key'),
            'returnUrl' => self::getUrl(['orderId' => $detail->order_id]),
            'ordersUrl' => MyOrders::getUrl(),
            'placed' => $detail->created_at?->timezone('Australia/Sydney')->format('d/m/Y \a\t g:i a'),
            'comments' => $this->commentViewData(),
            'canReturn' => self::me() !== null && app(ReturnRequests::class)->mayRequest(self::me(), $detail),
            'returnsUrl' => Returns::getUrl(),
            'meter' => $detail->wearer_membership_id === self::me()?->getKey() ? app(AllowanceMeter::class)->for(self::me()) : null,
            'brandName' => ContractBrand::for(app(ContractContext::class)->contract())->name,
        ])]);
    }

    /** True when the order went to the wearer's home and the signed-in person may not see that address. */
    private function hidesHome(OrderDetail $detail, OrderAddress $address): bool
    {
        $me = self::me();

        if ($me === null || $detail->wearer === null || $detail->wearer->is($me)) {
            return false;
        }

        $home = $address->company_name === (string) $detail->wearer->user?->name
            || PersonAddress::query()->where('membership_id', $detail->wearer->getKey())->where('line_one', $address->line_one)->where('postcode', $address->postcode)->exists();

        return $home && ! app(PersonAddresses::class)->maySee($detail->wearer, $me);
    }

    protected function commentOrder(): OrderDetail
    {
        return $this->detail() ?? abort(404);
    }

    protected function commentViewer(): Staff|Membership
    {
        return self::me() ?? abort(403);
    }

    /** The order, if the signed-in person placed it, it is for them, or they are an admin who may see their team's orders. */
    private function detail(): ?OrderDetail
    {
        $me = self::me();

        if ($me === null) {
            return null;
        }

        $order = OrderDetail::query()->with(['buyer.user', 'wearer.user'])->where('order_id', $this->order)->first();

        return $order !== null && app(OrderComments::class)->mayOpen($me, $order) ? $order : null;
    }
}
