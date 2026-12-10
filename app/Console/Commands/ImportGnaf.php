<?php

namespace App\Console\Commands;

use App\Enums\AustralianState;
use App\Support\AddressSuggestions;
use Illuminate\Console\Command;
use Illuminate\Console\ConfirmableTrait;
use Illuminate\Support\Facades\DB;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

/**
 * Loads G-NAF (the national address file, quarterly open data) into the suggestion tables.
 * Give it the folder the official "G-NAF Core... PSV" download was unzipped into. It reads, per
 * state, the LOCALITY, STREET_LOCALITY and ADDRESS_DETAIL files plus the street type and suffix
 * authority codes, streaming the large address files line by line and inserting in chunks.
 *
 * Only current, principal addresses are kept (retired and alias rows are skipped). Other
 * Territories (OT) are skipped: our address forms only offer the eight states and territories.
 * The reload runs in one transaction, so suggestions keep working from the old data until it
 * commits, and a failed import changes nothing.
 */
class ImportGnaf extends Command
{
    use ConfirmableTrait;

    protected $signature = 'gnaf:import {directory : Folder holding the unzipped G-NAF PSV files} {--chunk=1000 : Rows per insert} {--force : Run in production without asking}';

    protected $description = 'Load or refresh the G-NAF address suggestions from the official PSV files';

    public function handle(): int
    {
        if (! $this->confirmToProceed()) {
            return self::FAILURE;
        }

        $directory = (string) $this->argument('directory');
        $chunk = max(100, min(5000, (int) $this->option('chunk')));

        if (! is_dir($directory)) {
            $this->error('No such folder.');

            return self::FAILURE;
        }

        $files = $this->psvFiles($directory);
        $typesFile = $this->only($files, 'STREET_TYPE_AUT');

        if ($typesFile === null) {
            $this->error('The street type authority file (Authority_Code_STREET_TYPE_AUT_psv.psv) is missing.');

            return self::FAILURE;
        }

        $streetTypes = $this->authority($typesFile);
        $suffixFile = $this->only($files, 'STREET_SUFFIX_AUT');
        $suffixes = $suffixFile === null ? [] : $this->authority($suffixFile);

        $total = DB::transaction(function () use ($files, $streetTypes, $suffixes, $chunk): int {
            DB::table('gnaf_addresses')->delete();
            DB::table('gnaf_suburbs')->delete();
            DB::table('gnaf_street_types')->delete();

            foreach (array_chunk($streetTypes, $chunk, true) as $rows) {
                DB::table('gnaf_street_types')->insert(array_map(
                    fn (string $code, string $abbreviation): array => ['code' => $code, 'abbreviation' => $abbreviation],
                    array_keys($rows),
                    $rows,
                ));
            }

            $total = 0;

            foreach (AustralianState::cases() as $state) {
                $total += $this->importState($files, $state, $streetTypes, $suffixes, $chunk);
            }

            return $total;
        });

        $this->info("Imported {$total} addresses.");

        return $total === 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @param  list<string>  $files
     * @param  array<string, string>  $streetTypes
     * @param  array<string, string>  $suffixes
     */
    private function importState(array $files, AustralianState $state, array $streetTypes, array $suffixes, int $chunk): int
    {
        $prefix = $state->value.'_';
        $localityFile = $this->only($files, $prefix.'LOCALITY', true);
        $streetFile = $this->only($files, $prefix.'STREET_LOCALITY', true);
        $addressFile = $this->only($files, $prefix.'ADDRESS_DETAIL', true);

        if ($localityFile === null || $streetFile === null || $addressFile === null) {
            $this->warn("{$state->value}: files not found, skipped.");

            return 0;
        }

        $localities = [];
        foreach ($this->rows($localityFile) as $row) {
            if (($row['DATE_RETIRED'] ?? '') === '') {
                $localities[$row['LOCALITY_PID']] = $this->title($row['LOCALITY_NAME']);
            }
        }

        // Kept as one string per street, not an array, to hold a large state in memory.
        $streets = [];
        foreach ($this->rows($streetFile) as $row) {
            if (($row['DATE_RETIRED'] ?? '') === '') {
                $streets[$row['STREET_LOCALITY_PID']] = implode('|', [$row['STREET_NAME'], $row['STREET_TYPE_CODE'], $row['STREET_SUFFIX_CODE']]);
            }
        }

        $batch = [];
        $suburbs = [];
        $count = 0;

        foreach ($this->rows($addressFile) as $row) {
            $address = $this->address($row, $state, $localities, $streets, $suffixes);

            if ($address === null) {
                continue;
            }

            $address['search_key'] = AddressSuggestions::key(AddressSuggestions::oneLine($address), $streetTypes);
            $batch[] = $address;
            $suburbs[mb_strtoupper($address['suburb']).'|'.$address['postcode']] = true;

            if (count($batch) >= $chunk) {
                $count += $this->insert($batch);
            }
        }

        $count += $this->insert($batch);

        foreach (array_chunk(array_keys($suburbs), $chunk) as $keys) {
            DB::table('gnaf_suburbs')->insert(array_map(function (string $key) use ($state): array {
                [$name, $postcode] = explode('|', $key);

                return ['name' => $name, 'state' => $state->value, 'postcode' => $postcode];
            }, $keys));
        }

        $this->line("{$state->value}: {$count} addresses.");

        return $count;
    }

    /**
     * @param  array<string, string>  $row
     * @param  array<string, string>  $localities
     * @param  array<string, string>  $streets
     * @param  array<string, string>  $suffixes
     * @return array{gnaf_pid: string, line_one: string, suburb: string, state: string, postcode: string}|null
     */
    private function address(array $row, AustralianState $state, array $localities, array $streets, array $suffixes): ?array
    {
        $street = $streets[$row['STREET_LOCALITY_PID'] ?? ''] ?? null;
        $suburb = $localities[$row['LOCALITY_PID'] ?? ''] ?? null;
        $postcode = $row['POSTCODE'] ?? '';

        if (($row['DATE_RETIRED'] ?? '') !== '' || ($row['ALIAS_PRINCIPAL'] ?? 'P') !== 'P' || $street === null || $suburb === null
            || ! $state->hasPostcode($postcode)) {
            return null;
        }

        [$name, $type, $suffix] = explode('|', $street);
        $number = $this->part($row, 'NUMBER_FIRST');
        $last = $this->part($row, 'NUMBER_LAST');
        $flat = $this->part($row, 'FLAT_NUMBER');
        $lot = $this->part($row, 'LOT_NUMBER');

        $number = match (true) {
            $number !== '' && $last !== '' => "{$number}-{$last}",
            $number !== '' => $number,
            $lot !== '' => "Lot {$lot}",
            default => '',
        };

        if ($number === '') {
            return null;
        }

        $streetText = $this->title(trim($name.' '.$type.' '.($suffixes[$suffix] ?? $suffix)));
        $lineOne = ($flat !== '' ? "{$flat}/" : '').$number.' '.$streetText;

        return [
            'gnaf_pid' => $row['ADDRESS_DETAIL_PID'],
            'line_one' => mb_substr($lineOne, 0, 150),
            'suburb' => mb_substr($suburb, 0, 60),
            'state' => $state->value,
            'postcode' => $postcode,
        ];
    }

    /** @param  array<string, string>  $row */
    private function part(array $row, string $column): string
    {
        return ($row[$column.'_PREFIX'] ?? '').($row[$column] ?? '').($row[$column.'_SUFFIX'] ?? '');
    }

    /** @param  list<array<string, string>>  $batch */
    private function insert(array &$batch): int
    {
        $count = count($batch);

        if ($count > 0) {
            DB::table('gnaf_addresses')->insert($batch);
            $batch = [];
        }

        return $count;
    }

    /**
     * An authority code file as CODE => NAME.
     *
     * @return array<string, string>
     */
    private function authority(string $file): array
    {
        $codes = [];
        foreach ($this->rows($file) as $row) {
            $codes[mb_strtoupper($row['CODE'])] = mb_strtoupper($row['NAME']);
        }

        return $codes;
    }

    /**
     * Streams a pipe-separated file, keyed by its header row.
     *
     * @return \Generator<int, array<string, string>>
     */
    private function rows(string $file): \Generator
    {
        $handle = fopen($file, 'rb') ?: throw new RuntimeException("Can't open {$file}.");

        try {
            $header = fgets($handle);
            $columns = $header === false ? [] : array_map('trim', explode('|', trim($header, "\xEF\xBB\xBF\r\n")));

            while (($line = fgets($handle)) !== false) {
                $values = explode('|', rtrim($line, "\r\n"));

                if (count($values) === count($columns)) {
                    yield array_combine($columns, array_map('trim', $values));
                }
            }
        } finally {
            fclose($handle);
        }
    }

    /** @return list<string> */
    private function psvFiles(string $directory): array
    {
        $files = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            if (str_ends_with(strtolower($file->getFilename()), '_psv.psv')) {
                $files[] = $file->getPathname();
            }
        }
        sort($files);

        return $files;
    }

    /**
     * The one file whose name holds this table name, e.g. "NSW_LOCALITY" in NSW_LOCALITY_psv.psv.
     *
     * @param  list<string>  $files
     */
    private function only(array $files, string $table, bool $atStart = false): ?string
    {
        foreach ($files as $file) {
            $name = strtoupper(basename($file));

            if ($atStart ? str_starts_with($name, $table.'_PSV') : str_contains($name, '_'.$table.'_PSV')) {
                return $file;
            }
        }

        return null;
    }

    private function title(string $text): string
    {
        return mb_convert_case(mb_strtolower($text), MB_CASE_TITLE);
    }
}
