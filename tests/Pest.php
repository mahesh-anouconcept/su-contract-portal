<?php

use App\Auth\StaffRoles;
use App\Models\Contract;
use App\Support\ContractContext;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthentication;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Lunar\Admin\Models\Staff;
use PragmaRX\Google2FAQRCode\Google2FA;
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
 * An activated staff member with app MFA enrolled (unless $mfa is false), holding the given staff
 * roles. The default "Order desk" template has no permissions: panel access and nothing else.
 *
 * @param  array<string, mixed>  $attributes
 * @param  list<string>  $roles
 */
function staffMember(array $attributes = [], bool $mfa = true, array $roles = ['Order desk']): Staff
{
    $staff = Staff::factory()->make(['password' => 'correct horse battery staple']);
    $staff->forceFill([
        'activated_at' => now(),
        'remember_token' => null, // remember-me is off, so no staff record holds one
        'app_authentication_secret' => $mfa ? app(Google2FA::class)->generateSecretKey(16) : null,
        ...$attributes,
    ])->save();

    if ($roles !== []) {
        app(StaffRoles::class)->seedRoles();
        app(StaffRoles::class)->assignFromConsole($staff, $roles);
    }

    return $staff;
}

/** A TOTP code for the principal's secret, $steps time steps ahead (each step is 30 seconds). */
function totp(HasAppAuthentication $principal, int $steps = 0): string
{
    $google2fa = app(Google2FA::class);

    return $google2fa->oathTotp((string) $principal->getAppAuthenticationSecret(), $google2fa->getTimestamp() + $steps);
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
