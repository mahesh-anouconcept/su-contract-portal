<?php

namespace App\Filament\Staff\Pages\Concerns;

use App\ContractEngine\ContractDates;
use App\ContractEngine\ContractLifecycle;
use App\ContractEngine\ContractParts;
use App\ContractEngine\ContractPublisher;
use App\ContractEngine\ContractSnapshot;
use App\ContractEngine\ContractVersions;
use App\ContractEngine\TimeWindows;
use App\Enums\AllowanceMode;
use App\Enums\ContractGroup;
use App\Enums\ContractPartName;
use App\Enums\ContractStatus;
use App\Filament\Outcome;
use App\Filament\Staff\Pages\ContractEditor;
use App\Models\ContractPart;
use App\Models\Membership;
use App\Restore\RecycleBin;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Radio;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Livewire\Attributes\Locked;
use Lunar\Admin\Models\Staff;

/**
 * The "Check and publish" action shared by the contract builder and the guided set-up. The host
 * page has `contractId`, `contract()`, `enterContract()`, `permits()` and `getUrl()`. The publish
 * itself is ContractPublisher::publish, which checks the permission and the parts again and then
 * releases the held invitations.
 */
trait PublishesContract
{
    /** What every part held when the publish dialog opened (ContractParts::stateToken). */
    #[Locked]
    public string $publishSeen = '';

    /** @var array<string, list<string>>|null */
    private ?array $missing = null;

    protected function publishAction(): Action
    {
        $ready = fn (): bool => $this->missing() === [] && $this->blockers() === [];

        return Action::make('publish')
            ->label('Check and publish')
            ->icon('heroicon-m-rocket-launch')
            ->visible(fn (): bool => self::permits(ContractVersions::PUBLISH_PERMISSION) && $this->contract()->status !== ContractStatus::Archived)
            ->authorize(fn (): bool => self::permits(ContractVersions::PUBLISH_PERMISSION))
            ->mountUsing(function (?Schema $schema = null): void {
                $this->enterContract();
                $this->publishSeen = app(ContractParts::class)->stateToken();
                $schema?->fill();
            })
            ->modalHeading('Check and publish')
            ->modalDescription(fn (): string => $ready() ? 'Check the summary, then choose when this version starts.' : 'Publishing needs every part to be complete, a product and a main admin.')
            ->modalContent(fn () => view('filament.staff.contract-publish', $this->publishSummary()))
            ->modalSubmitAction(fn () => $ready() ? null : false)
            ->modalSubmitActionLabel('Publish')
            ->modalCancelActionLabel('Close')
            ->schema(fn (): array => $ready() ? [
                DatePicker::make('effective_on')->label('Starts on')->helperText('Sydney time. Today or later; it starts at midnight.')->native(false)->required()->live()->default(now(TimeWindows::ZONE)->toDateString())->minDate(now(TimeWindows::ZONE)->startOfDay()),
                // An Ended contract comes back to life when this version starts: say so before staff press Publish.
                Text::make(fn (Get $get): string => 'This contract has ended. Publishing reopens sign-in and ordering from '.CarbonImmutable::parse((string) ($get('effective_on') ?: now(TimeWindows::ZONE)->toDateString()))->format('d/m/Y').'.')
                    ->color('warning')->visible(fn (Get $get): bool => $this->publishReopens((string) ($get('effective_on') ?: now(TimeWindows::ZONE)->toDateString()))),
                Radio::make('allowance_mode')->label('Allowance changes')->options(AllowanceMode::options())->default(AllowanceMode::NextReset->value)->required()
                    ->helperText('“Apply now” changes balances when this version starts; otherwise at each person’s next reset.'),
                // A draft that moves the end date earlier can end the contract: it needs a fresh code, as "End now" does (G2).
                Outcome::codeField(fn (Get $get): bool => $this->draftMovesEndEarlier() || ($this->publishReopens((string) ($get('effective_on') ?: now(TimeWindows::ZONE)->toDateString())) && app(ContractLifecycle::class)->reopenNeedsEndCode($this->contract()))),
            ] : [])
            ->action(fn (array $data): bool => $this->runPublish((string) $data['effective_on'], AllowanceMode::from((string) $data['allowance_mode']), $data['code'] ?? null));
    }

    /**
     * The one publish path, for the dialog and for Review and publish: asks for the fresh code where the draft ends the
     * contract sooner or reopens it, then publishes through ContractPublisher (which checks the permission and every part again).
     *
     * @param  int|null  $seenVersion  the newest version number Review saw, when it records one
     */
    protected function runPublish(string $effectiveOn, AllowanceMode $mode, mixed $code, ?int $seenVersion = null): bool
    {
        $by = Filament::auth()->user();
        $this->enterContract();

        if (! $by instanceof Staff) {
            return false;
        }

        if (($this->draftMovesEndEarlier() || ($this->publishReopens($effectiveOn) && app(ContractLifecycle::class)->reopenNeedsEndCode($this->contract()))) && ! Outcome::confirmCode(ContractLifecycle::END_STEP_UP, RecycleBin::target($this->contract()), $code)) {
            return false;
        }

        $published = Outcome::run(fn () => app(ContractPublisher::class)->publish($effectiveOn, $mode, $by, $this->publishSeen, $seenVersion), 'Contract published');
        $this->missing = null;
        $this->enterContract();

        if ($published) {
            $this->afterPublished();
        }

        return $published;
    }

    /** Would publishing the draft end the contract sooner than its newest version does? Then the publish asks for a code. */
    protected function draftMovesEndEarlier(): bool
    {
        $basicInfo = ContractPart::query()->where('part', ContractPartName::BasicInfo->value)->first();

        return app(ContractVersions::class)->endMovesEarlier($basicInfo === null ? null : ContractDates::endsIn(['parts' => ['basic_info' => $basicInfo->blocks]]));
    }

    /** Would publishing the draft, starting on this Sydney date, bring an Ended contract back? */
    protected function publishReopens(string $effectiveOn): bool
    {
        $basicInfo = ContractPart::query()->where('part', ContractPartName::BasicInfo->value)->first();

        return app(ContractLifecycle::class)->reopens($this->contract(), $basicInfo === null ? null : ContractDates::endsIn(['parts' => ['basic_info' => $basicInfo->blocks]]), $effectiveOn);
    }

    /** @return array<string, mixed> */
    protected function publishSummary(): array
    {
        $parts = app(ContractParts::class)->all();
        $missing = [];

        foreach ($this->missing(fresh: true) as $part => $reasons) {
            $name = ContractPartName::from($part);
            $missing[] = ['label' => $name->label(), 'reasons' => $reasons, 'url' => $this->partFixUrl($part)];
        }

        $fields = [];

        foreach ($parts as $part) {
            foreach ($part->blocks as $block) {
                foreach ($block['type'] === ContractSnapshot::CUSTOM_FIELDS_BLOCK ? $block['data']['fields'] : [] as $field) {
                    $fields[] = ['label' => $field['label'], 'part' => $part->part->label()];
                }
            }
        }

        return [
            'missing' => $missing,
            'blockers' => $this->blockers(),
            'fields' => $fields,
            'isDraft' => $this->contract()->status === ContractStatus::Draft,
            'people' => Membership::query()->whereNull('deactivated_at')->count(),
        ];
    }

    /**
     * What stops each part going live. Looked up once a request unless asked fresh.
     *
     * @return array<string, list<string>>
     */
    protected function missing(bool $fresh = false): array
    {
        if ($fresh || $this->missing === null) {
            $this->missing = app(ContractPublisher::class)->missing();
        }

        return $this->missing;
    }

    /**
     * The publish blockers beyond the rule parts (first publish: a product and a main admin).
     *
     * @return list<string>
     */
    protected function blockers(): array
    {
        return app(ContractPublisher::class)->blockers();
    }

    /** Where the “fix this” link for a part goes: the editor, at the group that holds the part. */
    protected function partFixUrl(string $part): string
    {
        return ContractEditor::getUrl(['contract' => $this->contract()->slug, 'group' => ContractGroup::forPart(ContractPartName::from($part))->value]);
    }

    /** Called once after a successful publish. */
    protected function afterPublished(): void {}
}
