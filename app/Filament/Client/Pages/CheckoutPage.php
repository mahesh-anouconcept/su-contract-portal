<?php

namespace App\Filament\Client\Pages;

use App\Auth\ClientAccess;
use App\Auth\ClientPermissions;
use App\ContractEngine\ContractRulesRefused;
use App\ContractEngine\ContractVersions;
use App\ContractEngine\DeliveryRules;
use App\Enums\CheckoutFieldType;
use App\Filament\Client\Pages\Concerns\ChecksShopAccess;
use App\Filament\Outcome;
use App\Lunar\Cart\CartRefused;
use App\Models\Membership;
use App\Orders\Checkout;
use App\Orders\CheckoutPreview;
use App\Orders\OrderRefused;
use App\Orders\OrderSummary;
use App\Orders\WhoMayOrder;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Override;

/**
 * Checkout, one page in order: who it is for, where it goes, the contract's own fields, then the
 * review (who pays what, the approval note) and "Place order". The page only shows what
 * App\Orders\Checkout works out. "Place order" sends the wearer, a delivery key, the field values
 * and the page's one-time checkout key, and nothing else: Checkout re-prices, re-splits and
 * re-checks everything, and a double click places one order (same key). Refusals are shown in
 * plain words and nothing is saved.
 */
class CheckoutPage extends Page
{
    use ChecksShopAccess;

    protected static ?string $slug = 'checkout';

    protected static ?string $title = 'Checkout';

    protected static bool $shouldRegisterNavigation = false;

    /** One per page load: a second submit with the same key returns the first order. */
    #[Locked]
    public string $checkoutKey = '';

    public ?int $wearerId = null;

    public string $delivery = '';

    /** @var array<string, mixed> */
    public array $fields = [];

    public function mount(): void
    {
        $this->checkoutKey = (string) Str::uuid();
        // Under "others only" the first person they may order for, not themselves.
        $this->wearerId = ($this->people()[0]['id'] ?? null) ?? self::me()?->getKey();
    }

    /**
     * Only the people the contract's who-can-order block lets this person order for. Offered here for
     * convenience: Checkout checks the same rule again on the server.
     *
     * @return list<array{id: int, name: string}>
     */
    private function people(): array
    {
        $me = self::me();

        if ($me === null) {
            return [];
        }

        $access = app(ClientAccess::class);
        $allowed = app(WhoMayOrder::class)->kindsAllowedBy(app(ContractVersions::class)->live());
        $people = [];

        if ($allowed['own']) {
            $people[] = ['id' => $me->getKey(), 'name' => 'Me ('.$me->user?->name.')'];
        }

        if ($allowed['others'] && $access->can($me, ClientPermissions::ORDER_FOR_OTHERS)) {
            foreach ($access->visibleTo($me) as $person) {
                $people[] = ['id' => $person->getKey(), 'name' => (string) $person->user?->name];
            }
        }

        return $people;
    }

    public function getBreadcrumbs(): array
    {
        return [CartPage::getUrl() => 'My cart'];
    }

    public function updatedWearerId(): void
    {
        $this->delivery = '';
    }

    public function placeOrder(): void
    {
        $this->resetErrorBag();

        try {
            $order = app(Checkout::class)->place((int) $this->wearerId, $this->delivery, $this->fields, $this->checkoutKey);
        } catch (ValidationException $invalid) {
            $this->setErrorBag($invalid->validator->errors());
            Notification::make()->warning()->title('Check the details below')->send();

            return;
        } catch (CartRefused|OrderRefused|ContractRulesRefused|AuthorizationException $refused) {
            Notification::make()->danger()->title('Your order was not placed')->body($refused->getMessage())->persistent()->send();

            return;
        }

        $this->redirect(OrderConfirmationPage::getUrl(['orderId' => $order->order_id]));
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('addAddress')
                ->label('Add a delivery address')
                ->icon('heroicon-m-plus')
                ->color('gray')
                ->visible(fn (): bool => $this->preview()['preview']?->needsAddress() === true)
                ->modalWidth(Width::Large)
                ->schema(MyDetails::formSchema(withDefault: false))
                ->action(function (array $data): void {
                    $wearer = Membership::query()->find((int) $this->wearerId);

                    if ($wearer === null) {
                        return;
                    }

                    Outcome::run(function () use ($wearer, $data): void {
                        $this->delivery = app(DeliveryRules::class)->saveAddress($wearer, $data)->key;
                    }, 'Address saved');
                }),
        ];
    }

    #[Override]
    public function content(Schema $schema): Schema
    {
        $people = $this->people();

        ['preview' => $preview, 'problem' => $problem] = $this->preview();
        $choices = $preview->choices ?? [];

        if ($choices !== [] && ! in_array($this->delivery, array_map(fn ($choice): string => $choice->key, $choices), true)) {
            $this->delivery = $choices[0]->needsAddress ? '' : $choices[0]->key;
        }

        return $schema->components([View::make('filament.shop.checkout')->viewData([
            'people' => $people,
            'preview' => $preview,
            'problem' => $problem,
            'cartUrl' => CartPage::getUrl(),
            'lines' => array_map(fn ($line): array => [
                'name' => $line->label, 'quantity' => $line->quantity, 'covered' => $line->payer->value === 'employer',
                'total' => OrderSummary::dollars($line->lineTotalCents()),
            ], $preview->lines ?? []),
            'totals' => $preview === null ? null : [
                'employer' => OrderSummary::dollars($preview->totals['employer_cents']),
                'card' => OrderSummary::dollars($preview->totals['card_cents']),
                'gst' => OrderSummary::dollars($preview->totals['gst_cents']),
                'all' => OrderSummary::dollars($preview->totals['employer_cents'] + $preview->totals['card_cents']),
            ],
            'types' => CheckoutFieldType::class,
        ])]);
    }

    /** @return array{preview: CheckoutPreview|null, problem: string|null} */
    private function preview(): array
    {
        $wearer = $this->wearerId === null ? null : Membership::query()->find($this->wearerId);

        if ($wearer === null) {
            return ['preview' => null, 'problem' => 'Choose who the order is for.'];
        }

        try {
            return ['preview' => app(Checkout::class)->preview($wearer), 'problem' => null];
        } catch (CartRefused|OrderRefused|ContractRulesRefused|AuthorizationException $refused) {
            return ['preview' => null, 'problem' => $refused->getMessage()];
        }
    }
}
