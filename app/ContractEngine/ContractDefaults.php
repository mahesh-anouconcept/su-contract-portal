<?php

namespace App\ContractEngine;

use App\Auth\StaffContractGrants;
use App\Enums\ContractPartName;
use App\Enums\ContractStatus;
use App\Models\Contract;
use App\Models\ContractPart;
use App\Support\ContractContext;
use Illuminate\Support\Facades\DB;
use Lunar\Admin\Models\Staff;

/**
 * What a new contract starts with, so staff adjust settings rather than build from empty (spec section 4). CB1 covers the
 * Client and Invoicing groups; the later groups extend this. Required items that staff must supply (the contact, the invoice
 * recipient and the payment terms) start empty, so Review and publish lists them.
 */
final class ContractDefaults
{
    public function __construct(private readonly ContractContext $context) {}

    /**
     * Makes a draft contract with its head office, its defaults and (for a limited staff member) the grant to open it, in one
     * transaction, so a contract never exists without them. The caller has already checked the right to create it.
     *
     * @throws ContractRulesRefused when the label is empty or taken
     */
    public function create(string $label, string $legalName, ?Staff $by): Contract
    {
        return DB::transaction(function () use ($label, $legalName, $by): Contract {
            $contract = new Contract(['name' => app(ContractLabel::class)->check($label), 'status' => ContractStatus::Draft]);
            $contract->forceFill(['client_name' => $legalName])->save();
            app(AccountTree::class)->createHeadOffice($contract);
            $this->seed($contract, $legalName);

            if ($by !== null) {
                app(StaffContractGrants::class)->grantToCreator($contract, $by);
            }

            return $contract;
        });
    }

    /** The caller has already checked the right to create the contract. */
    public function seed(Contract $contract, string $legalName): void
    {
        $this->context->run($contract, function () use ($legalName): void {
            $this->part(ContractPartName::BasicInfo, [
                ['type' => 'client_details', 'data' => ['client_name' => $legalName]],
                ['type' => 'contract_dates', 'data' => ['ends_on' => null]],
                ['type' => 'help_contact', 'data' => ['use_business_details' => true]],
            ]);
            $this->part(ContractPartName::Invoices, [
                ['type' => 'invoice_schedule', 'data' => ['billing_cycle_days' => 30]],
            ]);
        });
    }

    /** @param  list<array{type: string, data: array<string, mixed>}>  $blocks */
    private function part(ContractPartName $name, array $blocks): void
    {
        $part = new ContractPart;
        $part->forceFill(['part' => $name, 'blocks' => $blocks])->save();
    }
}
