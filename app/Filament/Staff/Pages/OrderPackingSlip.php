<?php

namespace App\Filament\Staff\Pages;

use App\Allowances\StaffActor;
use App\Models\OrderDetail;
use App\Orders\PackingSlipData;
use App\Orders\PackingSlipPdf;
use App\Orders\StaffOrderReader;
use App\Support\ContractContext;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Livewire\Attributes\Locked;

/**
 * The printable packing slip of one order (`?order=`), for staff who may see the order's contract.
 * The order is found through the staff reader on every request, so another contract's order is a 404.
 * The page prints from the browser, and "Download PDF" draws the same slip with PackingSlipPdf.
 * Neither shows a price.
 */
class OrderPackingSlip extends Page
{
    protected static ?string $slug = 'order-desk/packing-slip';

    protected static ?string $title = 'Packing slip';

    protected static bool $shouldRegisterNavigation = false;

    protected string $view = 'filament.staff.pages.order-packing-slip';

    #[Locked]
    public ?int $orderId = null;

    public static function canAccess(): bool
    {
        return StaffActor::allows(Filament::auth()->user(), OrdersDesk::PERMISSION);
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);

        $this->orderId = request()->integer('order') ?: null;
        $this->order();
    }

    public function hydrate(): void
    {
        abort_unless(static::canAccess(), 403);
        $this->order();
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        return ['slip' => app(PackingSlipData::class)->for($this->order())];
    }

    /** @return list<Action> */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('pdf')->label('Download PDF')->icon('heroicon-m-arrow-down-tray')->color('gray')
                ->action(fn () => response()->streamDownload(
                    fn () => print (app(PackingSlipPdf::class)->render(app(PackingSlipData::class)->for($this->order()))),
                    'packing-slip-'.$this->orderId.'.pdf',
                    ['Content-Type' => 'application/pdf'],
                )),
        ];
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
