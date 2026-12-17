<?php

namespace App\ContractEngine\Starts;

use App\ContractEngine\ContractRulesRefused;
use App\ContractEngine\NewContract;
use App\ContractEngine\StaffActor;
use App\Models\Contract;
use App\Models\ContractTemplate;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Lunar\Admin\Models\Staff;

/**
 * Templates: saved starting points (StartingPoints) that staff keep, rename, delete and restore. Every write re-reads the permission
 * (MANAGE), and saving a template also needs the person to be allowed to see the contract it comes from. A template holds no client data.
 * Starting from one needs only the permission to create a contract.
 */
final class ContractTemplates
{
    public const MANAGE = 'Manage:ContractTemplate';

    public function __construct(private readonly StartingPoints $points) {}

    /**
     * @throws ContractRulesRefused
     */
    public function save(Contract $source, string $name, Staff $by): ContractTemplate
    {
        $actor = StaffActor::require($by, self::MANAGE);
        $name = self::cleanName($name);
        $setup = $this->points->capture($source, $actor, self::MANAGE);

        return $this->writing(function () use ($source, $name, $setup, $actor): ContractTemplate {
            $template = new ContractTemplate(['name' => $name]);
            $template->forceFill(['source_contract_id' => $source->getKey(), 'source_contract_name' => $source->name, 'created_by' => $actor->getKey(), 'setup' => $setup])->save();

            return $template;
        });
    }

    /**
     * Keeps a setup that was read from a throw-away contract (the starter templates). It belongs to no contract.
     *
     * @param  array<string, mixed>  $setup
     *
     * @throws ContractRulesRefused
     */
    public function saveSetup(string $name, string $sourceName, array $setup, Staff $by): ContractTemplate
    {
        $actor = StaffActor::require($by, self::MANAGE);
        $name = self::cleanName($name);

        return $this->writing(function () use ($name, $sourceName, $setup, $actor): ContractTemplate {
            $template = new ContractTemplate(['name' => $name]);
            $template->forceFill(['source_contract_id' => null, 'source_contract_name' => $sourceName, 'created_by' => $actor->getKey(), 'setup' => $setup])->save();

            return $template;
        });
    }

    /**
     * @throws ContractRulesRefused
     */
    public function rename(int $id, string $name, Staff $by): ContractTemplate
    {
        StaffActor::require($by, self::MANAGE);
        $name = self::cleanName($name);

        return $this->writing(function () use ($id, $name): ContractTemplate {
            $template = ContractTemplate::query()->lockForUpdate()->find($id) ?? throw new ContractRulesRefused('That template is not there any more.');
            $template->name = $name;
            $template->save();

            return $template;
        });
    }

    /**
     * @throws ContractRulesRefused
     */
    public function delete(int $id, Staff $by): void
    {
        StaffActor::require($by, self::MANAGE);
        DB::transaction(function () use ($id): void {
            (ContractTemplate::query()->lockForUpdate()->find($id) ?? throw new ContractRulesRefused('That template is not there any more.'))->delete();
        });
    }

    /**
     * @throws ContractRulesRefused when another template now has the name
     */
    public function restore(int $id, Staff $by): ContractTemplate
    {
        StaffActor::require($by, self::MANAGE);

        return $this->writing(function () use ($id): ContractTemplate {
            $template = ContractTemplate::onlyTrashed()->lockForUpdate()->find($id) ?? throw new ContractRulesRefused('That template is not in the deleted list.');
            $template->restore();

            return $template;
        });
    }

    /**
     * A new draft from a template, as Copy another contract makes one. Needs the permission to create a contract, not to manage templates.
     *
     * @param  array{name: string, email: string}|null  $contact  the main contact (GuidedTree::contact())
     *
     * @throws ContractRulesRefused
     */
    public function start(int $id, string $clientName, Staff $by, ?array $contact = null): Contract
    {
        $template = ContractTemplate::query()->find($id) ?? throw new ContractRulesRefused('Choose a template from the list.');

        return $this->points->build($template->setup, $clientName, $by, $contact);
    }

    private static function cleanName(string $name): string
    {
        $name = NewContract::cleanName($name);

        if ($name === '' || mb_strlen($name) > 100) {
            throw new ContractRulesRefused('Enter a template name of up to 100 characters.');
        }

        return $name;
    }

    /**
     * @template T
     *
     * @param  \Closure(): T  $write
     * @return T
     *
     * @throws ContractRulesRefused
     */
    private function writing(\Closure $write): mixed
    {
        try {
            return DB::transaction($write);
        } catch (UniqueConstraintViolationException) {
            throw new ContractRulesRefused('A template with this name already exists. Use a different name.');
        }
    }
}
