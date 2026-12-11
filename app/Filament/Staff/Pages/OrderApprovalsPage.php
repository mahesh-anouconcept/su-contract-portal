<?php

namespace App\Filament\Staff\Pages;

use App\Allowances\StaffActor;
use App\Auth\StaffContracts;
use App\Filament\Staff\StaffOrderActions;
use App\Models\OrderApproval;
use App\Models\OrderDetail;
use App\Orders\OrderApprovals;
use App\Orders\OrderSummary;
use App\Reports\StaffInboxReader;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Override;
use UnitEnum;

/**
 * Orders that wait for a decision, across every contract the signed-in staff member may see (one list,
 * with a contract column and filter). "Waiting for us" are the Southern Uniforms steps staff with
 * `Approve:Order` decide; "Waiting for client approvers" are the client's own steps, shown so staff can see
 * what is stuck and chase it, and never decided here. Each order is decided inside its own contract
 * (StaffOrderActions), and OrderApprovals checks the person again under a lock. A rejection needs a reason.
 */
class OrderApprovalsPage extends Page implements HasTable
{
    use HasInboxTabs;
    use InteractsWithTable;
    use RunsInRecordContract;
    use StaffAllowanceActor;

    protected static ?string $slug = 'order-approvals';

    protected static ?string $title = 'Order approvals';

    protected static ?string $navigationLabel = 'Approvals';

    protected static string|UnitEnum|null $navigationGroup = 'Work';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-clipboard-document-check';

    protected static ?int $navigationSort = 2;

    public static function canAccess(): bool
    {
        return StaffActor::allows(Filament::auth()->user(), OrderApprovals::APPROVE_PERMISSION);
    }

    #[Override]
    public function content(Schema $schema): Schema
    {
        return $schema->components([$this->inboxTabsView(), EmbeddedTable::make()]);
    }

    /** @return array<string, string> */
    protected function inboxTabs(): array
    {
        return StaffInboxReader::APPROVAL_TABS;
    }

    protected function inboxTabCount(string $tab): ?int
    {
        return app(StaffInboxReader::class)->approvals($tab, $this->chosenContract())->count();
    }

    /** @return array<string, array{label: string, url: string}> */
    protected function inboxLinkTabs(): array
    {
        return AllowanceRequestsPage::canAccess() ? ['allowances' => ['label' => 'Allowance requests', 'url' => AllowanceRequestsPage::getUrl()]] : [];
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => app(StaffInboxReader::class)->approvals($this->currentTab()))
            ->persistFiltersInSession()
            ->persistSortInSession()
            ->defaultSort('order_details.order_id')
            ->paginated([20])
            ->defaultPaginationPageOption(20)
            ->columns([
                TextColumn::make('contract.name')->label('Contract'),
                TextColumn::make('order_id')->label('Order')->prefix('#')->sortable(),
                TextColumn::make('buyer.user.name')->label('Placed by'),
                TextColumn::make('wearer.user.name')->label('For'),
                TextColumn::make('employer_total_cents')->label('Employer pays')->formatStateUsing(fn (int $state): string => OrderSummary::dollars($state)),
                TextColumn::make('card_total_cents')->label('Paid by card')->formatStateUsing(fn (int $state): string => OrderSummary::dollars($state)),
                TextColumn::make('waiting_for')->label('Waiting for')
                    ->state(fn (OrderDetail $record): string => $record->getAttribute('pending_kind') === OrderApproval::SU ? 'Southern Uniforms' : 'Client approver'),
                TextColumn::make('pending_expires_at')->label('Decide by')->dateTime('j M Y g:ia', 'Australia/Sydney'),
            ])
            ->filters([
                SelectFilter::make('contract')->label('Contract')
                    ->options(fn (): array => StaffContracts::query()->orderBy('name')->pluck('name', 'id')->all())
                    ->query(fn (Builder $query, array $data): Builder => is_numeric($data['value'] ?? null) ? $query->where('order_details.contract_id', (int) $data['value']) : $query),
            ])
            ->emptyStateHeading('Nothing to approve')
            ->toolbarActions($this->currentTab() === 'us' ? [
                StaffOrderActions::bulkApprove(fn () => self::actor()),
                StaffOrderActions::bulkReject(fn () => self::actor()),
            ] : [])
            ->recordActions([
                StaffOrderActions::view(),
                ...($this->currentTab() === 'us' ? [StaffOrderActions::approve(fn () => self::actor()), StaffOrderActions::reject(fn () => self::actor())] : []),
            ]);
    }
}
