<?php

use App\Models\Contract;
use App\Support\ContractContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

/**
 * Every PHP file under the given project folders, as relative path => contents.
 *
 * @param  list<string>  $dirs
 * @return array<string, string>
 */
function projectPhpFiles(array $dirs): array
{
    $root = dirname(__DIR__);
    $files = [];

    foreach ($dirs as $dir) {
        if (! is_dir("$root/$dir")) {
            continue;
        }
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/$dir", FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file->getExtension() === 'php' && ! str_contains($file->getPathname(), '/bootstrap/cache/')) {
                $files[substr($file->getPathname(), strlen($root) + 1)] = (string) file_get_contents($file->getPathname());
            }
        }
    }

    return $files;
}

/**
 * Run a callback inside a contract.
 *
 * @template T
 *
 * @param  Closure(): T  $callback
 * @return T
 */
function inContract(Contract $contract, Closure $callback): mixed
{
    return app(ContractContext::class)->run($contract, $callback);
}
