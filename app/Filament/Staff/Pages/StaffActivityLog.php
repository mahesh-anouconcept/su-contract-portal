<?php

namespace App\Filament\Staff\Pages;

use App\Allowances\StaffActor;
use App\Audit\ActivityLog;
use App\Auth\StaffContracts;
use App\Models\Audit;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Override;
use UnitEnum;

/**
 * Who changed what, and when, for staff with `ViewAny:Audit` (read only: audit rows are append-only,
 * and nothing on this page writes). The list is read through ActivityLog::forStaff: the super admin
 * sees every row, including those with no contract; anyone else sees only the contracts they may see.
 * Old and new values are shown with secrets and Stripe ids hidden.
 */
class StaffActivityLog extends Page implements HasTable
{
    use ChecksDeskAccess;
    use InteractsWithTable;

    public const PERMISSION = 'ViewAny:Audit';

    protected static ?string $slug = 'activity';

    protected static ?string $title = 'Activity log';

    protected static ?string $navigationLabel = 'Activity log';

    protected static string|UnitEnum|null $navigationGroup = 'Reports and activity';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-clock';

    protected static ?int $navigationSort = 2;

    /** @var array<int, string>|null */
    private ?array $contractNames = null;

    public static function canAccess(): bool
    {
        return StaffActor::allows(Filament::auth()->user(), self::PERMISSION);
    }

    #[Override]
    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => app(ActivityLog::class)->forStaff())
            ->paginated([20])
            ->defaultPaginationPageOption(20)
            ->searchPlaceholder('What happened')
            ->columns([
                TextColumn::make('created_at')->label('When')->formatStateUsing(fn (Carbon $state): string => $state->timezone('Australia/Sydney')->format('d/m/Y H:i:s')),
                TextColumn::make('who')->label('Who')->state(fn (Audit $record): string => ActivityLog::actorName($record)),
                TextColumn::make('event')->label('What')->formatStateUsing(fn (string $state): string => ucfirst(str_replace('_', ' ', $state)))
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->whereLike('audits.event', '%'.addcslashes(mb_substr(trim($search), 0, 100), '%_\\').'%')),
                TextColumn::make('record')->label('Record')->state(fn (Audit $record): string => ActivityLog::recordLabel($record)),
                TextColumn::make('contract')->label('Contract')->state(fn (Audit $record): string => is_numeric($record->getAttribute('contract_id')) ? ($this->names()[(int) $record->getAttribute('contract_id')] ?? '') : 'None'),
                TextColumn::make('changes')->label('What changed')->state(fn (Audit $record): array => ActivityLog::changes($record))->listWithLineBreaks()->limitList(6)->expandableLimitedList(),
                TextColumn::make('ip_address')->label('Address')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('url')->label('Page')->toggleable(isToggledHiddenByDefault: true)->limit(60),
            ])
            ->filters([
                SelectFilter::make('contract')->label('Contract')
                    ->options(fn (): array => StaffContracts::query()->orderBy('name')->pluck('name', 'id')->all())
                    ->query(fn (Builder $query, array $data): Builder => is_numeric($data['value'] ?? null) ? $query->where('audits.contract_id', (int) $data['value']) : $query),
                Filter::make('period')->label('Period')
                    ->schema([DatePicker::make('from')->label('From')->native(false)->displayFormat('d/m/Y'), DatePicker::make('until')->label('Until')->native(false)->displayFormat('d/m/Y')])
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when(self::day($data['from'] ?? null), fn (Builder $q, Carbon $day) => $q->where('audits.created_at', '>=', $day->copy()->startOfDay()->utc()))
                        ->when(self::day($data['until'] ?? null), fn (Builder $q, Carbon $day) => $q->where('audits.created_at', '<=', $day->copy()->endOfDay()->utc()))),
            ])
            ->emptyStateHeading('No activity to show')
            ->emptyStateDescription('Activity in the contracts you may see appears here.');
    }

    /** @return array<int, string> */
    private function names(): array
    {
        return $this->contractNames ??= StaffContracts::query()->pluck('name', 'id')->all();
    }

    private static function day(mixed $value): ?Carbon
    {
        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 ? Carbon::parse($value, 'Australia/Sydney') : null;
    }
}
