<?php

namespace App\ContractEngine\Starts;

use App\ContractEngine\ContractRulesRefused;
use App\ContractEngine\Guided\GuidedContract;
use App\ContractEngine\StaffActor;
use App\Models\ContractTemplate;
use Illuminate\Support\Facades\DB;
use Lunar\Admin\Models\Staff;

/**
 * The starter templates: the four usual ways a contract is paid for, built from the guided questions' own answers (GuidedTree), so each one
 * is exactly what the guided assistant would make. Each is read from a throw-away contract that is rolled back, so no contract is left
 * behind. A template that already exists (kept or deleted) is never made again, so this is safe to run twice and never brings back one
 * that was deleted on purpose. A starter template can be renamed and deleted like any other.
 */
final class StarterTemplates
{
    /**
     * @var array<string, array<string, mixed>> template name => the answers to the guided questions
     */
    public const ANSWERS = [
        'Employer pays' => ['org' => 'one', 'who' => 'people', 'pays' => 'employer', 'appr' => 'none'],
        'Employee pays by card' => ['org' => 'one', 'who' => 'people', 'pays' => 'person'],
        'Allowance (items)' => ['org' => 'one', 'who' => 'people', 'pays' => 'allowance', 'unit' => ['items'], 'above' => 'card', 'diff' => 'same'],
        'Allowance (money)' => ['org' => 'one', 'who' => 'people', 'pays' => 'allowance', 'unit' => ['money'], 'above' => 'card', 'diff' => 'same'],
    ];

    public function __construct(private readonly GuidedContract $guided, private readonly StartingPoints $points, private readonly ContractTemplates $templates) {}

    /**
     * @return list<string> the names of the templates made now
     *
     * @throws ContractRulesRefused
     */
    public function seed(Staff $by): array
    {
        StaffActor::require($by, ContractTemplates::MANAGE);
        $made = [];

        foreach (self::ANSWERS as $name => $answers) {
            if (ContractTemplate::withTrashed()->where('name', $name)->exists()) {
                continue;
            }

            $this->templates->saveSetup($name, 'Starter template', $this->setupFor($name, $answers, $by), $by);
            $made[] = $name;
        }

        return $made;
    }

    /**
     * @param  array<string, mixed>  $answers
     * @return array<string, mixed>
     */
    private function setupFor(string $name, array $answers, Staff $by): array
    {
        $setup = null;

        try {
            DB::transaction(function () use ($name, $answers, $by, &$setup): void {
                $contract = $this->guided->build(['name' => 'Starter '.$name, ...$answers], $by);
                $setup = $this->points->capture($contract, $by, ContractTemplates::MANAGE);

                throw new StarterRolledBack;
            });
        } catch (StarterRolledBack) {
            // The throw-away contract is gone; only its setup is kept.
        }

        return $setup ?? throw new ContractRulesRefused('The starter template could not be built.');
    }
}
