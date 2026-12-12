<?php

namespace App\Models;

use App\Auth\ActingOnBehalf;
use App\Auth\PanelAccess;
use App\Models\Concerns\AuditedWrites;
use Database\Factories\UserFactory;
use Filament\Auth\MultiFactor\App\Concerns\InteractsWithAppAuthentication;
use Filament\Auth\MultiFactor\App\Concerns\InteractsWithAppAuthenticationRecovery;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthentication;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthenticationRecovery;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use OwenIt\Auditing\Auditable;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

/**
 * A client admin or client user (the `web` guard). Every change is audited; credentials never are.
 */
#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable implements AuditableContract, FilamentUser, HasAppAuthentication, HasAppAuthenticationRecovery
{
    use Auditable;
    use AuditedWrites;

    /** @use HasFactory<UserFactory> */
    use HasFactory;

    use InteractsWithAppAuthentication;
    use InteractsWithAppAuthenticationRecovery;
    use Notifiable;

    /** Credentials: never stored in an audit row, only marked as changed. */
    public const SECRETS = ['password', 'remember_token', 'app_authentication_secret', 'app_authentication_recovery_codes'];

    /** @var list<string> */
    protected $auditExclude = self::SECRETS;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    protected static function booted(): void
    {
        // Credentials and the person's own agreement are theirs alone (R7): refused while a staff member acts for them.
        static::saving(function (User $person): void {
            if ($person->exists && $person->isDirty(['password', 'email', 'app_authentication_secret', 'app_authentication_recovery_codes', 'terms_accepted_at', 'terms_version', 'remember_token'])) {
                ActingOnBehalf::refuseWhileActing('Changing a person’s password, email, authenticator, recovery codes or terms acceptance');
            }
        });
    }

    /** Deny by default: PanelAccess decides (activated, active membership, open contract). */
    public function canAccessPanel(Panel $panel): bool
    {
        return PanelAccess::allows($this, $panel);
    }

    /**
     * A changed credential is recorded as "[changed]", never its value or hash.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function transformAudit(array $data): array
    {
        if (($data['event'] ?? null) === 'updated') {
            foreach (self::SECRETS as $secret) {
                if ($this->wasChanged($secret)) {
                    $data['new_values'][$secret] = '[changed]';
                }
            }
        }

        return $data;
    }
}
