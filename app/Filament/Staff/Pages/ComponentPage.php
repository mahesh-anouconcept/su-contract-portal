<?php

namespace App\Filament\Staff\Pages;

use App\Auth\PanelAccess;
use App\ContractEngine\Components\CanvasBoard;
use App\ContractEngine\Components\ComponentLibrary;
use App\ContractEngine\Components\FieldGroupControls;
use App\ContractEngine\Components\FieldGroupHistory;
use App\ContractEngine\Components\FieldGroupUsage;
use App\ContractEngine\Components\StructureCode;
use App\Exceptions\Refusal;
use App\Filament\Outcome;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View as ViewContract;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Lunar\Admin\Models\Staff;

/**
 * A field group of the shared library (`/admin/contracts/field-groups/{slug}`): its fields as a table, an editable name and "Add another
 * field to this component". The library is global, so a change here never touches a contract that already holds a copy (adding a component to a
 * contract copies it). It is for whoever holds "Manage block library", which every change also needs, re-read on each write
 * (ComponentLibrary), and the screen sends the version it loaded, so a component that has moved on is refused.
 */
class ComponentPage extends Page
{
    public const STALE = 'Someone else changed this component. Reload to see their change.';

    #[Locked]
    public string $componentSlug = '';

    #[Locked]
    public int $version = 0;

    protected static ?string $title = 'Field group';

    protected static bool $shouldRegisterNavigation = false;

    public static function getRoutePath(Panel $panel): string
    {
        return '/contracts/field-groups/{component}';
    }

    public static function getRelativeRouteName(Panel $panel): string
    {
        return 'contract-component';
    }

    public static function canAccess(): bool
    {
        return PanelAccess::staffCan(ComponentLibrary::PERMISSION);
    }

    public static function urlFor(string $slug): string
    {
        return static::getUrl(['component' => $slug]);
    }

    public function getMaxContentWidth(): Width
    {
        return Width::Full;
    }

    public function mount(string $component): void
    {
        $entry = app(ComponentLibrary::class)->find($component);
        abort_if($entry === null, 404);

        $this->componentSlug = $entry['slug'];
        $this->version = $entry['version'];
    }

    public function getTitle(): string
    {
        return (string) ($this->entry()['name'] ?? 'Field group');
    }

    /**
     * The top bar's breadcrumb: the last item is this page, unlinked.
     *
     * @return list<array{label: string, url: string|null}>
     */
    public static function crumbs(?string $slug): array
    {
        $entry = $slug === null ? null : app(ComponentLibrary::class)->find($slug);

        return [['label' => 'Contracts', 'url' => ContractList::getUrl()], ['label' => 'Field groups', 'url' => FieldGroupList::getUrl()], ['label' => (string) ($entry['name'] ?? 'Field group'), 'url' => null]];
    }

    public function getBreadcrumbs(): array
    {
        return [];
    }

    public function getHeading(): string
    {
        return '';
    }

    public function getHeader(): ?ViewContract
    {
        return null;
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            View::make('filament.staff.contract-builder.component')->viewData(fn (): array => [
                'backUrl' => FieldGroupList::getUrl(),
                'usedIn' => app(FieldGroupUsage::class)->all()[(string) ($this->entry()['ref'] ?? '')] ?? [],
                'history' => app(FieldGroupHistory::class)->for($this->entry()),
                'entry' => $this->entry(),
                'controls' => $this->controls(),
                'canEdit' => ContractBlueprint::permits(ComponentLibrary::PERMISSION),
                'componentNames' => array_values(app(ComponentLibrary::class)->names()),
                'sources' => $this->sources(),
                'types' => CanvasBoard::build([], [], false)['types'],
                'stale' => self::STALE,
            ]),
        ]);
    }

    // ---- controls ----

    /** @return array<string, mixed> */
    private function controls(): array
    {
        $by = Filament::auth()->user();
        abort_unless($by instanceof Staff, 403);

        return app(FieldGroupControls::class)->libraryControls($this->entry(), ContractBlueprint::permits(FieldGroupControls::PERMISSION), $by);
    }

    /**
     * Lock, Disable and Required on or off for this library field group. Opened with `control` and `on`. It asks for a fresh one-time code;
     * the service checks the permission, the lock and the code again.
     */
    public function controlGroupAction(): Action
    {
        return Action::make('controlGroup')
            ->label('Change field group')
            ->authorize(fn (): bool => ContractBlueprint::permits(FieldGroupControls::PERMISSION))
            ->modalHeading(fn (array $arguments): string => match ($arguments['control'] ?? '') {
                'lock' => ($arguments['on'] ?? false) ? 'Lock this field group?' : 'Unlock this field group?',
                'disable' => ($arguments['on'] ?? false) ? 'Disable this field group?' : 'Enable this field group?',
                default => ($arguments['on'] ?? false) ? 'Make this field group required?' : 'Make this field group optional?',
            })
            ->modalDescription(fn (array $arguments): string => match ($arguments['control'] ?? '') {
                'lock' => ($arguments['on'] ?? false) ? 'Nobody else can change it until you unlock it.' : 'Other staff can change it again.',
                'disable' => ($arguments['on'] ?? false) ? 'No contract can add it. Contracts that already have it keep it.' : 'Contracts can add it again.',
                default => ($arguments['on'] ?? false) ? 'Contracts need this field group again.' : 'Contracts no longer need this field group.',
            })
            ->modalSubmitActionLabel('Confirm')
            ->schema([Outcome::codeField(fn (): bool => true)])
            ->action(function (array $data, array $arguments): void {
                $by = Filament::auth()->user();
                abort_unless($by instanceof Staff && ContractBlueprint::permits(FieldGroupControls::PERMISSION), 403);

                if (! Outcome::confirmCode(FieldGroupControls::STEP_UP, FieldGroupControls::libraryTarget($this->componentSlug), $data['code'] ?? null)) {
                    return;
                }

                Outcome::run(fn () => app(FieldGroupControls::class)->setLibrary($by, $this->componentSlug, (string) ($arguments['control'] ?? ''), (bool) ($arguments['on'] ?? false)), 'Saved');
            });
    }

    // ---- changes ----

    /**
     * @return array{ok: bool, message: string, entry: array<string, mixed>}
     */
    public function renameComponent(string $name, ?string $code = null): array
    {
        return $this->write(function (Staff $by) use ($name): string {
            $this->library()->rename($this->componentSlug, $name, $by);

            return 'Saved';
        }, $code);
    }

    /**
     * @param  array<string, mixed>  $input  type, label, required, unique, private, settings, mode, source
     * @return array{ok: bool, message: string, entry: array<string, mixed>}
     */
    public function saveField(?string $field, array $input, ?string $code = null): array
    {
        return $this->write(function (Staff $by) use ($field, $input): string {
            $label = $this->library()->saveField($this->componentSlug, $field, $input, $this->version, $by);

            return $field === null || $field === '' ? "Added “{$label}”" : "Saved “{$label}”";
        }, $code);
    }

    /**
     * @return array{ok: bool, message: string, entry: array<string, mixed>}
     */
    public function removeField(string $field, ?string $code = null): array
    {
        return $this->write(fn (Staff $by): string => 'Removed “'.$this->library()->removeField($this->componentSlug, $field, $this->version, $by).'”', $code);
    }

    /**
     * @param  list<string>  $ids
     * @return array{ok: bool, message: string, entry: array<string, mixed>}
     */
    public function reorderFields(array $ids, ?string $code = null): array
    {
        return $this->write(function (Staff $by) use ($ids): string {
            $this->library()->reorderFields($this->componentSlug, array_map('strval', $ids), $this->version, $by);

            return 'Saved';
        }, $code);
    }

    /**
     * @return array{ok: bool, message: string, entry: array<string, mixed>}
     */
    public function reload(): array
    {
        $this->version = (int) ($this->entry()['version'] ?? 0);

        return $this->answer(true, '');
    }

    // ---- helpers ----

    /**
     * A change to the shared library's structure: it needs a fresh one-time code, for that change only (owner decision Q-03).
     *
     * @param  callable(Staff): string  $do
     * @return array{ok: bool, message: string, entry: array<string, mixed>}
     */
    private function write(callable $do, ?string $code): array
    {
        abort_unless(ContractBlueprint::permits(ComponentLibrary::PERMISSION), 403);
        $by = Filament::auth()->user();
        abort_unless($by instanceof Staff, 403);

        try {
            app(StructureCode::class)->spend(null, $code);
            $message = $do($by);
        } catch (ValidationException $invalid) {
            return $this->answer(false, (string) collect($invalid->errors())->flatten()->first());
        } catch (Refusal|AuthorizationException $refused) {
            return $this->answer(false, $refused->getMessage());
        }

        $this->version = (int) ($this->entry()['version'] ?? $this->version);

        return $this->answer(true, $message);
    }

    /**
     * @return array{ok: bool, message: string, entry: array<string, mixed>}
     */
    private function answer(bool $ok, string $message): array
    {
        $this->skipRender();

        return ['ok' => $ok, 'message' => $message, 'entry' => $this->entry()];
    }

    /** @return array<string, mixed> */
    private function entry(): array
    {
        return app(ComponentLibrary::class)->find($this->componentSlug) ?? [];
    }

    /**
     * Every pick list of every other component: what a field may take its choices from, or be different for each of.
     *
     * @return list<array{component: string, field: string, label: string}>
     */
    private function sources(): array
    {
        $sources = [];

        foreach (app(ComponentLibrary::class)->all() as $entry) {
            if ($entry['slug'] === $this->componentSlug) {
                continue;
            }

            foreach ($entry['fields'] as $field) {
                if ($field['type'] === 'choice' || ($field['list'] ?? false) === true) {
                    $sources[] = ['component' => $entry['name'], 'field' => (string) $field['label'], 'label' => $entry['name'].' › '.$field['label']];
                }
            }
        }

        return $sources;
    }

    private function library(): ComponentLibrary
    {
        return app(ComponentLibrary::class);
    }
}
