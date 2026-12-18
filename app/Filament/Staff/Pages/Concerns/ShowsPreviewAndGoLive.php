<?php

namespace App\Filament\Staff\Pages\Concerns;

use App\ContractEngine\ContractParts;
use App\ContractEngine\ContractPreview;
use App\ContractEngine\ContractPublisher;
use App\ContractEngine\ContractRulesRefused;
use App\ContractEngine\ContractVersions;
use App\ContractEngine\TimeWindows;
use App\Enums\AllowanceMode;
use App\Enums\ContractStatus;
use App\Filament\Outcome;
use App\Filament\Staff\Pages\ContractBlueprint;
use Carbon\CarbonImmutable;

/**
 * The Preview and Go live screens of the contract page. Preview shows what a person in a role would see, read from the draft by
 * ContractPreview. Go live lists what is still needed (the Go live check, the same reasons as the Details steps), and its button calls the
 * real ContractPublisher, which checks the permission, the parts and the start date again on the server; the page only shows and asks.
 * The host has `tab`, `contract()`, `enterContract()`, `staff()`, `permits()`, `requiredActions()`, `unpricedProducts()` and `PublishesContract`.
 */
trait ShowsPreviewAndGoLive
{
    /** The orders-open date as typed (DD/MM/YYYY, Sydney). */
    public string $liveOn = '';

    /** Sets the Go live date to today (Sydney) and reads the part state the person is looking at, so a later change is caught. */
    protected function openPreviewAndGoLive(): void
    {
        $this->liveOn = now(TimeWindows::ZONE)->format('d/m/Y');

        if ($this->tab === ContractBlueprint::GOLIVE) {
            $this->publishSeen = app(ContractParts::class)->stateToken();
        }
    }

    /**
     * @return array{roles: list<array{key: string, label: string, url: string, on: bool}>, title: string, lines: list<string>}
     */
    protected function previewView(): array
    {
        $role = (string) request()->query('as', ContractPreview::STAFF);
        $role = isset(ContractPreview::ROLES[$role]) ? $role : ContractPreview::STAFF;
        $slug = (string) $this->contract()->slug;
        $roles = [];

        foreach (ContractPreview::ROLES as $key => $label) {
            $roles[] = ['key' => $key, 'label' => $label, 'url' => ContractBlueprint::getUrl(['contract' => $slug, 'tab' => ContractBlueprint::PREVIEW, 'as' => $key]), 'on' => $key === $role];
        }

        $shown = app(ContractPreview::class)->as($role, self::permits('ViewAny:ContractCatalogue'), ContractBlueprint::canSeePeople());

        return ['roles' => $roles, 'title' => $shown['title'], 'lines' => $shown['lines']];
    }

    /**
     * What still stops Go live, as "Field group: what to do": the Go live check, then products that have no price. Empty when ready.
     *
     * @return list<array{text: string, url: string|null}>
     */
    protected function goLiveNeeds(): array
    {
        $needs = array_map(fn (array $item): array => ['text' => $item['group'].': '.$item['text'], 'url' => $item['url']], $this->requiredActions());
        $unpriced = $this->unpricedProducts();

        $unpriced > 0 && $needs[] = ['text' => 'Products and prices: set a price for '.$unpriced.($unpriced === 1 ? ' product' : ' products'), 'url' => ContractBlueprint::getUrl(['contract' => $this->contract()->slug, 'tab' => ContractBlueprint::DETAILS, 'step' => 'products'])];

        return $needs;
    }

    /**
     * @return array{needs: list<array{text: string, url: string|null}>, canPublish: bool, canSee: bool}
     */
    protected function goLiveView(): array
    {
        $needs = $this->goLiveNeeds();
        $may = self::permits(ContractVersions::PUBLISH_PERMISSION) && $this->contract()->status === ContractStatus::Draft;

        return ['needs' => $needs, 'canPublish' => $may && $needs === [], 'canSee' => $may];
    }

    /**
     * The Go live button. Refused unless the person may publish a draft and nothing is still needed; the publisher then checks everything
     * again (permission, parts, start date, someone else's change) and starts the version on the chosen Sydney date.
     */
    public function publishNow(): void
    {
        abort_unless(self::permits(ContractVersions::PUBLISH_PERMISSION), 403);
        $this->enterContract();
        abort_unless($this->contract()->status === ContractStatus::Draft, 403);

        if ($this->goLiveNeeds() !== []) {
            Outcome::run(fn () => throw new ContractRulesRefused('Finish everything listed under Still needed first.'), '');

            return;
        }

        try {
            $date = CarbonImmutable::createFromFormat('!d/m/Y', trim($this->liveOn), TimeWindows::ZONE);
        } catch (\Throwable) {
            $date = false;
        }

        $errors = CarbonImmutable::getLastErrors();

        $published = Outcome::run(function () use ($date, $errors): void {
            if ($date === false || (is_array($errors) && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
                throw new ContractRulesRefused('Write the date as DD/MM/YYYY, for example 05/01/2027.');
            }

            app(ContractPublisher::class)->publish($date->format('Y-m-d'), AllowanceMode::NextReset, $this->staff(), $this->publishSeen);
        }, 'Contract published');

        if ($published) {
            $this->redirect(ContractBlueprint::tabUrl((string) $this->contract()->slug, ContractBlueprint::DETAILS));
        }
    }
}
