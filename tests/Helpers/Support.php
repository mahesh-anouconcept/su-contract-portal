<?php

use App\Models\Contract;
use App\Support\ContractContext;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

/**
 * Every PHP file under the given project folders, as relative path => contents.
 *
 * @param  list<string>  $dirs
 * @return array<string, string>
 */
function projectPhpFiles(array $dirs): array
{
    $root = dirname(__DIR__, 2);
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
 * A fake credential, built at run time so the source holds no literal that looks like a key
 * (secret scanners flag those). The same prefix and tag always give the same value.
 */
function fakeKey(string $prefix, string $tag = 'x'): string
{
    return $prefix.'_'.substr(hash('sha256', $prefix.'|'.$tag), 0, 24);
}

function usePanel(string $id): void
{
    Filament::setCurrentPanel(Filament::getPanel($id));
}

/** The breach check is a network call: answer "not found in any breach" for every password. */
function fakeBreachCheck(): void
{
    Http::fake(['api.pwnedpasswords.com/*' => Http::response('')]);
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

/**
 * Submits a table action straight to the server, the way a crafted Livewire request would, even
 * when the screen hides it from this person, and asserts the server refused to mount it (so its
 * code never ran) and sent no success message.
 */
function assertTableActionRefused(string $page, string $name, Model $record, array $data = []): void
{
    $component = Livewire::test($page)
        ->call('mountAction', $name, [], ['table' => true, 'recordKey' => (string) $record->getKey()]);

    expect($component->instance()->mountedActions)->toBe([]);

    $component->set('mountedActions.0.data', $data)->call('callMountedAction');
    expect(session('filament.notifications'))->toBeNull();
}

/** The same for a page's header action. */
function assertHeaderActionRefused(string $page, string $name, array $data = []): void
{
    $component = Livewire::test($page)->call('mountAction', $name);

    expect($component->instance()->mountedActions)->toBe([]);

    $component->set('mountedActions.0.data', $data)->call('callMountedAction');
    expect(session('filament.notifications'))->toBeNull();
}

/** Whether the database refuses $statement (run in its own savepoint, so the test transaction survives). */
function dbRefuses(Closure $statement): bool
{
    try {
        DB::transaction($statement);
    } catch (Throwable) {
        return true;
    }

    return false;
}
