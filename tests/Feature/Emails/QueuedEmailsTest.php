<?php

use App\Auth\ClientInvitations;
use App\Auth\Notifications\ClientInvited;
use App\Auth\Notifications\StaffInvited;
use App\Auth\StaffInvitations;
use App\Emails\SampleEmails;
use App\Enums\ContractStatus;
use App\Enums\EmailType;
use App\Filament\Auth\RequestPasswordReset;
use App\Listeners\RecordEmailSent;
use App\Models\Audit;
use App\Models\Contract;
use App\Models\User;
use App\Notifications\OrderShipped;
use App\Notifications\PasswordReset;
use App\Support\ContractContext;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Livewire\Livewire;

/*
 * These tests run the REAL queued job: no Notification::fake. The job is written to the database
 * queue (encrypted), a worker runs it once, and the array mailer catches what would be sent.
 */

beforeEach(function () {
    config(['queue.default' => 'database', 'mail.default' => 'array', 'emails.alert_to' => 'alerts@example.test']);
    fakeBreachCheck();
});

function deliveredMessages(): array
{
    return app('mail.manager')->mailer('array')->getSymfonyTransport()->messages()->all();
}

function runOneQueuedJob(): void
{
    test()->artisan('queue:work', ['--once' => true, '--tries' => 1])->assertSuccessful();
}

/** The link in the one delivered message, as a path with its query. */
function deliveredLink(): string
{
    $messages = deliveredMessages();
    expect($messages)->toHaveCount(1);
    preg_match('~href="(https?://[^"]+)"~', $messages[0]->getOriginalMessage()->getHtmlBody(), $match);
    $url = html_entity_decode($match[1]);

    return (string) parse_url($url, PHP_URL_PATH).'?'.parse_url($url, PHP_URL_QUERY);
}

it('sends a real password reset email from the queue, and its link opens the reset page', function (string $panel, string $prefix) {
    $person = $panel === 'lunar' ? staffMember() : null;

    if ($panel === 'portal') {
        // The client panel is closed until a contract is live; open it for this test only.
        $world = clientWorld();
        $person = User::query()->findOrFail($world['owner']->user_id);
        $world['contract']->forceFill(['status' => ContractStatus::Live])->save();
    }

    Cache::flush();
    usePanel($panel);
    Livewire::test(RequestPasswordReset::class)->fillForm(['email' => $person->email])->call('request')->assertHasNoFormErrors();

    expect(DB::table('jobs')->count())->toBe(1)
        ->and(DB::table('jobs')->value('payload'))->not->toContain($person->email)->not->toContain('password-reset');

    runOneQueuedJob();

    expect(DB::table('jobs')->count())->toBe(0)->and(DB::table('failed_jobs')->count())->toBe(0);
    $link = deliveredLink();
    expect($link)->toStartWith($prefix.'/password-reset/reset?')->toContain('expires=')->toContain('signature=');

    $this->get($link)->assertOk();
})->with([['lunar', '/admin'], ['portal', '']]);

it('sends a real staff invitation from the queue, and its link works', function () {
    $admin = staffMember(roles: ['super_admin']);
    $invitee = staffMember(['activated_at' => null], mfa: false);

    asStaff($admin, fn () => app(StaffInvitations::class)->invite($invitee, $admin));
    expect(DB::table('jobs')->count())->toBe(1)->and(DB::table('jobs')->value('payload'))->not->toContain($invitee->email);

    runOneQueuedJob();

    expect(DB::table('failed_jobs')->count())->toBe(0);
    $this->get(deliveredLink())->assertOk();
});

it('sends a real client invitation from the queue, and its link works', function () {
    $w = clientWorld();
    actAs($w['eastAdmin']);

    app(ClientInvitations::class)->inviteNew('Ann', 'ann@example.test', $w['east']->id, $w['userRole']->id, $w['eastAdmin']);
    expect(DB::table('jobs')->count())->toBe(1)->and(DB::table('jobs')->value('payload'))->not->toContain('ann@example.test');

    runOneQueuedJob();

    expect(DB::table('failed_jobs')->count())->toBe(0);
    $link = deliveredLink();
    app(ContractContext::class)->clear();
    auth('web')->logout();
    $this->get($link)->assertOk();
});

it('fails a bad link when the email is built, not later in the queue', function () {
    $noExpiry = URL::signedRoute('client-invitation.show', ['contract' => 1, 'token' => 't']);

    expect(fn () => new PasswordReset($noExpiry))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new StaffInvited($noExpiry))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new ClientInvited(1, $noExpiry, 'Acme'))->toThrow(InvalidArgumentException::class);
});

it('does not fail the job, and does not resend, when the audit write fails after a send', function () {
    Log::spy();
    $contract = Contract::factory()->create();
    $user = User::factory()->create();
    $notification = SampleEmails::make(EmailType::Shipped, $contract);

    DB::statement('ALTER TABLE audits RENAME TO audits_gone');

    try {
        expect(fn () => (new RecordEmailSent)->handle(new NotificationSent($user, $notification, 'mail')))->not->toThrow(Throwable::class);
    } finally {
        DB::statement('ALTER TABLE audits_gone RENAME TO audits');
    }

    Log::shouldHaveReceived('critical')->once()->withArgs(fn (string $message, array $context) => isset($context['exception']) && ! isset($context['email_address']) && array_keys($context) === ['email', 'exception']);
});

it('refuses a contract email to a person with no active membership in that contract', function () {
    $a = clientWorld();
    $contractB = Contract::factory()->create();
    $userOfA = User::query()->findOrFail($a['eastUser']->user_id);
    $link = URL::temporarySignedRoute('client-invitation.show', now()->addHour(), ['contract' => $contractB->id, 'token' => 't']);

    // A person of contract A gets nothing from contract B, and nothing from A once deactivated.
    $userOfA->notifyNow(new OrderShipped($contractB->id, 'R1', 'Carrier', 'T1', $link));
    expect(deliveredMessages())->toBe([]);

    $linkA = URL::temporarySignedRoute('client-invitation.show', now()->addHour(), ['contract' => $a['contract']->id, 'token' => 't']);
    $userOfA->notifyNow(new OrderShipped($a['contract']->id, 'R1', 'Carrier', 'T1', $linkA));
    expect(deliveredMessages())->toHaveCount(1);

    $a['eastUser']->forceFill(['deactivated_at' => now()])->save();
    $userOfA->notifyNow(new OrderShipped($a['contract']->id, 'R1', 'Carrier', 'T1', $linkA));
    expect(deliveredMessages())->toHaveCount(1);

    // On-demand addresses are still allowed.
    Notification::route('mail', 'billing@example.test')->notifyNow(new OrderShipped($contractB->id, 'R1', 'Carrier', 'T1', $link));
    expect(deliveredMessages())->toHaveCount(2);
});

it('records the recipient type and id, never the address, when an email finally fails', function () {
    $contract = Contract::factory()->create();
    $user = User::factory()->create();
    $notification = new OrderShipped($contract->id, 'R1', 'Carrier', 'T1', URL::temporarySignedRoute('client-invitation.show', now()->addHour(), ['contract' => $contract->id, 'token' => 't']));
    $notification->via($user);
    // A real queued job carries the recipient set by via() at dispatch.
    $notification = unserialize(serialize($notification));

    $notification->failed(new RuntimeException('smtp down'));

    $audit = inContract($contract, fn () => Audit::query()->where('event', 'email_failed')->sole());
    expect($audit->new_values)->toBe(['email' => 'shipped', 'recipient_type' => $user->getMorphClass(), 'recipient_id' => $user->id])
        ->and(json_encode($audit->new_values))->not->toContain($user->email);
});
