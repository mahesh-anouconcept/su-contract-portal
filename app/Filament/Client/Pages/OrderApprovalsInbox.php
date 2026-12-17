<?php

namespace App\Filament\Client\Pages;

use App\Auth\ClientAccess;
use App\Auth\ClientPermissions;
use App\Enums\OrderState;
use App\Filament\OrderScreens;
use App\Models\OrderApproval;
use App\Models\OrderDetail;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Override;

/**
 * The client admin's approvals inbox: orders from people below them in their own part of the
 * organisation that wait for the client step (see down, never sideways; never their own order).
 * Approve and Reject re-check the person under a lock in OrderApprovals.
 */
class OrderApprovalsInbox extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $slug = 'approvals';

    protected static ?string $title = 'Approvals';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-clipboard-document-check';

    protected static ?int $navigationSort = 12;

    protected ?string $subheading = 'Orders from your team that need your approval.';

    public static function canAccess(): bool
    {
        $actor = app(ClientAccess::class)->current();

        // The client step is "the main admin approves": a manager with the permission who is not the main admin has no inbox.
        return $actor !== null && $actor->is_main_admin && app(ClientAccess::class)->can($actor, ClientPermissions::APPROVE_ORDERS);
    }

    #[Override]
    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
    }

    /** The number of orders waiting for this person, shown beside the menu item. */
    public static function getNavigationBadge(): ?string
    {
        $waiting = self::canAccess() ? self::waiting()->count() : 0;

        return $waiting > 0 ? (string) $waiting : null;
    }

    /** @return Builder<OrderDetail> */
    private static function waiting(): Builder
    {
        return OrderDetail::query()->with(['buyer.user', 'wearer.user'])
            ->where('state', OrderState::AwaitingApproval)
            ->whereIn('buyer_membership_id', self::visibleIds())
            ->where(fn (Builder $notMine) => $notMine->whereNull('wearer_membership_id')->orWhere('wearer_membership_id', '!=', app(ClientAccess::class)->current()?->getKey()))
            ->whereHas('approvals', fn ($steps) => $steps->where('kind', OrderApproval::CLIENT_ADMIN)->where('decision', OrderApproval::PENDING));
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn () => self::waiting())
            ->defaultSort('id')
            ->columns(OrderScreens::columns())
            ->emptyStateHeading('Nothing to approve')
            ->recordActions([
                OrderScreens::viewAction(),
                OrderScreens::approveAction(fn () => app(ClientAccess::class)->current()),
                OrderScreens::rejectAction(fn () => app(ClientAccess::class)->current()),
            ])
            ->toolbarActions([OrderScreens::bulkApproveAction(fn () => app(ClientAccess::class)->current())]);
    }

    /** @return list<int> the people whose orders this admin may approve (empty without the permission) */
    private static function visibleIds(): array
    {
        $actor = app(ClientAccess::class)->current();

        return $actor === null || ! self::canAccess() ? [] : app(ClientAccess::class)->visibleTo($actor)->pluck('id')->all();
    }
}
