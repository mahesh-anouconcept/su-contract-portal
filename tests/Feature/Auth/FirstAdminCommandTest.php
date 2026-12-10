<?php

use App\Models\Role;
use App\Models\StaffInvitation;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Lunar\Admin\Models\Staff;

/** Runs the command and returns [exit code, printed link or null]. */
function inviteFirstAdmin(array $arguments): array
{
    $code = Artisan::call('staff:invite-first-admin', $arguments);
    preg_match('#https?://\S+#', Artisan::output(), $match);

    return [$code, $match[0] ?? null];
}

function linkPath(string $url): string
{
    return (string) parse_url($url, PHP_URL_PATH).'?'.parse_url($url, PHP_URL_QUERY);
}

beforeEach(fn () => Notification::fake());

it('creates the pending first admin and prints a working invitation link, audited as console', function () {
    [$code, $url] = inviteFirstAdmin(['email' => 'first@example.com', 'first' => 'Fiona', 'last' => 'First']);

    $staff = Staff::query()->sole();
    expect($code)->toBe(0)
        ->and($url)->not->toBeNull()
        ->and($staff->email)->toBe('first@example.com')
        ->and($staff->hasRole(Role::SUPER_ADMIN))->toBeTrue()
        ->and($staff->activated_at)->toBeNull();
    Notification::assertNothingSent();

    // The role seed is audited too; the staff record, its super_admin role and the link follow it.
    $audits = DB::table('audits')->orderBy('id')->get();
    $staffAudits = $audits->whereIn('auditable_type', ['staff', (new StaffInvitation)->getMorphClass()])->values();
    expect($staffAudits->pluck('event')->all())->toBe(['created', 'roles_changed', 'created'])
        ->and($staffAudits->pluck('auditable_type')->all())->toBe(['staff', 'staff', (new StaffInvitation)->getMorphClass()])
        ->and(json_decode($staffAudits[1]->new_values, true))->toBe(['roles' => [Role::SUPER_ADMIN]])
        ->and($audits->pluck('user_id')->filter()->all())->toBe([])
        ->and($audits->pluck('url')->unique()->all())->toBe(['console'])
        ->and($staffAudits[0]->new_values)->not->toContain('password');

    $this->get(linkPath($url))->assertOk();
});

it('refuses when any staff record exists, deleted ones included', function (Closure $existing) {
    $existing();
    $before = DB::table('audits')->count();

    [$code, $url] = inviteFirstAdmin(['email' => 'first@example.com', 'first' => 'Fiona', 'last' => 'First']);

    expect($code)->toBe(1)
        ->and($url)->toBeNull()
        ->and(Staff::withTrashed()->where('email', 'first@example.com')->exists())->toBeFalse()
        ->and(DB::table('audits')->count())->toBe($before);
})->with([
    'active staff' => [fn () => staffMember()],
    'deleted staff' => [fn () => staffMember()->delete()],
]);

it('reissues the link for the one pending, never-activated admin, revoking the old link', function () {
    [, $old] = inviteFirstAdmin(['email' => 'first@example.com', 'first' => 'Fiona', 'last' => 'First']);

    [$code, $new] = inviteFirstAdmin(['email' => 'first@example.com', 'first' => 'Fiona', 'last' => 'First', '--reissue' => true]);

    expect($code)->toBe(0)->and($new)->not->toBe($old)
        ->and(Staff::query()->count())->toBe(1);
    $this->get(linkPath($old))->assertNotFound();
    $this->get(linkPath($new))->assertOk();
});

it('refuses to reissue in any other state', function (Closure $state, string $email) {
    $state();
    $before = StaffInvitation::query()->count();

    [$code, $url] = inviteFirstAdmin(['email' => $email, 'first' => 'Fiona', 'last' => 'First', '--reissue' => true]);

    expect($code)->toBe(1)->and($url)->toBeNull()
        ->and(StaffInvitation::query()->count())->toBe($before);
})->with([
    'no staff' => [fn () => null, 'first@example.com'],
    'the admin is active' => [fn () => staffMember(['email' => 'first@example.com']), 'first@example.com'],
    'another staff record exists' => [function () {
        inviteFirstAdmin(['email' => 'first@example.com', 'first' => 'Fiona', 'last' => 'First']);
        staffMember(roles: [], attributes: ['activated_at' => null]);
    }, 'first@example.com'],
    'a different email' => [fn () => inviteFirstAdmin(['email' => 'first@example.com', 'first' => 'Fiona', 'last' => 'First']), 'other@example.com'],
    'the pending record is not a super admin' => [fn () => staffMember(['email' => 'first@example.com', 'activated_at' => null]), 'first@example.com'],
]);
