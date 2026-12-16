<?php

namespace App\Filament\Staff\Pages;

use App\Allowances\Allowances;
use App\Allowances\StaffActor;
use App\Auth\StaffContracts;
use App\Enums\Payer;
use App\Filament\Outcome;
use App\Filament\Staff\Pages\Concerns\ShowsContractArea;
use App\Lunar\Models\OrderLine;
use App\Models\AllowanceAccount;
use App\Models\AllowanceAdjustmentRequest;
use App\Models\AllowanceEntry;
use App\Models\AllowanceGroup;
use App\Models\Contract;
use App\Models\Membership;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Override;
use UnitEnum;

/**
 * Each person's allowance in a contract, for Southern Uniforms staff with `Adjust:Allowance`:
 * balances, the ledger history, "Adjust" and "Cover a paid item". The people directory (11A)
 * will show the same panel per person. Every action goes through Allowances, which checks the
 * staff member again and locks the accounts.
 */
class PeopleAllowances extends Page implements HasTable
{
    use InStaffContract;
    use InteractsWithTable;
    use ShowsContractArea;
    use StaffAllowanceActor;

    protected static ?string $slug = 'allowances/people';

    protected static ?string $title = 'People’s allowances';

    protected static ?string $navigationLabel = 'Allowance people';

    protected static string|UnitEnum|null $navigationGroup = 'Manage';

    /** Reached from the contract hub. */
    protected static bool $shouldRegisterNavigation = false;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-users';

    protected static ?int $navigationSort = 13;

    /** @var array<int, list<string>>|null */
    private ?array $summaries = null;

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
            ->query(fn () => Membership::query()->with(['user', 'account']))
            ->defaultSort('id')
            ->columns([
                TextColumn::make('user.name')->label('Name')->searchable(),
                TextColumn::make('account.name')->label('Branch'),
                TextColumn::make('allowance')->label('Left / on order / used')->badge()->color('gray')
                    ->state(fn (Membership $record): array => $this->summary($record)),
            ])
            ->emptyStateHeading('Nobody in this contract yet')
            ->recordActions([$this->historyAction(), $this->adjustAction(), $this->coverAction()]);
    }

    private function historyAction(): Action
    {
        return Action::make('history')
            ->label('History')
            ->icon('heroicon-m-clock')
            ->color('gray')
            ->modalHeading(fn (Membership $record): string => "Allowance history for {$record->user->name}")
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Close')
            ->modalWidth(Width::FourExtraLarge)
            ->modalContent(fn (Membership $record) => view('filament.allowances.ledger', ['entries' => AllowanceEntry::query()
                ->whereIn('allowance_account_id', AllowanceAccount::query()->where('membership_id', $record->getKey())->select('id'))
                ->with('account.group')->orderByDesc('id')->limit(200)->get()]));
    }

    private function adjustAction(): Action
    {
        return Action::make('adjust')
            ->label('Adjust')
            ->icon('heroicon-m-plus-circle')
            ->modalHeading(fn (Membership $record): string => "Adjust {$record->user->name}’s allowance")
            ->modalWidth(Width::Large)
            ->schema([
                self::groupField(),
                TextInput::make('quantity')->label('Change by')->helperText('For example 2 for two more, or -1 for one fewer.')
                    ->required()->integer()->minValue(-999)->maxValue(999)->notIn([0]),
                Textarea::make('reason')->label('Reason')->required()->minLength(3)->maxLength(500),
                TextInput::make('requested_by')->label('Who asked')->helperText('The person at the client, or how they asked.')->required()->maxLength(120),
                DatePicker::make('until')->label('Ends on (optional)')->native(false)
                    ->helperText('For a temporary increase: what is left of it expires after this date.'),
            ])
            ->action(fn (Membership $record, array $data) => Outcome::run(fn () => app(Allowances::class)->adjust(
                $record,
                (int) $data['group_id'],
                (int) $data['quantity'],
                (string) $data['reason'],
                (string) $data['requested_by'],
                filled($data['until'] ?? null) ? CarbonImmutable::parse(substr((string) $data['until'], 0, 10), 'Australia/Sydney') : null,
                self::actor(),
            ), 'Allowance adjusted'));
    }

    private function coverAction(): Action
    {
        return Action::make('cover')
            ->label('Cover a paid item')
            ->icon('heroicon-m-arrow-uturn-left')
            ->modalHeading(fn (Membership $record): string => "Cover an item {$record->user->name} paid for")
            ->modalDescription('Uses allowance they have now. The covered units move to the employer, and the card is refunded for them.')
            ->modalSubmitActionLabel('Cover and refund')
            ->modalWidth(Width::Large)
            ->schema([
                Select::make('order_line_id')->label('Item the person paid for')->required()->searchable()
                    ->options(fn (Membership $record): array => OrderLine::query()->where('membership_id', $record->getKey())
                        ->where('payer', Payer::Employee->value)->where('line_type', 'product')->orderByDesc('id')->limit(100)->get()
                        ->mapWithKeys(fn (OrderLine $line): array => [$line->id => "Order #{$line->order_id}: {$line->description} × {$line->quantity}"])->all()),
                TextInput::make('units')->label('Units to cover')->required()->integer()->minValue(1)->maxValue(999),
                Select::make('request_id')->label('Client’s approved request (if any)')
                    ->options(fn (Membership $record): array => AllowanceAdjustmentRequest::query()->where('membership_id', $record->getKey())
                        ->where('status', AllowanceAdjustmentRequest::APPROVED)->whereNotNull('order_line_id')->orderByDesc('id')
                        ->get()->mapWithKeys(fn (AllowanceAdjustmentRequest $request): array => [$request->getKey() => "#{$request->getKey()}: item {$request->order_line_id}"])->all()),
                Textarea::make('approval')->label('Otherwise, who at the client approved it')->maxLength(500),
            ])
            ->action(fn (Membership $record, array $data) => Outcome::run(fn () => app(Allowances::class)->cover(
                (int) $data['order_line_id'],
                (int) $data['units'],
                (string) ($data['approval'] ?? ''),
                self::actor(),
                filled($data['request_id'] ?? null)
                    ? AllowanceAdjustmentRequest::query()->where('membership_id', $record->getKey())->findOrFail((int) $data['request_id'])
                    : null,
            ), 'Covered'));
    }

    private static function groupField(): Select
    {
        return Select::make('group_id')->label('Item')->required()
            ->options(fn (): array => AllowanceGroup::query()->orderBy('name')->pluck('name', 'id')->all())
            ->in(fn (): array => AllowanceGroup::query()->pluck('id')->all());
    }

    /** @return list<string> "Tops: 2 / 1 / 0" per group, worked out once per request */
    private function summary(Membership $person): array
    {
        if ($this->summaries === null) {
            $accounts = AllowanceAccount::query()->with('group')->orderBy('allowance_group_id')->get();
            $balances = app(Allowances::class)->balances($accounts->modelKeys());
            $this->summaries = [];

            foreach ($accounts as $account) {
                $balance = $balances[$account->getKey()];
                $this->summaries[$account->membership_id][] = "{$account->group->name}: {$balance->available} / {$balance->reserved} / {$balance->used}";
            }
        }

        return $this->summaries[$person->getKey()] ?? [];
    }

    public static function getRoutePath(Panel $panel): string
    {
        return '/contracts/{contract}/allowances/people';
    }

    protected function areaSection(): string
    {
        return 'allowances';
    }

    protected function areaContract(): ?Contract
    {
        return $this->contractId === null ? null : StaffContracts::query()->find($this->contractId);
    }
}
