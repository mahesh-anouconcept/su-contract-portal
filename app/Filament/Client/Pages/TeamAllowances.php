<?php

namespace App\Filament\Client\Pages;

use App\Allowances\AllowanceRequests;
use App\Allowances\Allowances;
use App\Auth\ClientAccess;
use App\Auth\ClientPermissions;
use App\Filament\Outcome;
use App\Models\AllowanceAccount;
use App\Models\AllowanceGroup;
use App\Models\Membership;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;
use Override;

/**
 * A client admin's view of their team's allowances: the people below them in their own part of
 * the organisation (see down, never sideways), each group's balance, and "Request adjustment",
 * which Southern Uniforms staff approve. Client admins never change a balance themselves.
 */
class TeamAllowances extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $slug = 'team-allowances';

    protected static ?string $title = 'Team allowances';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-gift-top';

    protected static ?int $navigationSort = 15;

    protected ?string $subheading = 'What each person in your team has left. Ask us for a change with “Request adjustment”.';

    public static function canAccess(): bool
    {
        return self::actorCan(ClientPermissions::VIEW_ALLOWANCES);
    }

    #[Override]
    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn () => Membership::query()->with(['user', 'account'])->whereIn('contract_user.id', self::visibleIds()))
            ->defaultSort('id')
            ->columns([
                TextColumn::make('user.name')->label('Name')->searchable(),
                TextColumn::make('account.name')->label('Branch'),
                TextColumn::make('allowance')
                    ->label('Left this period')
                    ->state(fn (Membership $record): array => $this->summary($record))
                    ->badge()
                    ->color('gray'),
            ])
            ->emptyStateHeading('Nobody here yet')
            ->recordActions([$this->requestAction()]);
    }

    private function requestAction(): Action
    {
        return Action::make('requestAdjustment')
            ->label('Request adjustment')
            ->icon('heroicon-m-plus-circle')
            ->visible(fn (Membership $record): bool => self::actorCan(ClientPermissions::REQUEST_ALLOWANCES) && in_array($record->getKey(), self::visibleIds(), true))
            ->modalHeading(fn (Membership $record): string => "Request an allowance change for {$record->user->name}")
            ->modalDescription('Southern Uniforms reviews every request. The balance changes only once they approve it.')
            ->modalSubmitActionLabel('Send request')
            ->modalWidth(Width::Large)
            ->schema([
                Select::make('group_id')->label('Item')->required()
                    ->options(fn (): array => AllowanceGroup::query()->where('unit', AllowanceGroup::ITEMS)->orderBy('name')->pluck('name', 'id')->all())
                    ->in(fn (): array => AllowanceGroup::query()->where('unit', AllowanceGroup::ITEMS)->pluck('id')->all()),
                TextInput::make('quantity')->label('Change by')->helperText('For example 2 for two more, or -1 for one fewer.')
                    ->required()->integer()->minValue(-999)->maxValue(999)->notIn([0]),
                Textarea::make('reason')->label('Reason')->required()->minLength(3)->maxLength(500),
                TextInput::make('order_line_id')->label('Apply to a paid order item (optional)')
                    ->helperText('The item number from their order, if they paid for something this extra allowance should cover.')
                    ->integer()->minValue(1),
            ])
            ->action(fn (Membership $record, array $data) => Outcome::run(
                fn () => app(AllowanceRequests::class)->request(
                    $record,
                    (int) $data['group_id'],
                    (int) $data['quantity'],
                    (string) $data['reason'],
                    filled($data['order_line_id'] ?? null) ? (int) $data['order_line_id'] : null,
                    app(ClientAccess::class)->current() ?? throw new AuthorizationException,
                ),
                'Request sent to Southern Uniforms',
            ));
    }

    /** @var array<int, list<string>>|null "Tops: 2" per group, per person, worked out once per request */
    private ?array $summaries = null;

    /** @return list<string> */
    private function summary(Membership $person): array
    {
        if ($this->summaries === null) {
            $accounts = AllowanceAccount::query()->with('group')->whereIn('membership_id', self::visibleIds())->orderBy('allowance_group_id')->get();
            $balances = app(Allowances::class)->balances($accounts->modelKeys());
            $this->summaries = [];

            foreach ($accounts as $account) {
                $this->summaries[$account->membership_id][] = $account->group->name.': '.$account->group->show($balances[$account->getKey()]->available);
            }
        }

        return $this->summaries[$person->getKey()] ?? [];
    }

    /** @return list<int> */
    private static function visibleIds(): array
    {
        $actor = app(ClientAccess::class)->current();

        return $actor === null || ! self::actorCan(ClientPermissions::VIEW_ALLOWANCES) ? [] : app(ClientAccess::class)->visibleTo($actor)->pluck('id')->all();
    }

    private static function actorCan(string $permission): bool
    {
        $actor = app(ClientAccess::class)->current();

        return $actor !== null && app(ClientAccess::class)->can($actor, $permission);
    }
}
