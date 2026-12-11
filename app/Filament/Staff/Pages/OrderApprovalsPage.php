<?php

namespace App\Filament\Staff\Pages;

use App\Allowances\StaffActor;
use App\Enums\OrderState;
use App\Filament\OrderScreens;
use App\Models\OrderApproval;
use App\Models\OrderDetail;
use App\Orders\OrderApprovals;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Override;
use UnitEnum;

/**
 * Orders waiting for Southern Uniforms approval in one contract. Staff with `Approve:Order`
 * approve or reject; OrderApprovals checks the person again under a lock. A client step is
 * never decided here.
 */
class OrderApprovalsPage extends Page implements HasTable
{
    use InStaffContract;
    use InteractsWithTable;
    use StaffAllowanceActor;

    protected static ?string $slug = 'order-approvals';

    protected static ?string $title = 'Order approvals';

    protected static ?string $navigationLabel = 'Approvals';

    protected static string|UnitEnum|null $navigationGroup = 'Orders';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-clipboard-document-check';

    protected static ?int $navigationSort = 1;

    public static function canAccess(): bool
    {
        return StaffActor::allows(Filament::auth()->user(), OrderApprovals::APPROVE_PERMISSION);
    }

    #[Override]
    public function content(Schema $schema): Schema
    {
        return $schema->components($this->contractId === null ? $this->noContractContent() : [EmbeddedTable::make()]);
    }

    /** @return list<Action> */
    protected function getHeaderActions(): array
    {
        return [$this->chooseContractAction()];
    }

    public function table(Table $table): Table
    {
        return $table
            // With no contract chosen the table is never shown; the bare query keeps Filament's setup from
            // touching contract-scoped relations (which need a contract context) and never runs.
            ->query(fn () => $this->contractId === null
                ? OrderDetail::query()
                : OrderDetail::query()->with(['buyer.user', 'wearer.user'])
                    ->where('state', OrderState::AwaitingApproval)
                    ->whereHas('approvals', fn ($steps) => $steps->where('kind', OrderApproval::SU)->where('decision', OrderApproval::PENDING)))
            ->defaultSort('id')
            ->columns(OrderScreens::columns())
            ->emptyStateHeading('Nothing to approve')
            ->recordActions([
                OrderScreens::viewAction(),
                OrderScreens::approveAction(fn () => self::actor()),
                OrderScreens::rejectAction(fn () => self::actor()),
            ]);
    }
}
