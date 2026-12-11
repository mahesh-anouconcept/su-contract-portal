<?php

namespace App\Filament\Client\Pages;

use App\Auth\ClientAccess;
use App\Models\OrderReturn;
use App\Returns\ReturnSlipData;
use App\Returns\ReturnViews;
use Filament\Pages\Page;
use Livewire\Attributes\Locked;

/**
 * The printable returns slip of one return (`?return=`). The return is found again through
 * ReturnViews on every request, inside the person's contract, so a return the person cannot see is a 404.
 */
class ReturnSlip extends Page
{
    protected static ?string $slug = 'returns/slip';

    protected static ?string $title = 'Returns slip';

    protected static bool $shouldRegisterNavigation = false;

    protected string $view = 'filament.client.pages.return-slip';

    #[Locked]
    public ?int $returnId = null;

    public static function canAccess(): bool
    {
        return (bool) app(ClientAccess::class)->current()?->isActive();
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);

        $this->returnId = request()->integer('return') ?: null;
        $this->record();
    }

    public function hydrate(): void
    {
        abort_unless(static::canAccess(), 403);
        $this->record();
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        return ['slip' => app(ReturnSlipData::class)->for($this->record())];
    }

    private function record(): OrderReturn
    {
        $return = $this->returnId === null ? null : app(ReturnViews::class)->find(app(ClientAccess::class)->current(), $this->returnId);
        abort_if($return === null, 404);
        $return->load('lines');

        return $return;
    }
}
