<?php

use App\ContractEngine\PersonAddresses;
use App\Emails\ContractEmails;
use App\Emails\EmailLink;
use App\Enums\EmailType;
use App\Models\Membership;
use App\Models\User;
use App\Support\ContractContext;
use Illuminate\Support\Facades\DB;

/*
 * The address reminder (12D) goes through Task 17's AddressReminder: the real queue, the contract's
 * switch, the contract's brand and an audit entry. Nothing is faked.
 */

beforeEach(function () {
    config(['queue.default' => 'database', 'mail.default' => 'array']);
    fakeBreachCheck();
    $this->other = clientWorld();
    $this->w = clientWorld();
    publishContractVersion(contractParts(['person']));
});

function drainReminders(): array
{
    test()->artisan('queue:work', ['--stop-when-empty' => true, '--tries' => 1, '--memory' => 4096])->assertSuccessful();
    expect(DB::table('failed_jobs')->count())->toBe(0);
    app(ContractContext::class)->set(test()->w['contract']);

    return app('mail.manager')->mailer('array')->getSymfonyTransport()->messages()->all();
}

it('queues the reminder as Task 17’s email, with a signed link to My details and an audit entry', function () {
    $admin = actAs($this->w['owner']);

    $count = app(PersonAddresses::class)->sendReminders($admin);
    expect($count)->toBeGreaterThan(0)->and(DB::table('jobs')->count())->toBe($count);

    $messages = drainReminders();
    $html = $messages[0]->getOriginalMessage()->getHtmlBody();

    expect($messages)->toHaveCount($count)
        ->and($messages[0]->getOriginalMessage()->getSubject())->toBe('Please add your delivery address')
        ->and($html)->toContain('/my-details?')->toContain('signature=')->toContain('expires=')
        ->and(DB::table('audits')->where('event', 'email_sent')->where('contract_id', $this->w['contract']->id)->count())->toBe($count);
});

it('sends nothing, and records no reminder, when the contract switched the email off', function () {
    app(ContractEmails::class)->set($this->w['contract'], EmailType::AddressReminder, false, staffWith(['View:ContractEmailsPage']));
    $admin = actAs($this->w['owner']);

    expect(app(PersonAddresses::class)->sendReminders($admin))->toBe(0)
        ->and(DB::table('jobs')->count())->toBe(0)
        ->and(Membership::query()->whereNotNull('address_reminder_sent_at')->count())->toBe(0);
});

it('never reminds another contract’s people', function () {
    $admin = actAs($this->w['owner']);
    app(PersonAddresses::class)->sendReminders($admin);
    $emails = collect(drainReminders())->map(fn ($message): string => $message->getOriginalMessage()->getTo()[0]->getAddress());
    $otherEmails = User::query()->whereIn('id', [$this->other['owner']->user_id, $this->other['eastUser']->user_id, $this->other['westUser']->user_id])->pluck('email');

    expect($emails->intersect($otherEmails)->all())->toBe([]);
});

it('opens the page for a valid email link and refuses an expired, tampered or unknown one', function () {
    $good = EmailLink::to('my-details', 30);
    $this->get($good)->assertRedirect(route('filament.portal.pages.my-details'));

    $this->travel(31)->days();
    $this->get($good)->assertRedirect(route('filament.portal.auth.login'));
    $this->travelBack();

    $this->get(str_replace('signature=', 'signature=x', EmailLink::to('orders', 30)))->assertRedirect(route('filament.portal.auth.login'));
    $this->get(URL::temporarySignedRoute('email-link', now()->addDay(), ['page' => 'admin']))->assertRedirect(route('filament.portal.auth.login'));
});
