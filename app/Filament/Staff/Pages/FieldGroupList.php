<?php

namespace App\Filament\Staff\Pages;

use App\Auth\PanelAccess;
use App\ContractEngine\Components\ComponentLibrary;
use App\ContractEngine\Components\FieldGroupControls;
use App\ContractEngine\Components\FieldGroupUsage;
use App\ContractEngine\Components\RequiredFieldGroups;
use App\ContractEngine\Components\StructureCode;
use App\Exceptions\Refusal;
use App\Filament\Outcome;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View as ViewContract;
use Illuminate\Support\Collection;
use Lunar\Admin\Models\Staff;

/**
 * Field groups (`/admin/contracts/field-groups`): the library of reusable groups of fields, with the field tags and how many
 * contracts use each ("Used in (n)", counted only over the contracts the person may see). Whoever holds "Manage block library" may open it
 * and add a field group; each field group has its own page. Nothing here changes a contract.
 */
class FieldGroupList extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $slug = 'contracts/field-groups';

    protected static ?string $title = 'Field groups';

    protected static bool $shouldRegisterNavigation = false;

    public static function getRelativeRouteName(Panel $panel): string
    {
        return 'field-groups';
    }

    public static function canAccess(): bool
    {
        return PanelAccess::staffCan(ComponentLibrary::PERMISSION);
    }

    /**
     * The top bar's breadcrumb: the last item is this page, unlinked.
     *
     * @return list<array{label: string, url: string|null}>
     */
    public static function crumbs(?string $ignored = null): array
    {
        return [['label' => 'Contracts', 'url' => ContractList::getUrl()], ['label' => 'Field groups', 'url' => null]];
    }

    public function getSubheading(): ?string
    {
        return 'Reusable groups of fields. Changing one here never changes a contract that already has it.';
    }

    public function getBreadcrumbs(): array
    {
        return [];
    }

    public function getHeader(): ?ViewContract
    {
        return view('filament.staff.contract-builder.page-header', ['backUrl' => null, 'backLabel' => null]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('create')
                ->label('New field group')
                ->icon('heroicon-m-plus')
                ->authorize(fn (): bool => self::canAccess())
                ->modalHeading('New field group')
                ->modalSubmitActionLabel('Create')
                ->schema([TextInput::make('name')->label('Name')->required()->maxLength(60)->placeholder('e.g. Uniform sizes'), Outcome::codeField(fn (): bool => true)])
                ->action(function (array $data) {
                    $by = Filament::auth()->user();
                    abort_unless($by instanceof Staff && self::canAccess(), 403);

                    try {
                        $name = app(ComponentLibrary::class)->assertCanCreate((string) $data['name'], $by);
                        app(StructureCode::class)->spend(null, $data['code'] ?? null);
                        $block = app(ComponentLibrary::class)->create($name, $by);
                    } catch (Refusal|AuthorizationException $refused) {
                        Notification::make()->title($refused->getMessage())->danger()->send();

                        return null;
                    }

                    return $this->redirect(ComponentPage::urlFor((string) $block->slug));
                }),
        ];
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(function (?string $search): Collection {
                abort_unless(self::canAccess(), 403);
                $used = app(FieldGroupUsage::class)->all();
                $by = Filament::auth()->user();
                abort_unless($by instanceof Staff, 403);
                $can = ContractBlueprint::permits(FieldGroupControls::PERMISSION);
                $needle = mb_strtolower(trim((string) $search));

                return collect(app(ComponentLibrary::class)->all())
                    ->map(fn (array $entry): array => [
                        ...self::controlsOf($entry, $can, $by),
                        'slug' => $entry['slug'],
                        'name' => $entry['name'],
                        'stage' => $entry['stageName'],
                        'kind' => match (true) {
                            $entry['kind'] !== 'ready' => 'Custom',
                            in_array($entry['key'], RequiredFieldGroups::keys(), true) => 'Required',
                            default => 'Optional',
                        },
                        'fields' => array_map(fn (array $field): string => (string) $field['label'], $entry['fields']),
                        'used' => count($used[$entry['ref']] ?? []),
                        'disabled' => $entry['disabled'],
                    ])
                    ->filter(fn (array $row): bool => $needle === '' || str_contains(mb_strtolower($row['name'].' '.implode(' ', $row['fields'])), $needle))
                    ->keyBy('slug');
            })
            ->searchPlaceholder('Search field groups')
            ->paginated(false)
            ->columns([
                TextColumn::make('name')->label('Field group')->weight('medium')->description(fn (array $record): ?string => $record['disabled'] ? 'Disabled' : null)->limit(40)->tooltip(fn (array $record): string => $record['name'])->searchable(),
                TextColumn::make('kind')->label('Kind')->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'Required' => 'gray',
                        'Optional' => 'info',
                        default => 'success',
                    })
                    ->icon(fn (string $state): ?string => $state === 'Required' ? 'heroicon-m-lock-closed' : null)
                    ->tooltip(fn (string $state): string => match ($state) {
                        'Required' => 'On every contract. It cannot be removed, but you can rename it and add fields.',
                        'Optional' => 'Ready-made. Add it to a contract that needs it.',
                        default => 'Made by your team.',
                    }),
                TextColumn::make('stage')->label('Stage')->badge()->color('gray'),
                TextColumn::make('fields')->label('Fields')->badge()->color('gray')->limitList(4)->expandableLimitedList()->placeholder('No fields yet'),
                TextColumn::make('created')->label('Created by')->limit(30),
                IconColumn::make('locked')->label('Locked')->icon('heroicon-o-lock-closed')->color('primary')->alignCenter()->tooltip('Every field group is locked. Each change asks for a fresh one-time code, for that change only.'),
                IconColumn::make('enabled')->label('Enabled')->boolean()->trueIcon('heroicon-o-check-circle')->falseIcon('heroicon-o-minus-circle')->alignCenter()->tooltip(fn (array $record): string => $record['enabled'] ? 'Enabled: offered to new contracts.' : 'Disabled: not offered to new contracts. Contracts that use it keep it.'),
                IconColumn::make('required')->label('Required')->boolean()->trueIcon('heroicon-o-check-circle')->falseIcon('heroicon-o-minus-circle')->alignCenter()->tooltip(fn (array $record): string => $record['requiredWhy'] ?? ($record['required'] ? 'Required: every contract needs it.' : 'Optional.')),
                TextColumn::make('used')->label('Used in')->formatStateUsing(fn (int $state): string => "Used in ({$state})"),
            ])
            ->recordUrl(fn (array $record): string => ComponentPage::urlFor($record['slug']))
            ->recordActions([
                Action::make('edit')->label('Edit')->icon('heroicon-m-pencil-square')->iconButton()->tooltip('Edit field group')
                    ->url(fn (array $record): string => ComponentPage::urlFor($record['slug'])),
            ])
            ->emptyStateHeading('No field groups found')
            ->emptyStateDescription('Try a different search.')
            ->emptyStateIcon('heroicon-o-squares-2x2');
    }

    /**
     * Who made a field group and when, and its three controls, as the library table shows them.
     *
     * @param  array<string, mixed>  $entry
     * @return array<string, mixed>
     */
    private static function controlsOf(array $entry, bool $can, Staff $by): array
    {
        $controls = app(FieldGroupControls::class)->libraryControls($entry, $can, $by);
        $made = $controls['builtIn'] ? 'Built in' : ($controls['createdBy'] ?? 'Created');

        return [
            'created' => $made.($controls['createdOn'] ? ' on '.$controls['createdOn'] : ''),
            'locked' => true,
            'enabled' => ! $controls['disabled'],
            'required' => $controls['required'] ?? false,
            'requiredWhy' => $controls['required'] === null ? 'Not needed by every contract.' : $controls['requiredWhy'],
        ];
    }
}
