<?php

namespace App\Filament\Client\Pages;

use App\Auth\ClientAccess;
use App\Branding\ContractBrand;
use App\ContractEngine\ContractRulesRefused;
use App\ContractEngine\ContractVersions;
use App\ContractEngine\DeliveryRules;
use App\ContractEngine\Guided\SetupChoices;
use App\Enums\CheckoutFieldType;
use App\Enums\DeliveryDestination;
use App\Enums\Payer;
use App\Filament\Client\Pages\Concerns\ChecksShopAccess;
use App\Filament\Outcome;
use App\Lunar\Cart\CartRefused;
use App\Lunar\Cart\ContractCart;
use App\Lunar\Models\Cart;
use App\Lunar\Models\CartLine;
use App\Models\Membership;
use App\Orders\Checkout;
use App\Orders\CheckoutPreview;
use App\Orders\OrderRefused;
use App\Orders\OrderSummary;
use App\Orders\WhoMayOrder;
use App\Support\ContractContext;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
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

    /** The fingerprint of the preview this page last showed. "Place order" sends it back; Checkout refuses if prices or payers changed since. */
    #[Locked]
    public string $shownFingerprint = '';

    /**
     * The fingerprint of the preview content() last built. Not a public property: building the schema also
     * happens while a request's updates are applied (a field typed in), before "Place order" runs, and that
     * must not move shownFingerprint. dehydrate() copies it once the request is done.
     */
    protected ?string $builtFingerprint = null;

    public ?int $wearerId = null;

    public string $delivery = '';

    /** @var array<string, mixed> */
    public array $fields = [];

    /** Runs after the action and the render of every request: only now does what was built count as shown to the buyer. */
    public function dehydrate(): void
    {
        if ($this->builtFingerprint !== null) {
            $this->shownFingerprint = $this->builtFingerprint;
        }
    }

    public function mount(): void
    {
        $this->checkoutKey = (string) Str::uuid();
        // The first choice they may use: under "others only", or without the own-order permission, a person.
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
        $allowed = app(WhoMayOrder::class)->kindsOpenTo($me, app(ContractVersions::class)->live());
        $people = [];

        if ($allowed['own']) {
            $people[] = ['id' => $me->getKey(), 'name' => 'Me ('.$me->user?->name.')'];
        }

        if ($allowed['others']) {
            foreach ($access->visibleTo($me) as $person) {
                $people[] = ['id' => $person->getKey(), 'name' => (string) $person->user?->name];
            }
        }

        return $people;
    }

    /** The page draws its own heading (Figma 33:374). */
    #[Override]
    public function getHeading(): string|Htmlable
    {
        return '';
    }

    public function getBreadcrumbs(): array
    {
        return [];
    }

    /** This person's cart, or none when the cart refuses them (the page then shows the refusal, not an error). */
    private function ownCart(): ?Cart
    {
        try {
            return app(ContractCart::class)->view();
        } catch (AuthorizationException) {
            return null;
        }
    }

    /** The bin on a line of the review. The line must be in this person's own cart (ContractCart checks it). */
    public function removeLine(int $lineId): void
    {
        try {
            Outcome::run(fn () => app(ContractCart::class)->remove($lineId), 'Removed from your cart');
        } catch (ModelNotFoundException) {
            // Already gone (another tab, or a double click): the page shows the current cart.
        }
    }

    public function updatedWearerId(): void
    {
        $this->delivery = '';
    }

    public function placeOrder(): void
    {
        $this->resetErrorBag();

        try {
            $order = app(Checkout::class)->place((int) $this->wearerId, $this->delivery, $this->fields, $this->checkoutKey, $this->shownFingerprint);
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
        $this->builtFingerprint = $preview?->fingerprint() ?? '';

        if ($choices !== [] && ! in_array($this->delivery, array_map(fn ($choice): string => $choice->key, $choices), true)) {
            $this->delivery = $choices[0]->needsAddress ? '' : $choices[0]->key;
        }

        $cartLines = collect($this->ownCart()?->lines->all() ?? [])->filter(fn ($line): bool => $line instanceof CartLine)->keyBy(fn (CartLine $line): int => (int) $line->purchasable_id);
        $lines = $preview->lines ?? [];
        $cents = fn (callable $keep): int => (int) array_sum(array_map(fn ($line): int => $keep($line) ? $line->lineTotalCents() : 0, $lines));
        $destinations = array_map(fn ($choice): DeliveryDestination => $choice->destination, $choices);

        return $schema->components([View::make('filament.shop.checkout')->viewData([
            'brandName' => ContractBrand::for(app(ContractContext::class)->contract())->name,
            'split' => [
                'allowance' => $cents(fn ($line): bool => $line->payer === Payer::Employer && $line->allowanceGroupId !== null),
                'company' => $cents(fn ($line): bool => $line->payer === Payer::Employer && $line->allowanceGroupId === null),
                'card' => $cents(fn ($line): bool => $line->payer !== Payer::Employer),
            ],
            'deliversTo' => $destinations !== [] && collect($destinations)->every(fn ($destination): bool => $destination === DeliveryDestination::Branch) ? 'Orders go to '.mb_strtolower(SetupChoices::DELIVERY['branch']).'.' : 'Your contract sets where this order is delivered.',
            'homeOffered' => in_array(DeliveryDestination::Person, $destinations, true),
            'people' => $people,
            'preview' => $preview,
            'problem' => $problem,
            'cartUrl' => CartPage::getUrl(),
            'lines' => collect($lines)->groupBy(fn ($line): string => $line->variantId === null ? 'p'.$line->productId : 'v'.$line->variantId)->map(function ($group) use ($cartLines): array {
                $first = $group->first();
                $part = fn (callable $keep): int => (int) $group->filter($keep)->sum(fn ($line): int => $line->lineTotalCents());

                return [
                    'name' => $first->label,
                    'quantity' => (int) $group->sum('quantity'),
                    'total' => OrderSummary::dollars((int) $group->sum(fn ($line): int => $line->lineTotalCents())),
                    'allowance' => $part(fn ($line): bool => $line->payer === Payer::Employer && $line->allowanceGroupId !== null),
                    'company' => $part(fn ($line): bool => $line->payer === Payer::Employer && $line->allowanceGroupId === null),
                    'card' => $part(fn ($line): bool => $line->payer !== Payer::Employer),
                    'cartLine' => $first->variantId === null ? null : $cartLines->get($first->variantId)?->id,
                ];
            })->values()->all(),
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
