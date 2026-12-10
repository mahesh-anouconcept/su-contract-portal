<?php

namespace App\Filament\Staff\Pages;

use App\Allowances\StaffActor;
use App\Models\Membership;
use App\Models\OrderDetail;
use App\Orders\OrderSummary;
use App\Orders\StaffOrderReader;
use App\Support\ContractContext;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Livewire\Attributes\Locked;
use UnitEnum;

/**
 * One person (`?membership=`), for staff who may see their contract. Found through the staff reader on
 * every request (a hidden person is a 404, and so is access taken away mid-session). Addresses and
 * allowances stay on their own pages (12D and 12A): this page links to them, for staff who may open them.
 */
class PersonRecord extends Page
{
    use ChecksDeskAccess;

    protected static ?string $slug = 'people-directory/person';

    protected static ?string $title = 'Person';

    protected static bool $shouldRegisterNavigation = false;

    protected static string|UnitEnum|null $navigationGroup = 'Orders';

    protected string $view = 'filament.staff.pages.person-record';

    #[Locked]
    public ?int $membershipId = null;

    public static function canAccess(): bool
    {
        return StaffActor::allows(Filament::auth()->user(), PeopleDirectory::PERMISSION);
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);

        $this->membershipId = request()->integer('membership') ?: null;
        $this->enterPerson();
    }

    /** Every Livewire request, before any action or render: find the record again and set its contract. */
    public function hydrate(): void
    {
        $this->enterPerson();
    }

    public function getTitle(): string
    {
        return (string) ($this->person()?->user->name ?? 'Person');
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $person = $this->person() ?? abort(404);

        return [
            'person' => $person,
            'orders' => OrderDetail::query()->where('wearer_membership_id', $person->id)->orderByDesc('order_id')->limit(20)->get(),
            'dollars' => fn (int $cents): string => OrderSummary::dollars($cents),
            'addressesUrl' => PeopleAddresses::canAccess() ? PeopleAddresses::getUrl(['contract' => $person->contract_id]) : null,
            'allowancesUrl' => PeopleAllowances::canAccess() ? PeopleAllowances::getUrl(['contract' => $person->contract_id]) : null,
            'orderUrl' => fn (int $orderId): ?string => OrdersDesk::canAccess() ? OrderDeskRecord::getUrl(['order' => $orderId]) : null,
        ];
    }

    private function person(): ?Membership
    {
        return $this->membershipId === null ? null : app(StaffOrderReader::class)->membership($this->membershipId);
    }

    /** Finds the person through the staff reader (every request) and works inside their contract. */
    private function enterPerson(): void
    {
        $person = $this->person();
        abort_if($person === null, 404);

        app(ContractContext::class)->set($person->contract);
    }
}
