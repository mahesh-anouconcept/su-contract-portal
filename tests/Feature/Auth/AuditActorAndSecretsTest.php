<?php

use App\Lunar\Models\CustomerGroup;
use App\Models\Account;
use App\Models\Audit;
use App\Models\Contract;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

it('audits client user changes, with secrets never stored', function () {
    $user = User::factory()->create(['name' => 'Before']);
    $user->update(['name' => 'After']);

    $provider = Filament::getPanel('portal')->getMultiFactorAuthenticationProviders()['app'];
    $user->forceFill(['password' => 'another long passphrase', 'remember_token' => 'remember-me-token'])->save();
    $user->saveAppAuthenticationSecret('JBSWY3DPEHPK3PXP');
    $provider->saveRecoveryCodes($user, ['recovery-code-one']);
    $user->refresh();

    $audits = DB::table('audits')->where('auditable_type', $user->getMorphClass())->where('auditable_id', $user->id)->orderBy('id')->get();
    $stored = $audits->map(fn (object $audit) => $audit->old_values.$audit->new_values)->implode('|');

    expect($audits->pluck('event')->all())->toBe(['created', 'updated', 'updated', 'updated', 'updated'])
        ->and(json_decode($audits[1]->new_values, true))->toBe(['name' => 'After'])
        ->and(json_decode($audits[2]->new_values, true))->toBe(['password' => '[changed]', 'remember_token' => '[changed]'])
        ->and($stored)->not->toContain($user->password)
        ->and($stored)->not->toContain('remember-me-token')
        ->and($stored)->not->toContain('JBSWY3DPEHPK3PXP')
        ->and($stored)->not->toContain('recovery-code-one')
        ->and($stored)->not->toContain((string) $user->getRawOriginal('app_authentication_secret'))
        ->and($stored)->not->toContain((string) $user->getRawOriginal('app_authentication_recovery_codes'));
});

it('rolls back a client user change when its audit row cannot be written', function () {
    $user = User::factory()->create(['name' => 'Before']);
    Audit::creating(fn () => throw new RuntimeException('audit unavailable'));

    expect(fn () => $user->update(['name' => 'After']))->toThrow(RuntimeException::class);
    expect(User::findOrFail($user->id)->name)->toBe('Before');
});

it('never writes staff secrets to the Lunar activity log', function () {
    $staff = staffMember();
    $staff->forceFill(['password' => 'another long passphrase', 'remember_token' => 'remember-me-token'])->save();
    $provider = Filament::getPanel('lunar')->getMultiFactorAuthenticationProviders()['app'];
    $provider->saveRecoveryCodes($staff, ['recovery-code-one']);

    $logged = DB::table('activity_log')->where('subject_type', 'staff')->pluck('properties')->implode('|');

    expect($logged)->not->toContain('password')
        ->and($logged)->not->toContain('remember_token')
        ->and($logged)->not->toContain('app_authentication');
});

it('records the actor of the guard the entry point uses, even when the session holds both identities', function () {
    $contract = Contract::factory()->create();
    $user = User::factory()->create();
    $staff = staffMember();
    $this->actingAs($staff, 'staff');
    $this->actingAs($user, 'web');

    Auth::shouldUse('web');
    $top = inContract($contract, fn () => Account::factory()->create(['name' => 'From the client side']));
    Auth::shouldUse('staff');
    inContract($contract, fn () => Account::factory()->create(['name' => 'From the staff panel', 'parent_id' => $top->id]));

    $actors = DB::table('audits')->where('auditable_type', Account::class)->orderBy('id')->get(['user_type', 'user_id']);
    expect($actors[0]->user_type)->toBe($user->getMorphClass())
        ->and((int) $actors[0]->user_id)->toBe($user->id)
        ->and($actors[1]->user_type)->toBe('staff')
        ->and((int) $actors[1]->user_id)->toBe($staff->id);
});

it('switches the entry guard to staff for staff panel requests', function () {
    $this->actingAs(staffMember(), 'staff');
    $this->actingAs(User::factory()->create(), 'web');

    $this->get('/admin/dashboard')->assertOk();

    expect(Auth::getDefaultDriver())->toBe('staff');
});

it('records the client actor for contract catalogue writes on a client entry point, not the signed-in staff', function () {
    $contract = Contract::factory()->create();
    $user = User::factory()->create();
    $this->actingAs(staffMember(), 'staff');
    $this->actingAs($user, 'web');
    Auth::shouldUse('web');

    $group = inContract($contract, fn () => CustomerGroup::query()->sole());
    inContract($contract, fn () => tap($group, fn ($g) => $g->name = 'Renamed')->save());

    $audit = DB::table('audits')->where('auditable_type', $group->getMorphClass())->where('event', 'updated')->sole();
    expect($audit->user_type)->toBe($user->getMorphClass())
        ->and((int) $audit->user_id)->toBe($user->id);
});

it('sets production session cookies to secure, encrypted, HTTP-only and same-site lax', function () {
    $example = (string) file_get_contents(base_path('.env.example'));

    expect($example)->toContain("\nSESSION_ENCRYPT=true\n")
        ->and($example)->toContain("\nSESSION_SECURE_COOKIE=true\n")
        ->and(config('session.http_only'))->toBeTrue()
        ->and(config('session.same_site'))->toBe('lax');
});
