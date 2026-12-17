<?php

namespace App\Filament\Staff\Pages;

use App\Allowances\StaffActor;
use App\Auth\ActingOnBehalf;
use App\Auth\ActingSessions;
use App\Auth\PanelAccess;
use App\Auth\StaffContracts;
use App\ContractEngine\ContractParts;
use App\Enums\OrderState;
use App\Filament\Client\Pages\Shop;
use App\Filament\Outcome;
use App\Filament\Staff\FieldValueInputs;
use App\Models\Membership;
use App\Models\OrderDetail;
use App\Orders\OrderSummary;
use App\Orders\StaffOrderReader;
use App\People\Leavers;
use App\People\PersonalData;
use App\People\PersonFieldValues;
use App\People\StaffDetailLists;
use App\Support\ContractContext;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Pages\Page;
use Filament\Schemas\Components\View;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Locked;
use Lunar\Admin\Models\Staff;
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
            'addressesUrl' => PeopleAddresses::canAccess() ? PeopleAddresses::getUrl(['contract' => StaffContracts::slugs()[$person->contract_id] ?? abort(404)]) : null,
            'allowancesUrl' => PeopleAllowances::canAccess() ? PeopleAllowances::getUrl(['contract' => StaffContracts::slugs()[$person->contract_id] ?? abort(404)]) : null,
            'status' => $this->status($person),
            'detailLines' => $this->detailLines($person),
            'actingSessions' => app(ActingSessions::class)->recentFor($person),
            'sessionUrl' => fn (int $id): string => ActingSessionRecord::getUrl(['session' => $id]),
            'warehouseOrders' => $person->left_on === null ? collect() : OrderDetail::query()->where('wearer_membership_id', $person->id)
                ->whereIn('state', [OrderState::SentToShipstation->value, OrderState::PartiallyShipped->value])->orderBy('order_id')->get(),
            'orderUrl' => fn (int $orderId): ?string => OrdersDesk::canAccess() ? OrderDeskRecord::getUrl(['order' => $orderId]) : null,
        ];
    }

    /** @return list<Action> */
    protected function getHeaderActions(): array
    {
        return [$this->editDetailsAction(), $this->actOnBehalfAction(), $this->markLeaverAction(), $this->undoLeavingAction(), $this->removeDataAction()];
    }

    /**
     * The person's Staff details: their department, job title and employment type, picked from the contract's lists (a list left empty is
     * not asked), then the values of the fields people added (Task CF). Needs the permission to update contracts; each save checks it again,
     * and the person is found again through the staff reader. The built-in details are kept apart (`staff.*`) from the added fields' keys.
     */
    private function editDetailsAction(): Action
    {
        return Action::make('editDetails')
            ->label('Edit details')
            ->icon('heroicon-m-pencil-square')
            ->color('gray')
            ->visible(fn (): bool => $this->mayEditDetails() && ($person = $this->person()) !== null && $person->personal_data_removed_at === null
                && (app(PersonFieldValues::class)->fields() !== [] || app(StaffDetailLists::class)->lists() !== []))
            ->modalHeading(fn (): string => 'Details for '.($this->person()?->user->name ?? 'this person'))
            ->modalSubmitActionLabel('Save')
            ->fillForm(function (): array {
                $person = $this->person();
                $stored = (array) $person?->field_values;
                $staff = collect(app(StaffDetailLists::class)->lists())->mapWithKeys(fn (array $list, string $column): array => [$column => $person?->getAttribute($column)])->all();

                return ['staff' => $staff, ...collect(app(PersonFieldValues::class)->fields())->mapWithKeys(fn (array $field): array => [$field['key'] => FieldValueInputs::state($field, $stored[$field['key']] ?? null)])->all()];
            })
            ->schema(fn (): array => [...$this->staffDetailInputs(), ...array_map(fn (array $field) => FieldValueInputs::make($field), app(PersonFieldValues::class)->fields())])
            ->action(function (array $data): void {
                abort_unless($this->mayEditDetails(), 403);
                $person = $this->person() ?? abort(404);
                $values = collect(app(PersonFieldValues::class)->fields())->mapWithKeys(fn (array $field): array => [$field['key'] => FieldValueInputs::value($field, $data[$field['key']] ?? null)])->all();
                $staff = array_intersect_key((array) ($data['staff'] ?? []), app(StaffDetailLists::class)->lists());

                Outcome::run(function () use ($person, $staff, $values): void {
                    DB::transaction(function () use ($person, $staff, $values): void {
                        $staff === [] || app(StaffDetailLists::class)->save($person, $staff, $this->staff());
                        $values === [] || app(PersonFieldValues::class)->save($person, $values, $this->staff());
                    });
                }, 'Details saved');
            });
    }

    /**
     * One pick list for each Staff details list the contract uses. A value the person holds that has since left the list stays offered,
     * marked, so saving other details never drops it silently.
     *
     * @return list<Select>
     */
    private function staffDetailInputs(): array
    {
        $person = $this->person();
        $inputs = [];

        foreach (app(StaffDetailLists::class)->lists() as $column => $list) {
            $options = array_combine($list, $list);
            $current = $person?->getAttribute($column);

            if (is_string($current) && $current !== '' && ! in_array(mb_strtolower($current), array_map('mb_strtolower', $list), true)) {
                $options[$current] = $current.' (no longer on the list)';
            }

            $setting = app(StaffDetailLists::class)->setting($column);
            $input = Select::make('staff.'.$column)->label($setting['label'])->options($options)->placeholder('Not set')
                ->helperText('From this contract’s '.$setting['label'].' list on Staff details.');
            $inputs[] = $setting['tip'] === null ? $input : $input->hintIcon('heroicon-o-information-circle', tooltip: $setting['tip']);
        }

        return $inputs;
    }

    private function mayEditDetails(): bool
    {
        return StaffActor::allows(Filament::auth()->user(), ContractParts::UPDATE_PERMISSION);
    }

    /**
     * The person's values, one plain line each: the label and what was entered.
     *
     * @return list<array{label: string, value: string}>
     */
    private function detailLines(Membership $person): array
    {
        $stored = (array) $person->field_values;
        $staff = [];

        foreach (array_keys(app(StaffDetailLists::class)->lists()) as $column) {
            $value = $person->getAttribute($column);
            $staff[] = ['label' => app(StaffDetailLists::class)->label($column), 'value' => is_string($value) && $value !== '' ? $value : 'Not set'];
        }

        return [...$staff, ...array_map(function (array $field) use ($stored): array {
            $value = $stored[$field['key']] ?? null;
            $money = $field['type'] === 'number' && ($field['unit'] ?? null) === 'cents';

            return ['label' => (string) $field['label'], 'value' => match (true) {
                $value === null => 'Not set',
                is_bool($value) => $value ? 'Yes' : 'No',
                is_array($value) => implode(', ', $value),
                $money => OrderSummary::dollars((int) $value),
                default => (string) $value,
            }];
        }, app(PersonFieldValues::class)->fields())];
    }

    /** "Sign in as this person" (R7): a reason and a fresh code, then the client portal with the banner. */
    private function actOnBehalfAction(): Action
    {
        return Action::make('actOnBehalf')
            ->label('Sign in as this person')
            ->icon('heroicon-m-eye')
            ->visible(fn (): bool => ($person = $this->person()) !== null && ActingOnBehalf::refusalFor(Filament::auth()->user(), $person) === null)
            ->modalHeading(fn (): string => 'Sign in as '.($this->person()?->user->name ?? 'this person').'?')
            ->modalDescription(fn (): string => ($person = $this->person()) === null ? '' : 'You will see the '.$person->contract->name.' portal exactly as '.strtok((string) $person->user->name, ' ').' sees it and can act for them. Every action is recorded as “'.$this->staff()->first_name.' '.$this->staff()->last_name.' on behalf of '.$person->user->name.'”. Nobody is emailed.')
            ->modalSubmitActionLabel(fn (): string => 'Start acting as '.strtok((string) ($this->person()?->user->name ?? 'this person'), ' '))
            ->schema(fn (): array => [
                TextInput::make('reason')->label('Reason (required)')->helperText('10 to 500 characters. It is saved in the activity log.')
                    ->required()->minLength(10)->maxLength(500),
                View::make('filament.staff.acting-start-notes')->viewData(['name' => strtok((string) ($this->person()?->user->name ?? 'them'), ' ')]),
                Outcome::codeField(fn (): bool => true),
            ])
            ->action(function (array $data): void {
                $person = $this->person() ?? abort(404);

                if (! Outcome::confirmCode(ActingOnBehalf::STEP_UP, ActingOnBehalf::target($person), $data['code'] ?? null)) {
                    return;
                }

                if (Outcome::run(fn () => app(ActingOnBehalf::class)->start($this->staff(), $person, (string) $data['reason']), 'You are now acting as '.$person->user->name)) {
                    $this->redirect(Shop::getUrl(panel: PanelAccess::CLIENT_PANEL));
                }
            });
    }

    private function markLeaverAction(): Action
    {
        return Action::make('markLeaver')
            ->label('Mark as leaver')
            ->icon('heroicon-m-arrow-right-start-on-rectangle')
            ->color('danger')
            ->visible(fn (): bool => $this->mayLeave() && $this->person()?->left_on === null)
            ->requiresConfirmation()
            ->modalHeading(fn (): string => 'Mark '.($this->person()?->user->name ?? 'this person').' as a leaver?')
            ->modalDescription(fn (): string => app(Leavers::class)->summary($this->person() ?? abort(404)))
            ->modalSubmitActionLabel('Mark as leaver')
            ->action(fn () => Outcome::run(fn () => app(Leavers::class)->markAsStaff($this->person() ?? abort(404), $this->staff()), 'Marked as leaver'));
    }

    private function undoLeavingAction(): Action
    {
        return Action::make('undoLeaving')
            ->label('Undo leaving')
            ->icon('heroicon-m-arrow-uturn-left')
            ->color('gray')
            ->visible(fn (): bool => $this->mayLeave() && ($person = $this->person()) !== null && $person->left_on !== null && $person->personal_data_removed_at === null)
            ->requiresConfirmation()
            ->modalHeading('Undo leaving?')
            ->modalDescription('The person stays deactivated: a client admin can reactivate them. Cancelled orders and removed addresses do not come back.')
            ->action(fn () => Outcome::run(fn () => app(Leavers::class)->undo($this->person() ?? abort(404), $this->staff()), 'Leaving undone'));
    }

    private function removeDataAction(): Action
    {
        return Action::make('removePersonalData')
            ->label('Remove personal data now')
            ->icon('heroicon-m-trash')
            ->color('danger')
            ->visible(fn (): bool => StaffActor::allows(Filament::auth()->user(), PersonalData::ERASE_PERMISSION)
                && ($person = $this->person()) !== null && $person->left_on !== null && $person->personal_data_removed_at === null)
            ->modalHeading('Remove this person’s personal data now?')
            ->modalDescription(fn (): string => 'Their name becomes “[removed]”, their email is freed, and their sign-in is cleared. This can’t be undone. Orders, invoices and the audit log are kept. '
                .collect(app(PersonalData::class)->blockers($this->person() ?? abort(404)))->implode(' '))
            ->schema([Outcome::codeField(fn (): bool => true)])
            ->action(function (array $data): void {
                $person = $this->person() ?? abort(404);

                if (Outcome::confirmCode(PersonalData::STEP_UP, PersonalData::target($person), $data['code'] ?? null)) {
                    Outcome::run(fn () => app(PersonalData::class)->removeNow($person, $this->staff()), 'Personal data removed');
                }
            });
    }

    private function mayLeave(): bool
    {
        return StaffActor::allows(Filament::auth()->user(), Leavers::PERMISSION);
    }

    private function staff(): Staff
    {
        $staff = Filament::auth()->user();

        return $staff instanceof Staff ? $staff : abort(403);
    }

    private function status(Membership $person): string
    {
        return match (true) {
            $person->personal_data_removed_at !== null => 'Left '.$person->left_on?->format('d/m/Y').' (personal data removed)',
            $person->left_on !== null => 'Left '.$person->left_on->format('d/m/Y'),
            ! $person->isActive() => 'Deactivated',
            default => 'Active',
        };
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
