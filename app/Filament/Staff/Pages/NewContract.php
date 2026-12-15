<?php

namespace App\Filament\Staff\Pages;

use App\Auth\PanelAccess;
use App\Auth\StaffContracts;
use App\Auth\StaffRoles;
use App\ContractEngine\ContractCopier;
use App\ContractEngine\ContractDefaults;
use App\ContractEngine\ContractLabel;
use App\ContractEngine\ContractRulesRefused;
use App\Enums\ContractStatus;
use Filament\Pages\Page;
use Filament\Panel;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;
use Lunar\Admin\Models\Staff;

/**
 * "New contract" (Figma B-19): a full page, not a pop-up. It names the client and the internal label (checked for
 * uniqueness as the person types), then starts the draft from the defaults or from a contract the person may see.
 * Creating lands in the editor at the Client group. Needs Create:Contract; a copy source is read through the staff
 * member's own contract grants, so a contract outside them is refused.
 */
class NewContract extends Page
{
    protected static ?string $slug = 'contracts/new';

    protected static ?string $title = 'New contract';

    protected static bool $shouldRegisterNavigation = false;

    protected string $view = 'filament.staff.new-contract';

    public string $clientName = '';

    public string $label = '';

    /** "defaults" or "copy". */
    public string $mode = 'defaults';

    public ?int $sourceId = null;

    #[Locked]
    public ?string $labelError = null;

    /** @var array<string, string> */
    #[Locked]
    public array $errors = [];

    public static function getRoutePath(Panel $panel): string
    {
        return '/contracts/new';
    }

    public static function getRelativeRouteName(Panel $panel): string
    {
        return 'contract-new';
    }

    public static function canAccess(): bool
    {
        return PanelAccess::staffCan(ContractList::CREATE_PERMISSION);
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
    }

    public function hydrate(): void
    {
        abort_unless(static::canAccess(), 403);
    }

    /**
     * The top bar's trail for this page.
     *
     * @return array{label: string, url: string|null, current: string}
     */
    public static function trail(?string $ignored = null): array
    {
        return ['label' => 'Contracts', 'url' => ContractList::getUrl(), 'current' => 'New contract'];
    }

    public function getTitle(): string
    {
        return 'New contract';
    }

    public function getHeading(): string
    {
        return '';
    }

    public function updatedLabel(): void
    {
        $this->labelError = $this->checkLabel();
    }

    private function checkLabel(): ?string
    {
        $clean = ContractLabel::clean($this->label);

        return $clean !== '' && app(ContractLabel::class)->isTaken($clean) ? ContractLabel::TAKEN : null;
    }

    /** @return array<int, string> the contracts this person may copy from, by id */
    public function sources(): array
    {
        return StaffContracts::query()->where('status', '!=', ContractStatus::Archived)->orderBy('name')->pluck('name', 'id')->all();
    }

    public function create(): mixed
    {
        abort_unless(static::canAccess(), 403);

        $this->errors = [];
        $legal = ContractLabel::clean($this->clientName);
        $label = ContractLabel::clean($this->label);

        if ($legal === '' || mb_strlen($legal) > 120) {
            $this->errors['clientName'] = 'Enter the client’s legal name (up to 120 characters).';
        }

        if ($label === '' || mb_strlen($label) > ContractLabel::MAX) {
            $this->errors['label'] = 'Enter an internal label (up to '.ContractLabel::MAX.' characters).';
        }

        if ($this->mode === 'copy' && $this->sourceId === null) {
            $this->errors['sourceId'] = 'Choose the contract to copy from.';
        }

        if ($this->errors !== []) {
            return null;
        }

        $by = Auth::guard(StaffRoles::GUARD)->user();
        $by = $by instanceof Staff ? $by : null;

        try {
            $contract = $this->mode === 'copy' && $by !== null
                ? app(ContractCopier::class)->copy((int) $this->sourceId, $label, $legal, $by)
                : app(ContractDefaults::class)->create($label, $legal, $by);
        } catch (ContractRulesRefused $refused) {
            $this->errors[$this->mode === 'copy' && $refused->getMessage() !== ContractLabel::TAKEN ? 'sourceId' : 'label'] = $refused->getMessage();

            return null;
        } catch (UniqueConstraintViolationException) {
            $this->errors['label'] = ContractLabel::TAKEN;

            return null;
        }

        return $this->redirect(ContractEditor::getUrl(['contract' => $contract->slug, 'group' => 'client']));
    }
}
