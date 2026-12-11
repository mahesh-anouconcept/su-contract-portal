<?php

namespace App\Lunar\Staff;

use App\Lunar\Models\ProductVariant;
use App\Models\Contract;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use League\Csv\EscapeFormula;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class ContractPriceCsv
{
    private const COLUMNS = ['contract_id', 'sku', 'base_price', 'contract_price'];

    private const IMPORT_COLUMNS = ['contract_id', 'sku', 'contract_price'];

    // Some spreadsheet locales also recognise full-width formula markers.
    // Match the complete characters, so unrelated UTF-8 characters stay intact.
    private const ESCAPED_PREFIXES = [...EscapeFormula::FORMULA_STARTING_CHARS, ' ', "\n", "'", '＝', '＋', '－', '＠'];

    public const MAX_BYTES = 2_097_152;

    private const MAX_ROWS = 5_000;

    /**
     * The caller resolves SKUs against the saved catalogue of the same authorised contract.
     *
     * @return array<int, array{sku: string, price: ?int}>
     */
    public function read(Contract $contract, mixed $csv): array
    {
        Validator::make(['csv' => $csv], ['csv' => ['required', 'string']])->validate();

        if (! is_string($csv) || strlen($csv) > self::MAX_BYTES || ! mb_check_encoding($csv, 'UTF-8') || str_contains($csv, "\0")) {
            throw ValidationException::withMessages(['csv' => 'Choose a UTF-8 CSV file up to 2 MB.']);
        }

        $stream = fopen('php://temp', 'w+b');
        if ($stream === false) {
            throw new \RuntimeException('The price CSV could not be opened.');
        }

        try {
            fwrite($stream, str_starts_with($csv, "\xEF\xBB\xBF") ? substr($csv, 3) : $csv);
            rewind($stream);
            $header = fgetcsv($stream, escape: '');
            if ($header !== self::COLUMNS && $header !== self::IMPORT_COLUMNS) {
                throw ValidationException::withMessages(['file' => 'Use the exported CSV headers, or contract_id, sku, contract_price.']);
            }

            $rows = [];
            $row = 1;
            while (($values = fgetcsv($stream, escape: '')) !== false) {
                $row++;
                if ($values === [null]) {
                    continue;
                }
                if (count($rows) >= self::MAX_ROWS) {
                    throw ValidationException::withMessages(['file' => 'Import up to 5,000 rows at a time.']);
                }
                if (count($values) !== count($header)) {
                    throw ValidationException::withMessages(['file' => "CSV row {$row} has the wrong number of columns."]);
                }

                $fields = array_combine($header, $values);
                $sku = (string) $fields['sku'];
                // The four-column export protects formula-sensitive SKUs and leading apostrophes.
                if ($header === self::COLUMNS && str_starts_with($sku, "'") && Str::startsWith(substr($sku, 1), self::ESCAPED_PREFIXES)) {
                    $sku = substr($sku, 1);
                }

                $rows[$row] = ['contract_id' => $fields['contract_id'], 'sku' => $sku, 'contract_price' => $fields['contract_price']];
            }
        } finally {
            fclose($stream);
        }

        $validator = Validator::make(['rows' => $rows], [
            'rows' => ['required', 'array'],
            'rows.*.contract_id' => ['required', Rule::in([(string) $contract->getKey()])],
            'rows.*.sku' => ['required', 'string', 'max:255', 'distinct:strict'],
            'rows.*.contract_price' => ['nullable', 'string', ContractPriceGridInput::PRICE_RULE],
        ], [
            'rows.required' => 'The CSV must contain at least one variant.',
            'rows.*.contract_id.*' => 'CSV row :index must name the selected contract.',
            'rows.*.sku.*' => 'CSV row :index must have a unique SKU.',
            'rows.*.contract_price.regex' => 'CSV row :index must have an AUD price with up to two decimal places.',
        ]);
        $validator->validate();

        $prices = [];
        foreach ($rows as $index => $fields) {
            try {
                $prices[$index] = [
                    'sku' => $fields['sku'],
                    'price' => $fields['contract_price'] === '' ? null : ContractPriceGridInput::price($fields['contract_price']),
                ];
            } catch (ValidationException $invalid) {
                throw ValidationException::withMessages(['file' => "CSV row {$index}. ".$invalid->getMessage()]);
            }
        }

        return $prices;
    }

    /**
     * @param  iterable<ProductVariant>  $variants
     * @param  array<int, int>  $prices
     */
    public function download(Contract $contract, iterable $variants, array $prices): StreamedResponse
    {
        return response()->streamDownload(function () use ($contract, $variants, $prices): void {
            $stream = fopen('php://output', 'wb');
            if ($stream === false) {
                throw new \RuntimeException('The price CSV could not be created.');
            }

            try {
                fputcsv($stream, self::COLUMNS, escape: '');
                foreach ($variants as $variant) {
                    fputcsv($stream, array_map(self::escapeFormula(...), [
                        (string) $contract->getKey(),
                        (string) $variant->sku,
                        self::dollars($variant->basePriceCents()),
                        self::dollars($prices[$variant->id] ?? null),
                    ]), escape: '');
                }
            } finally {
                fclose($stream);
            }
        }, "contract-{$contract->getKey()}-prices.csv", ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private static function escapeFormula(string $value): string
    {
        return Str::startsWith($value, self::ESCAPED_PREFIXES) ? "'".$value : $value;
    }

    private static function dollars(?int $cents): string
    {
        return $cents === null ? '' : Cents::decimal($cents);
    }
}
