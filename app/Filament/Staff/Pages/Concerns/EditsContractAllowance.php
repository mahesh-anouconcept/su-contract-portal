<?php

namespace App\Filament\Staff\Pages\Concerns;

use App\Allowances\AllowanceRefused;
use App\Allowances\AllowanceRules;
use App\Lunar\Models\ContractProduct;
use App\Lunar\Staff\ContractProductGroups;
use App\Lunar\Staff\Cents;
use App\Models\Account;
use App\Models\AllowanceGroup;
use App\Models\AllowanceRule;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\View;

/**
 * The Allowance step: whether the contract gives items, money, both or none, and for each of the contract's product groups (items) and for
 * money, who gets how much, matched on the contract's own staff lists (job title, department, site, employment type). Rows are saved through
 * AllowanceRules (permission, contract and ownership checks, the tie check, the audit rows), money in integer cents parsed on the server.
 * The period (months or "No reset") is the contract's Allowance card, saved with the step. The host uses EditsContractDetails.
 */
trait EditsContractAllowance
{
    /** The key of the Allowance step. */
    private const ALLOWANCE_STEP = 'allowance';

    /** The state path of the step's own inputs. */
    private const ALLOWANCE_STATE = 'allowance_setup';

    private const MODES = ['none' => 'No allowance', 'items' => 'Items', 'money' => 'Money', 'both' => 'Items and money'];

    private const DIMENSIONS = ['' => 'Everyone', 'job_role' => 'Job title', 'department' => 'Department', 'account_id' => 'Site or branch', 'employment_type' => 'Employment type'];

    private const KINDS = [AllowanceRule::REPLACEMENT => 'Each period', AllowanceRule::STARTER => 'Starter'];

    /** @return list<Component> */
    private function allowanceSections(): array
    {
        $sections = [View::make('filament.staff.contract-builder.details-label')->viewData(['label' => 'Allowance', 'tip' => 'Choose whether people get items, money, both or nothing. Then say who gets how much. The period is below.', 'required' => false])];
        $sections[] = Select::make('mode')->label('People get')->options(self::MODES)->default('none')->live()->selectablePlaceholder(false);

        foreach ($this->productGroupList() as $group) {
            $sections[] = Group::make([
                View::make('filament.staff.contract-builder.details-subheading')->viewData(['title' => $group['name'], 'tip' => 'How many '.$group['name'].' each person gets, by who they are. The most specific rule wins. Two equally specific rules that could both apply block go live.']),
                $this->rulesRepeater('g'.$group['id'], false),
            ])->visible(fn ($get): bool => in_array($get('mode'), ['items', 'both'], true) && $group['products'] > 0);
        }

        $sections[] = Group::make([
            View::make('filament.staff.contract-builder.details-subheading')->viewData(['title' => 'Money', 'tip' => 'The most each person may spend, in dollars with GST included, by who they are. It covers every product.']),
            $this->rulesRepeater('money', true),
        ])->visible(fn ($get): bool => in_array($get('mode'), ['money', 'both'], true));

        return [Group::make($sections)->statePath(self::ALLOWANCE_STATE)->id('details-allowance')];
    }

    private function rulesRepeater(string $name, bool $money): Repeater
    {
        return Repeater::make($name)->hiddenLabel()->addActionLabel('Add a rule')->defaultItems(0)->columns(['default' => 1, 'md' => 4])->schema([
            Select::make('kind')->label('When')->options(self::KINDS)->default(AllowanceRule::REPLACEMENT)->required()->selectablePlaceholder(false),
            Select::make('dimension')->label('Who')->options(self::DIMENSIONS)->default('')->live()->selectablePlaceholder(false),
            Select::make('value')->label('Is')->options(fn ($get): array => $this->valueOptions((string) $get('dimension')))->visible(fn ($get): bool => (string) $get('dimension') !== '')->required(fn ($get): bool => (string) $get('dimension') !== ''),
            $money
                ? TextInput::make('amount')->label('Dollars')->prefix('$')->inputMode('decimal')->placeholder('250.00')->required()
                : TextInput::make('quantity')->label('Gets (items)')->integer()->minValue(0)->maxValue(999)->required(),
        ]);
    }

    /** @return array<string, string> the contract's own list for one dimension */
    private function valueOptions(string $dimension): array
    {
        if ($dimension === 'account_id') {
            return Account::query()->orderBy('name')->pluck('name', 'id')->mapWithKeys(fn (mixed $name, mixed $id): array => [(string) $id => (string) $name])->all();
        }

        $list = ['job_role' => 'job_titles', 'department' => 'departments', 'employment_type' => 'employment_types'][$dimension] ?? null;
        $values = $list === null ? [] : (array) ($this->storedBlocks()['staff_details']['data'][$list] ?? []);

        return array_combine($values, $values) ?: [];
    }

    /** @return list<array{id: int, name: string, products: int}> the contract's product groups */
    private function productGroupList(): array
    {
        return self::permits('ViewAny:ContractCatalogue') ? array_map(fn (array $group): array => ['id' => $group['id'], 'name' => $group['name'], 'products' => $group['products']], app(ContractProductGroups::class)->all($this->openContract())) : [];
    }

    /** What the step's inputs hold now, from the stored allowance groups and rules. @return array<string, mixed> */
    private function allowanceState(): array
    {
        $groups = AllowanceGroup::query()->with('rules')->orderBy('id')->get();
        $rowsOf = fn (AllowanceGroup $group): array => $group->rules->sortBy('id')->map(function (AllowanceRule $rule) use ($group): array {
            $dimension = collect(['job_role', 'department', 'employment_type', 'account_id'])->first(fn (string $name): bool => $rule->getAttribute($name) !== null) ?? '';

            return ['kind' => $rule->kind, 'dimension' => $dimension, 'value' => $dimension === '' ? null : (string) $rule->getAttribute($dimension), ...($group->isMoney() ? ['amount' => Cents::decimal((int) $rule->amount_cents)] : ['quantity' => $rule->quantity])];
        })->values()->all();
        $state = ['mode' => 'none'];
        $items = false;

        foreach ($this->productGroupList() as $group) {
            $match = $groups->first(fn (AllowanceGroup $stored): bool => ! $stored->isMoney() && mb_strtolower($stored->name) === mb_strtolower($group['name']));
            $rows = $match === null ? [] : $rowsOf($match);
            $state['g'.$group['id']] = $rows;
            $items = $items || $rows !== [];
        }

        $money = $groups->first(fn (AllowanceGroup $stored): bool => $stored->isMoney());
        $moneyRows = $money === null ? [] : $rowsOf($money);
        $state['money'] = $moneyRows;
        $state['mode'] = match (true) {
            $items && $moneyRows !== [] => 'both',
            $items => 'items',
            $moneyRows !== [] => 'money',
            default => 'none',
        };

        return $state;
    }

    /**
     * Saves the step: the product groups become items allowance groups (with their products), and the rows become rules. A mode that
     * leaves a kind out empties that kind's rules. A refusal (a tie between two rules, a site that is not this contract's) changes nothing
     * of that group and is shown by the caller.
     */
    private function storeAllowance(): void
    {
        $raw = (array) ($this->getSchema('form')?->getRawState()[self::ALLOWANCE_STATE] ?? []);
        $mode = (string) ($raw['mode'] ?? 'none');
        abort_unless(array_key_exists($mode, self::MODES), 422);
        $rules = app(AllowanceRules::class);
        $by = $this->staff();
        $stored = AllowanceGroup::query()->orderBy('id')->get();
        $wantItems = in_array($mode, ['items', 'both'], true);
        $wantMoney = in_array($mode, ['money', 'both'], true);

        foreach ($this->productGroupList() as $group) {
            $match = $stored->first(fn (AllowanceGroup $row): bool => ! $row->isMoney() && mb_strtolower($row->name) === mb_strtolower($group['name']));
            $rows = $wantItems ? array_values((array) ($raw['g'.$group['id']] ?? [])) : [];

            if ($match === null && $rows === []) {
                continue;
            }

            $products = ContractProduct::query()->where('contract_product_group_id', $group['id'])->pluck('product_id')->map(fn (mixed $id): int => (int) $id)->all();
            $saved = $rules->saveGroup($match, $group['name'], $products, $by, AllowanceGroup::ITEMS);
            $rules->saveRules($saved, array_map(fn (array $row): array => $this->ruleFrom($row, false), $rows), $by);
        }

        $money = $stored->first(fn (AllowanceGroup $row): bool => $row->isMoney());
        $rows = $wantMoney ? array_values((array) ($raw['money'] ?? [])) : [];

        if ($money !== null || $rows !== []) {
            $saved = $money ?? $rules->saveGroup(null, 'Spending limit', [], $by, AllowanceGroup::MONEY);
            $rules->saveRules($saved, array_map(fn (array $row): array => $this->ruleFrom($row, true), $rows), $by);
        }

        $state = (array) $this->getSchema('form')?->getRawState();
        $state[self::ALLOWANCE_STATE] = $this->allowanceState();
        $this->getSchema('form')?->fill($state);
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function ruleFrom(array $row, bool $money): array
    {
        $rule = ['kind' => (string) ($row['kind'] ?? '')];
        $dimension = (string) ($row['dimension'] ?? '');
        $value = $row['value'] ?? null;

        if ($dimension !== '') {
            array_key_exists($dimension, self::DIMENSIONS) && filled($value) || throw new AllowanceRefused('Choose who each rule is for.');
            $rule[$dimension] = $value;
        }

        if ($money) {
            try {
                $rule['amount_cents'] = Cents::fromDollars((string) ($row['amount'] ?? ''));
            } catch (\InvalidArgumentException) {
                throw new AllowanceRefused('Enter each amount in dollars, like 250.00.');
            }
        } else {
            $rule['quantity'] = $row['quantity'] ?? null;
        }

        return $rule;
    }

}
