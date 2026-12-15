<?php

namespace App\Filament\Staff\Pages;

use App\Allowances\StaffActor;
use App\Filament\Staff\Pages\Concerns\LivesInContract;
use App\Models\OrderDetail;
use App\Orders\PackingSlipData;
use App\Orders\PackingSlipPdf;
use App\Orders\StaffOrderReader;
use App\Support\ContractContext;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Illuminate\Database\Eloquent\Model;
use Livewire\Attributes\Locked;

/**
 * The printable packing slip of one order (`?order=`), for staff who may see the order's contract.
 * The order is found through the staff reader on every request, so another contract's order is a 404.
 * The page prints from the browser, and "Download PDF" draws the same slip with PackingSlipPdf.
 * Neither shows a price. With a batch it prints one slip per order of that bulk order (found the same
 * way, so another contract's batch is a 404); the PDF download is for a single order only.
 */
class OrderPackingSlip extends Page
{
    use LivesInContract;

    /** The route name of the bulk order's slip, which opens this same page. */
    public const BATCH_ROUTE = 'filament.lunar.pages.order-packing-slip-batch';

    protected static function pathInContract(): string
    {
        return 'orders/{orderId}/packing-slip';
    }

    /**
     * @param  array<string, mixed>  $parameters  `orderId` or `batchId`, and `contract` when it is not the open address's
     */
    public static function getUrl(array $parameters = [], bool $isAbsolute = true, ?string $panel = null, ?Model $tenant = null, bool $shouldGuessMissingParameters = false, ?string $configuration = null): string
    {
        if (! array_key_exists('batchId', $parameters)) {
            $parameters['contract'] ??= self::openContractSlug();

            return parent::getUrl($parameters, $isAbsolute, $panel, $tenant, $shouldGuessMissingParameters, $configuration);
        }

        return route(self::BATCH_ROUTE, $parameters + ['contract' => self::openContractSlug()], $isAbsolute);
    }

    protected static ?string $title = 'Packing slip';

    protected static bool $shouldRegisterNavigation = false;

    protected string $view = 'filament.staff.pages.order-packing-slip';

    #[Locked]
    public ?int $orderId = null;

    #[Locked]
    public ?int $batchId = null;

    public static function canAccess(): bool
    {
        return StaffActor::allows(Filament::auth()->user(), OrdersDesk::PERMISSION);
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);

        $this->orderId = $this->addressedId('orderId', 'order');
        $this->batchId = $this->orderId === null ? $this->addressedId('batchId', 'batch') : null;
        $this->slips();
        $this->settleAddress(app(ContractContext::class)->contract(), $this->orderId === null ? ['batchId' => $this->batchId] : ['orderId' => $this->orderId]);
    }

    public function hydrate(): void
    {
        abort_unless(static::canAccess(), 403);
        $this->slips();
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        return ['slips' => array_map(fn (OrderDetail $order): array => app(PackingSlipData::class)->for($order), $this->slips())];
    }

    /** @return list<Action> */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('pdf')->label('Download PDF')->icon('heroicon-m-arrow-down-tray')->color('gray')
                ->visible(fn (): bool => $this->orderId !== null)
                ->action(fn () => response()->streamDownload(
                    fn () => print (app(PackingSlipPdf::class)->render(app(PackingSlipData::class)->for($this->order()))),
                    'packing-slip-'.$this->orderId.'.pdf',
                    ['Content-Type' => 'application/pdf'],
                )),
        ];
    }

    /**
     * The order, or the orders of the bulk order, through the staff reader and inside their contract.
     *
     * @return list<OrderDetail>
     */
    private function slips(): array
    {
        if ($this->orderId === null && $this->batchId !== null) {
            $first = app(StaffOrderReader::class)->orders()->where('order_details.order_batch_id', $this->batchId)->first();
            abort_if($first === null, 404);
            app(ContractContext::class)->set($first->contract);

            return OrderDetail::query()->where('order_batch_id', $this->batchId)->orderBy('order_id')->get()->all();
        }

        return [$this->order()];
    }

    /** The order through the staff reader, inside its own contract. */
    private function order(): OrderDetail
    {
        $found = $this->orderId === null ? null : app(StaffOrderReader::class)->order($this->orderId);
        abort_if($found === null, 404);

        app(ContractContext::class)->set($found->contract);

        return OrderDetail::query()->where('order_id', $found->order_id)->firstOrFail();
    }
}
