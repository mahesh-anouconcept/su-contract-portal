<?php

use App\Audit\AuditChain;
use App\Auth\ActingOnBehalf;
use App\Auth\StepUp;
use App\Auth\TermsAcceptance;
use App\Exceptions\ActingRefused;
use App\Models\ActingSession;
use App\Models\Audit;
use App\Models\Membership;
use App\Models\Scopes\ContractScope;
use App\Models\StaffContractAccess;
use App\Models\User;
use App\Notifications\SecurityAlert;
use App\Orders\StaffOrderReader;
use Illuminate\Auth\Events\Login;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\ValidationException;
use Lunar\Admin\Models\Staff;
use Spatie\Permission\PermissionRegistrar;

/*
 * Redesign R7: a staff member acts on behalf of a client person. The controls are enforced by the
 * server (ActingOnBehalf), so these tests call it directly and also go through the real stack.
 */

beforeEach(function () {
    Notification::fake();
    $this->w = actingWorld();
});

describe('who may start', function () {
    it('lets a super admin with a fresh code and a reason start, and signs the person in on the client guard only', function () {
        $w = $this->w;
        $oldId = session()->getId();

        $session = startActing($w['staff'], $w['eastUser']);

        expect($session->ended_at)->toBeNull()
            ->and($session->started_at->diffInMinutes($session->expires_at))->toBe(30.0)
            ->and(Auth::guard('web')->id())->toBe($w['eastUser']->user_id)
            ->and(Auth::guard('staff')->id())->toBe($w['staff']->id)
            ->and(session()->getId())->not->toBe($oldId)
            ->and(ActingOnBehalf::active())->toBeTrue();
    });

    it('refuses staff without the permission, and every other client or staff role', function () {
        $w = $this->w;
        $other = staffWith(['ViewAny:Membership', 'ViewAny:Contract', 'Update:Contract']);

        expect(fn () => startActing($other, $w['eastUser']))->toThrow(ActingRefused::class, 'role does not allow')
            ->and(ActingSession::withoutGlobalScope(ContractScope::class)->count())->toBe(0)
            ->and(Auth::guard('web')->check())->toBeFalse();
    });

    it('allows a staff member whose role holds the permission', function () {
        $w = $this->w;
        $delegate = staffWith([ActingOnBehalf::PERMISSION, 'ViewAny:Membership']);

        expect(startActing($delegate, $w['eastUser']))->toBeInstanceOf(ActingSession::class);
    });

    it('refuses without a fresh code, and a used code cannot be used twice', function () {
        $w = $this->w;

        expect(fn () => app(ActingOnBehalf::class)->start($w['staff'], $w['eastUser'], 'Helping by phone today'))->toThrow(ActingRefused::class, 'fresh code');

        $session = startActing($w['staff'], $w['eastUser']);
        app(ActingOnBehalf::class)->end($session, 'staff_ended');

        // The same grant cannot start a second session: it was consumed once.
        expect(fn () => app(ActingOnBehalf::class)->start($w['staff'], $w['eastUser'], 'Helping by phone today'))->toThrow(ActingRefused::class, 'fresh code');
    });

    it('refuses a wrong code at the step-up check', function () {
        $w = $this->w;

        expect(app(StepUp::class)->confirm('staff', ActingOnBehalf::STEP_UP, $w['eastUser']->id, '000000'))->toBeFalse();
    });

    it('checks the reason length: 10 to 500 characters', function (string $reason, bool $ok) {
        $w = $this->w;
        signedIn($w['staff']);
        stepUp($w['staff'], ActingOnBehalf::STEP_UP, $w['eastUser']->id);

        $start = fn () => app(ActingOnBehalf::class)->start($w['staff'], $w['eastUser'], $reason);

        $ok ? expect($start())->toBeInstanceOf(ActingSession::class) : expect($start)->toThrow(ValidationException::class);
    })->with([
        'nine' => [str_repeat('a', 9), false],
        'ten' => [str_repeat('a', 10), true],
        'five hundred' => [str_repeat('a', 500), true],
        'five hundred and one' => [str_repeat('a', 501), false],
        'spaces only' => ['          ', false],
    ]);

    it('refuses a second session for the same staff member', function () {
        $w = $this->w;
        startActing($w['staff'], $w['eastUser']);

        expect(fn () => startActing($w['staff'], $w['westUser'], steps: 1))->toThrow(ActingRefused::class);
    });

    it('refuses a person from a contract the staff member cannot see (by membership id and by user id)', function () {
        $w = $this->w;
        $other = clientWorld();
        $limited = limitedStaff([ActingOnBehalf::PERMISSION, 'ViewAny:Membership'], [$w['contract']]);
        test()->withSession([]);

        expect(fn () => startActing($limited, $other['eastUser']))->toThrow(ActingRefused::class, 'cannot act for people in this contract')
            ->and(app(StaffOrderReader::class)->membership($other['eastUser']->id, $limited))->toBeNull()
            ->and(startActing($limited, $w['eastUser'], steps: 1))->toBeInstanceOf(ActingSession::class);
    });

    it('refuses staff members, leavers, deactivated people, recipients and people in ended contracts', function (string $case) {
        $w = $this->w;
        $person = $w['eastUser'];

        match ($case) {
            'staff' => Staff::factory()->create(['email' => User::query()->find($person->user_id)->email]),
            'deactivated' => $person->forceFill(['deactivated_at' => now()])->save(),
            'recipient' => $person->forceFill(['is_recipient' => true])->save(),
            'ended' => $w['contract']->forceFill(['status' => 'ended'])->save(),
            'no authenticator' => User::query()->whereKey($person->user_id)->update(['app_authentication_secret' => null]),
        };

        expect(fn () => startActing($w['staff'], $person->fresh()))->toThrow(ActingRefused::class);
    })->with(['staff', 'deactivated', 'recipient', 'ended', 'no authenticator']);

    it('refuses to start over a client sign-in in the same browser session', function () {
        $w = $this->w;
        Auth::guard('web')->setUser(User::query()->findOrFail($w['westUser']->user_id));

        expect(fn () => startActing($w['staff'], $w['eastUser']))->toThrow(ActingRefused::class);
    });
});

describe('what starting does and does not do', function () {
    it('sends no sign-in event and no email to the person, and leaves their other sessions alone', function () {
        $w = $this->w;
        Event::fake([Login::class]);
        $user = User::query()->findOrFail($w['eastUser']->user_id);
        $version = $user->session_version;
        $remember = $user->remember_token;

        startActing($w['staff'], $w['eastUser']);

        Event::assertNotDispatched(Login::class);
        Notification::assertNotSentTo($user, Illuminate\Notifications\Notification::class);
        Notification::assertNothingSentTo($user);
        expect($user->fresh()->session_version)->toBe($version)->and($user->fresh()->remember_token)->toBe($remember);
    });

    it('alerts the super admins that a session started', function () {
        $w = $this->w;

        startActing($w['staff'], $w['eastUser']);

        Notification::assertSentOnDemand(SecurityAlert::class);
    });

    it('writes audit rows with the person as actor and the staff member as acting_staff_id, and the chain verifies', function () {
        $w = $this->w;
        $session = startActing($w['staff'], $w['eastUser']);
        Auth::shouldUse('web'); // as on a client panel request (UsePanelGuard)

        $started = Audit::withoutGlobalScope(ContractScope::class)->where('event', 'acting_started')->firstOrFail();
        expect($started->acting_staff_id)->toBe($w['staff']->id)
            ->and($started->user_id)->toBe($w['eastUser']->user_id)
            ->and($started->contract_id)->toBe($w['contract']->id);

        // A change made while acting: an address for the person written by their own session.
        inContract($w['contract'], fn () => $w['eastUser']->forceFill(['address_reminder_sent_at' => now()])->save());
        $row = Audit::withoutGlobalScope(ContractScope::class)->where('auditable_type', (new Membership)->getMorphClass())->where('event', 'updated')->latest('id')->firstOrFail();
        expect($row->acting_staff_id)->toBe($w['staff']->id)->and($row->user_id)->toBe($w['eastUser']->user_id);

        app(ActingOnBehalf::class)->end($session, 'staff_ended');
        expect(app(AuditChain::class)->problem())->toBeNull();
    });

    it('does not mark rows written by anyone else, or after the session ends', function () {
        $w = $this->w;
        $session = startActing($w['staff'], $w['eastUser']);
        Auth::shouldUse('web');
        app(ActingOnBehalf::class)->end($session, 'staff_ended');

        inContract($w['contract'], fn () => $w['westUser']->forceFill(['address_reminder_sent_at' => now()])->save());
        $row = Audit::withoutGlobalScope(ContractScope::class)->where('event', 'updated')->latest('id')->firstOrFail();

        expect($row->acting_staff_id)->toBeNull();
    });
});

describe('ending', function () {
    it('ends at 30 minutes: the next check ends the session, signs the person out and keeps the staff sign-in', function () {
        $w = $this->w;
        $session = startActing($w['staff'], $w['eastUser']);

        $this->travel(29)->minutes();
        expect(app(ActingOnBehalf::class)->current())->not->toBeNull();

        $this->travel(2)->minutes();
        expect(app(ActingOnBehalf::class)->current())->toBeNull()
            ->and(storedSession($session)->end_reason)->toBe('expired')
            ->and(Auth::guard('web')->check())->toBeFalse()
            ->and(Auth::guard('staff')->check())->toBeTrue();
    });

    it('closes the session row once, regenerates the session ID, and signs the person out', function () {
        $w = $this->w;
        $session = startActing($w['staff'], $w['eastUser']);
        $id = session()->getId();

        app(ActingOnBehalf::class)->end($session, 'staff_ended');
        app(ActingOnBehalf::class)->end(storedSession($session), 'expired');

        expect(storedSession($session)->end_reason)->toBe('staff_ended')
            ->and(session()->getId())->not->toBe($id)
            ->and(Auth::guard('web')->check())->toBeFalse()
            ->and(Audit::withoutGlobalScope(ContractScope::class)->where('event', 'acting_ended')->count())->toBe(1);
    });

    it('ends when the staff member loses the permission or the contract access', function (string $case) {
        $w = $this->w;
        $staff = $case === 'permission' ? staffWith([ActingOnBehalf::PERMISSION, 'ViewAny:Membership']) : limitedStaff([ActingOnBehalf::PERMISSION], [$w['contract']]);
        test()->withSession([]);
        $session = startActing($staff, $w['eastUser']);

        $case === 'permission'
            ? $staff->forceFill(['deactivated_at' => now()])->save()
            : StaffContractAccess::query()->where('staff_id', $staff->id)->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $staff->unsetRelation('roles');
        $staff->unsetRelation('permissions');

        expect(app(ActingOnBehalf::class)->current())->toBeNull()
            ->and(storedSession($session)->end_reason)->toBe($case === 'permission' ? 'permission_lost' : 'access_lost');
    })->with(['permission', 'access']);

    it('ends when the staff member signs out of the staff panel', function () {
        $w = $this->w;
        $session = startActing($w['staff'], $w['eastUser']);

        Auth::guard('staff')->logout();

        expect(storedSession($session)->end_reason)->toBe('staff_signed_out')->and(Auth::guard('web')->check())->toBeFalse();
    });

    it('ends when the person is deactivated', function () {
        $w = $this->w;
        $session = startActing($w['staff'], $w['eastUser']);
        $w['eastUser']->forceFill(['deactivated_at' => now()])->save();

        expect(app(ActingOnBehalf::class)->current())->toBeNull()->and(storedSession($session)->end_reason)->toBe('person_unavailable');
    });
});

describe('what is refused while acting', function () {
    it('refuses password, email, authenticator, recovery codes and terms changes, and allows them when not acting', function (array $change) {
        $w = $this->w;
        $user = User::query()->findOrFail($w['eastUser']->user_id);

        // Not acting: allowed.
        $user->forceFill($change)->save();

        startActing($w['staff'], $w['westUser']);
        $other = User::query()->findOrFail($w['westUser']->user_id);

        expect(fn () => $other->forceFill($change)->save())->toThrow(ActingRefused::class);
    })->with([
        'password' => [['password' => 'another long passphrase 123']],
        'email' => [['email' => 'changed@example.test']],
        'authenticator' => [['app_authentication_secret' => 'KRSXG5CTMVRXEZLU']],
        'recovery codes' => [['app_authentication_recovery_codes' => ['aaaa-bbbb']]],
        'terms' => [['terms_version' => 'old']],
    ]);

    it('refuses the terms acceptance service while acting', function () {
        $w = $this->w;
        startActing($w['staff'], $w['eastUser']);

        expect(fn () => app(TermsAcceptance::class)->accept(User::query()->findOrFail($w['eastUser']->user_id)))->toThrow(ActingRefused::class);
    });

    it('refuses every client step-up while acting, and still allows the staff member their own', function () {
        $w = $this->w;
        startActing($w['staff'], $w['eastUser']);

        expect(app(StepUp::class)->confirm('web', 'restore', 1, totp(User::query()->findOrFail($w['eastUser']->user_id))))->toBeFalse();
        $this->travel(30)->seconds();
        expect(app(StepUp::class)->confirm('staff', 'restore', 1, totp($w['staff'])))->toBeTrue();
    });

    it('refuses changes to roles and permissions, and deleting a person', function () {
        $w = $this->w;
        $role = $w['userRole'];
        $person = $w['westUser'];
        startActing($w['staff'], $w['eastUser']);

        inContract($w['contract'], function () use ($role, $person) {
            expect(fn () => $role->forceFill(['name' => 'Renamed'])->save())->toThrow(ActingRefused::class)
                ->and(fn () => $person->forceFill(['client_role_id' => null, 'is_main_admin' => true])->save())->toThrow(ActingRefused::class)
                ->and(fn () => $person->fresh()->forceFill(['can_restore' => true])->save())->toThrow(ActingRefused::class);
        });
    });

    it('allows the same role change when not acting', function () {
        $w = $this->w;

        inContract($w['contract'], fn () => $w['userRole']->forceFill(['name' => 'Renamed'])->save());

        expect($w['userRole']->fresh()->name)->toBe('Renamed');
    });
});

describe('the staff member’s own session limits while acting', function () {
    it('ends the acting session as expired, drops the browser session and leaves the person untouched', function (string $limit) {
        $w = $this->w;
        $user = User::query()->findOrFail($w['eastUser']->user_id);
        $remember = $user->remember_token;
        $version = $user->session_version;
        $session = startActing($w['staff'], $w['eastUser']);
        Auth::shouldUse('web');

        // The acting limit (30 minutes) is longer than the shortened session limit, so only the staff limit passes.
        config(['session.'.$limit => 5]);
        $this->get('/')->assertOk();
        $this->travel(10)->minutes();
        Event::fake([Login::class]);
        Notification::fake();

        $this->get('/')->assertRedirect();

        expect(storedSession($session)->end_reason)->toBe('expired')
            ->and(Audit::withoutGlobalScope(ContractScope::class)->where('event', 'acting_ended')->count())->toBe(1)
            ->and($user->fresh()->remember_token)->toBe($remember)->and($user->fresh()->session_version)->toBe($version)
            ->and(Audit::withoutGlobalScope(ContractScope::class)->where('event', 'security_event')->count())->toBe(0);
        Notification::assertNothingSentTo($user);
    })->with(['idle' => ['lifetime'], 'absolute' => ['absolute_lifetime']]);
});

describe('the staff email check', function () {
    it('refuses a person whose email matches a staff email in a different case', function () {
        $w = $this->w;
        $email = User::query()->find($w['eastUser']->user_id)->email;
        Staff::factory()->create(['email' => strtoupper($email)]);

        expect(ActingOnBehalf::refusalFor($w['staff'], $w['eastUser']->fresh()))->toBe('Staff members cannot be acted for.');
    });
});
