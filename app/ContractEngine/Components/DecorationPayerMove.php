<?php

namespace App\ContractEngine\Components;

use App\ContractEngine\ContractParts;
use App\Enums\ContractPartName;
use App\Models\ContractPart;
use Lunar\Admin\Models\Staff;

/**
 * "The employer always pays for decoration" was a setting of the Embroidery block. It is a question about who pays, so it now lives in
 * Who pays (`employer_pays_decoration`). A contract that still holds the old answer in its Embroidery block gets it moved when a staff member who may edit
 * it opens the contract: the answer is written to Who pays and removed from Embroidery in one save through ContractParts::saveMany (the contract
 * lock, the permission check, the rules and the audit rows of a normal edit). It only touches the draft side (a published version keeps its own copy),
 * and does nothing the second time. A contract with no Who pays block yet is left as it is and tried again later.
 */
final class DecorationPayerMove
{
    public const OLD = 'employer_always_pays';

    public const NEW = 'employer_pays_decoration';

    public function __construct(private readonly ContractParts $parts, private readonly ContractBoards $boards) {}

    /** Does this contract hold an Embroidery block, so that the question is worth asking in Who pays? Reads the draft side of the contract in context. */
    public static function contractHasDecoration(): bool
    {
        $part = ContractPart::query()->where('part', ContractPartName::ProductsPrices->value)->first();

        return $part !== null && collect($part->blocks)->contains('type', 'decoration');
    }

    /** Is there an old answer still to move? Reads only. */
    public function pending(): bool
    {
        return $this->located($this->boards->stored()) !== null;
    }

    /**
     * @return bool whether an answer was moved
     */
    public function move(Staff $by): bool
    {
        // The tokens are read before the parts, so a change made by someone else in between makes the save refuse rather than be overwritten.
        $tokens = [
            ContractPartName::ProductsPrices->value => $this->parts->token(ContractPartName::ProductsPrices),
            ContractPartName::Payments->value => $this->parts->token(ContractPartName::Payments),
        ];
        $stored = $this->boards->stored();
        $found = $this->located($stored);

        if ($found === null) {
            return false;
        }

        [$decorationAt, $payerAt] = $found;
        $products = $stored[ContractPartName::ProductsPrices->value];
        $payments = $stored[ContractPartName::Payments->value];
        $answer = (bool) $products[$decorationAt]['data'][self::OLD];

        unset($products[$decorationAt]['data'][self::OLD]);
        $payments[$payerAt]['data'][self::NEW] = (bool) ($payments[$payerAt]['data'][self::NEW] ?? false) || $answer;

        $this->parts->saveMany([
            ContractPartName::ProductsPrices->value => [$products, $tokens[ContractPartName::ProductsPrices->value]],
            ContractPartName::Payments->value => [$payments, $tokens[ContractPartName::Payments->value]],
        ], [], $by);

        return true;
    }

    /**
     * Where the old answer and the Who pays block are, or null when there is nothing to move or nowhere to move it to.
     *
     * @param  array<string, list<array<string, mixed>>>  $stored
     * @return array{int, int}|null block positions: Embroidery in Products and prices, Who pays in Payments
     */
    private function located(array $stored): ?array
    {
        $decorationAt = array_search('decoration', array_column($stored[ContractPartName::ProductsPrices->value] ?? [], 'type'), true);
        $payerAt = array_search('who_pays', array_column($stored[ContractPartName::Payments->value] ?? [], 'type'), true);

        if ($decorationAt === false || $payerAt === false || ! array_key_exists(self::OLD, (array) $stored[ContractPartName::ProductsPrices->value][$decorationAt]['data'])) {
            return null;
        }

        return [$decorationAt, $payerAt];
    }
}
