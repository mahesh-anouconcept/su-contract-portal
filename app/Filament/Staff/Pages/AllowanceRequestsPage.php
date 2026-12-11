<?php

namespace App\Filament\Staff\Pages;

use App\Allowances\AllowanceRequests;
use App\Allowances\StaffActor;
use App\Filament\Outcome;
use App\Models\AllowanceAdjustmentRequest;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Textarea;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Override;
use UnitEnum;

/**
 * Client admins' allowance requests in a contract. Staff with `Adjust:Allowance` approve one
 * (posting the adjustment) or decline it with a reason. A request naming an order item is also
 * the client's approval to cover it ("Cover a paid item" on the people page).
 */
class AllowanceRequestsPage extends Page implements HasTable
{
    use InStaffContract;
    use InteractsWithTable;
    use StaffAllowanceActor;

    protected static ?string $slug = 'allowances/requests';

    protected static ?string $title = 'Allowance requests';

    protected static ?string $navigationLabel = 'Allowance requests';

    protected static string|UnitEnum|null $navigationGroup = 'Work';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-inbox';

    protected static ?int $navigationSort = 7;

    public static function canAccess(): bool
    {
        return StaffActor::allows(Filament::auth()->user(), StaffActor::ADJUST);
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
            ->query(fn () => AllowanceAdjustmentRequest::query()->with(['membership.user', 'requestedBy.user', 'group']))
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('created_at')->label('Asked')->date('j M Y'),
                TextColumn::make('membership.user.name')->label('For'),
                TextColumn::make('group.name')->label('Item'),
                TextColumn::make('quantity')->label('Change')->formatStateUsing(fn (int $state): string => $state > 0 ? "+{$state}" : (string) $state),
                TextColumn::make('reason')->label('Reason')->wrap(),
                TextColumn::make('order_line_id')->label('Cover order item')->placeholder('—'),
                TextColumn::make('requestedBy.user.name')->label('Asked by'),
                TextColumn::make('status')->label('Status')->badge()
                    ->color(fn (string $state): string => match ($state) {
                        AllowanceAdjustmentRequest::APPROVED => 'success',
                        AllowanceAdjustmentRequest::DECLINED => 'gray',
                        default => 'warning',
                    }),
            ])
            ->emptyStateHeading('No requests')
            ->recordActions([$this->decideAction(true), $this->decideAction(false)]);
    }

    private function decideAction(bool $approve): Action
    {
        return Action::make($approve ? 'approve' : 'decline')
            ->label($approve ? 'Approve' : 'Decline')
            ->icon($approve ? 'heroicon-m-check' : 'heroicon-m-x-mark')
            ->color($approve ? 'success' : 'danger')
            ->visible(fn (AllowanceAdjustmentRequest $record): bool => $record->status === AllowanceAdjustmentRequest::PENDING)
            ->modalHeading($approve ? 'Approve and adjust the allowance?' : 'Decline the request?')
            ->schema([Textarea::make('note')->label($approve ? 'Note (optional)' : 'Why')->required(! $approve)->maxLength(500)])
            ->action(fn (AllowanceAdjustmentRequest $record, array $data) => Outcome::run(
                fn () => $approve
                    ? app(AllowanceRequests::class)->approve($record, self::actor(), $data['note'] ?? null)
                    : app(AllowanceRequests::class)->decline($record, self::actor(), (string) ($data['note'] ?? '')),
                $approve ? 'Approved' : 'Declined',
            ));
    }
}
