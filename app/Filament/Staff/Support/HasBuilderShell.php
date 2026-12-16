<?php

namespace App\Filament\Staff\Support;

use App\Auth\StaffContracts;
use App\ContractEngine\Components\ComponentCatalogue;
use App\ContractEngine\Components\ComponentLibrary;
use App\Filament\Staff\Pages\ComponentPage;
use App\Filament\Staff\Pages\ContractBlueprint;
use Filament\Facades\Filament;
use Lunar\Admin\Models\Staff;
use Illuminate\Auth\Access\AuthorizationException;
use App\Exceptions\Refusal;

/**
 * The secondary panel every Contract builder page shares: the contracts the person may build, and the library of components grouped by
 * stage. "COMPONENTS +" makes a new component in the library (it needs "Manage block library"); "CONTRACTS +" is a placeholder until BP2d.
 */
trait HasBuilderShell
{
    /**
     * @return array{title: string, contracts: list<array{name: string, slug: string, url: string}>, stages: list<array{name: string, items: list<array{name: string, slug: string, url: string}>}>, canCreateComponent: bool}
     */
    protected function shell(): array
    {
        $contracts = [];

        foreach (StaffContracts::query()->orderBy('name')->get(['id', 'name', 'slug']) as $contract) {
            $contracts[] = ['name' => (string) $contract->name, 'slug' => (string) $contract->slug, 'url' => ContractBlueprint::urlFor((string) $contract->slug)];
        }

        $stages = [];

        foreach (app(ComponentLibrary::class)->all() as $entry) {
            $stages[$entry['stage']]['name'] = $entry['stageName'];
            $stages[$entry['stage']]['items'][] = ['name' => $entry['name'], 'slug' => $entry['slug'], 'url' => ComponentPage::urlFor($entry['slug'])];
        }

        uksort($stages, fn (string $a, string $b): int => ComponentCatalogue::stageRank($a) <=> ComponentCatalogue::stageRank($b));

        return [
            'title' => 'Contract builder',
            'contracts' => $contracts,
            'stages' => array_values($stages),
            'canCreateComponent' => ContractBlueprint::permits(ComponentLibrary::PERMISSION),
        ];
    }

    /**
     * "COMPONENTS +": a new component of the library's own. Returns where to go next.
     *
     * @return array{ok: bool, message: string, url: string}
     */
    public function createComponent(string $name): array
    {
        $by = Filament::auth()->user();
        abort_unless($by instanceof Staff && ContractBlueprint::permits(ComponentLibrary::PERMISSION), 403);

        try {
            $block = app(ComponentLibrary::class)->create($name, $by);
        } catch (Refusal|AuthorizationException $refused) {
            return ['ok' => false, 'message' => $refused->getMessage(), 'url' => ''];
        }

        return ['ok' => true, 'message' => 'Created', 'url' => ComponentPage::urlFor($block->slug)];
    }
}
