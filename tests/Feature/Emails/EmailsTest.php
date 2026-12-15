<?php

use App\Auth\Notifications\StaffInvited;
use App\Emails\ContractEmails;
use App\Emails\EmailContent;
use App\Emails\SampleEmails;
use App\Enums\ContractStatus;
use App\Enums\EmailType;
use App\Exceptions\ContractMismatch;
use App\Exceptions\MissingContractContext;
use App\Filament\Client\Pages\EmailSettingsPage;
use App\Filament\Staff\Pages\ContractEmailsPage;
use App\Models\Account;
use App\Models\Audit;
use App\Models\Contract;
use App\Models\ContractEmailSetting;
use App\Models\User;
use App\Notifications\CardReceipt;
use App\Notifications\OrderConfirmation;
use App\Notifications\OrderShipped;
use App\Notifications\PortalNotification;
use App\Notifications\QueuedPortalNotification;
use App\Notifications\SystemAlert;
use App\Support\ContractContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\URL;
use Livewire\Livewire;

beforeEach(function () {
    config(['mail.default' => 'array', 'emails.alert_to' => 'alerts@example.test']);
    $this->contract = Contract::factory()->create(['name' => 'Acme Mining']);
});

/** Every message the array mailer has captured. */
function sentMessages(): array
{
    return app('mail.manager')->mailer('array')->getSymfonyTransport()->messages()->all();
}

/** A client person with an active membership in the contract. */
function memberOf(Contract $contract): User
{
    return inContract($contract, function (): User {
        $membership = clientMember(Account::factory()->create(), null, mainAdmin: true);

        return User::query()->findOrFail($membership->user_id);
    });
}

function renderedHtml(PortalNotification $notification, ?object $to = null): string
{
    $before = count(sentMessages());
    $to ??= $notification->contractId === null || $notification->isTest ? User::factory()->create() : memberOf(Contract::query()->findOrFail($notification->contractId));
    $to->notifyNow($notification);
    $messages = sentMessages();
    expect($messages)->toHaveCount($before + 1);

    return end($messages)->getOriginalMessage()->getHtmlBody();
}

it('renders every email with the brand, a signed link and no secrets or card details', function (EmailType $type) {
    $notification = SampleEmails::make($type, $type->hasContract() ? $this->contract : null);
    $html = renderedHtml($notification);

    expect($html)->toContain('Southern Uniforms');

    if ($type->hasContract()) {
        expect($html)->toContain('Acme Mining');
    }

    preg_match_all('/href="([^"]+)"/', $html, $links);
    foreach ($links[1] as $href) {
        expect(html_entity_decode($href))->toContain('signature=');
    }

    $text = preg_replace('~https?://[^\s"\']+~', '', $html);
    foreach ([
        '/token/i', '/secret/i', '/password\s*[:=]/i', '/api[_ -]?key/i', '/sk_(live|test)_/', '/whsec_/',
        '/base64:/', '/Bearer\s/i', '/\b(?:\d[ -]?){13,19}\b/', '/\b[a-f0-9]{32,}\b/i', '/APP_KEY/', '/cvv|cvc/i',
    ] as $pattern) {
        expect(preg_match($pattern, $text))->toBe(0, "{$type->value} matched {$pattern}");
    }
})->with(EmailType::cases());

it('names the emails that have no contract, and refuses every other email without one', function () {
    expect(EmailType::contractless())->toBe([EmailType::PasswordReset, EmailType::StaffInvitation, EmailType::SystemAlert, EmailType::SecurityAlert, EmailType::AccountChanged]);

    foreach (EmailType::contractless() as $type) {
        expect(SampleEmails::make($type, null)->contractId)->toBeNull();
    }

    foreach (EmailType::contractTypes() as $type) {
        expect(fn () => SampleEmails::make($type, null))->toThrow(InvalidArgumentException::class);
    }

    $make = fn () => new OrderConfirmation(null, 'X', [], 0, 'A', URL::temporarySignedRoute('client-invitation.show', now()->addHour(), ['contract' => 1, 'token' => 't']));
    expect($make)->toThrow(TypeError::class);
    expect(fn () => new CardReceiptWithoutContract)->toThrow(MissingContractContext::class);
    expect(fn () => new StaffInvited(URL::temporarySignedRoute('client-invitation.show', now()->addHour(), ['contract' => 1, 'token' => 't']), false))->not->toThrow(ContractMismatch::class);
});

/** A contract email built the way a careless caller might: no contract id. */
class CardReceiptWithoutContract extends QueuedPortalNotification
{
    public function __construct()
    {
        parent::__construct(null);
    }

    public static function type(): EmailType
    {
        return EmailType::CardReceipt;
    }

    protected function subject(): string
    {
        return 'x';
    }

    protected function content(): EmailContent
    {
        return new EmailContent('x');
    }
}

it('refuses a contract-less email that is given a contract', function () {
    expect(fn () => new class($this->contract->id) extends PortalNotification
    {
        public static function type(): EmailType
        {
            return EmailType::PasswordReset;
        }

        protected function subject(): string
        {
            return 'x';
        }

        protected function content(): EmailContent
        {
            return new EmailContent('x');
        }
    })->toThrow(LogicException::class);
});

it('queues and encrypts every email except the system alert', function () {
    foreach (EmailType::cases() as $type) {
        $notification = SampleEmails::make($type, $type->hasContract() ? $this->contract : null);

        expect($notification instanceof ShouldQueue)->toBe($type !== EmailType::SystemAlert)
            ->and($notification instanceof ShouldBeEncrypted)->toBe($type !== EmailType::SystemAlert);
    }

    Queue::fake();
    memberOf($this->contract)->notify(SampleEmails::make(EmailType::OrderConfirmation, $this->contract));
    Queue::assertPushed(SendQueuedNotifications::class);
    expect(sentMessages())->toBe([]);
});

it('sends the system alert at once, with no contract', function () {
    SystemAlert::send('Queue is stuck', ['No jobs ran for 10 minutes.']);

    expect(sentMessages())->toHaveCount(1);
    config(['emails.alert_to' => null]);
    expect(fn () => SystemAlert::send('x', []))->toThrow(RuntimeException::class);
});

it('skips a switched-off email and still sends it for another contract', function () {
    $other = Contract::factory()->create();
    $staff = staffWith(['View:ContractEmailsPage']);
    app(ContractEmails::class)->set($this->contract, EmailType::Shipped, false, $staff);
    $shipped = fn (Contract $c) => new OrderShipped($c->id, 'R1', 'Carrier', 'T1', URL::temporarySignedRoute('client-invitation.show', now()->addHour(), ['contract' => $c->id, 'token' => 't']));

    memberOf($this->contract)->notifyNow($shipped($this->contract));
    expect(sentMessages())->toHaveCount(0);

    memberOf($other)->notifyNow($shipped($other));
    expect(sentMessages())->toHaveCount(1);

    // A staff test email ignores the switch.
    User::factory()->create()->notifyNow(SampleEmails::make(EmailType::Shipped, $this->contract));
    expect(sentMessages())->toHaveCount(2);
});

it('keeps required emails on and the optional list exactly as planned', function () {
    expect(array_map(fn (EmailType $t) => $t->value, EmailType::switchableTypes()))
        ->toBe(['order_confirmation', 'approval_result', 'shipped', 'order_comment', 'return_requested', 'return_decision', 'return_received', 'address_reminder']);

    $staff = staffWith(['View:ContractEmailsPage']);
    foreach (EmailType::cases() as $type) {
        if ($type->switchable()) {
            continue;
        }
        expect(fn () => app(ContractEmails::class)->set($this->contract, $type, false, $staff))->toThrow(AuthorizationException::class);
        inContract($this->contract, fn () => (new ContractEmailSetting(['email_key' => $type->value, 'enabled' => false]))->save());
        expect(app(ContractEmails::class)->isEnabled($this->contract, $type))->toBeTrue();
    }
});

it('lets only staff holding the email permission change a switch', function () {
    $emails = app(ContractEmails::class);

    $emails->set($this->contract, EmailType::Shipped, false, staffWith(['View:ContractEmailsPage']));
    expect($emails->isEnabled($this->contract, EmailType::Shipped))->toBeFalse();

    $emails->set($this->contract, EmailType::Shipped, true, staffWith(['View:ContractEmailsPage']));
    expect($emails->isEnabled($this->contract, EmailType::Shipped))->toBeTrue();

    $without = staffWith(['ViewAny:Staff']);
    expect(fn () => $emails->set($this->contract, EmailType::Shipped, false, $without))->toThrow(AuthorizationException::class)
        ->and(fn () => $emails->set($this->contract, EmailType::Shipped, false, staffMember(mfa: false, roles: [])))->toThrow(AuthorizationException::class)
        ->and(fn () => $emails->sendTest($this->contract, EmailType::Shipped, $without))->toThrow(AuthorizationException::class);

    $w = clientWorld();
    foreach (['owner', 'eastAdmin', 'eastUser'] as $who) {
        expect(fn () => $emails->set($w['contract'], EmailType::Shipped, false, User::query()->find($w[$who]->user_id)))->toThrow(AuthorizationException::class);
    }
});

it('audits every switch change', function () {
    $staff = staffWith(['View:ContractEmailsPage']);
    $emails = app(ContractEmails::class);
    $emails->set($this->contract, EmailType::AddressReminder, false, $staff);
    $emails->set($this->contract, EmailType::AddressReminder, true, $staff);
    $emails->set($this->contract, EmailType::AddressReminder, true, $staff); // no change, no audit row

    $audits = inContract($this->contract, fn () => Audit::query()->where('auditable_type', ContractEmailSetting::class)->orderBy('id')->get());

    expect($audits->pluck('event')->all())->toBe(['created', 'updated'])
        ->and($audits[0]->contract_id)->toBe($this->contract->id)
        ->and($audits[0]->new_values['enabled'])->toBeFalse()
        ->and($audits[1]->old_values['enabled'])->toBeFalse()
        ->and($audits[1]->new_values['enabled'])->toBeTrue();
});

it('keeps each contract’s switches apart (two clients, by ID)', function () {
    $b = Contract::factory()->create(['name' => 'Beta Foods']);
    $staff = staffWith(['View:ContractEmailsPage']);
    app(ContractEmails::class)->set($b, EmailType::Shipped, false, $staff);
    $bRow = inContract($b, fn () => ContractEmailSetting::query()->firstOrFail());

    // Contract A cannot read or reach B's row by ID, and B's switch does not turn A's email off.
    inContract($this->contract, function () use ($bRow) {
        expect(ContractEmailSetting::query()->find($bRow->id))->toBeNull()
            ->and(fn () => ContractEmailSetting::query()->findOrFail($bRow->id))->toThrow(ModelNotFoundException::class);
    });
    expect(app(ContractEmails::class)->isEnabled($this->contract, EmailType::Shipped))->toBeTrue()
        ->and(app(ContractEmails::class)->isEnabled($b, EmailType::Shipped))->toBeFalse();

    // Contract A cannot write a row into B, or change B's row.
    inContract($this->contract, function () use ($b, $bRow) {
        $row = new ContractEmailSetting(['email_key' => 'approval_result', 'enabled' => false]);
        $row->contract_id = $b->id;
        expect(fn () => $row->save())->toThrow(ContractMismatch::class);
        expect(fn () => $bRow->forceFill(['enabled' => true])->save())->toThrow(ContractMismatch::class);
    });
    expect(inContract($b, fn () => ContractEmailSetting::query()->count()))->toBe(1);
});

it('shows only the contract’s own brand and data in its emails', function () {
    $b = Contract::factory()->create(['name' => 'Beta Foods']);
    $url = fn (Contract $c) => URL::temporarySignedRoute('client-invitation.show', now()->addHour(), ['contract' => $c->id, 'token' => 't']);
    $order = fn (Contract $c, string $item) => new OrderConfirmation($c->id, 'R1', [['name' => $item, 'quantity' => 1, 'total_cents' => 1000]], 1000, 'Own address', $url($c));

    $a = renderedHtml($order($this->contract, 'Acme hi-vis vest'));
    $bHtml = renderedHtml($order($b, 'Beta apron'));

    expect($a)->toContain('Acme Mining')->toContain('Acme hi-vis vest')->not->toContain('Beta')
        ->and($bHtml)->toContain('Beta Foods')->toContain('Beta apron')->not->toContain('Acme');
});

it('fails a queued email whose contract is missing or archived, and sends nothing', function () {
    $user = User::factory()->create();
    $link = URL::temporarySignedRoute('client-invitation.show', now()->addHour(), ['contract' => 1, 'token' => 't']);

    expect(fn () => $user->notifyNow(new OrderConfirmation(999999, 'R', [], 0, 'A', $link)))->toThrow(MissingContractContext::class);

    $this->contract->forceFill(['status' => ContractStatus::Archived])->save();
    expect(fn () => $user->notifyNow(new OrderConfirmation($this->contract->id, 'R', [], 0, 'A', $link)))->toThrow(MissingContractContext::class);

    expect(sentMessages())->toBe([]);
});

it('leaves no contract context behind after an email is built', function () {
    renderedHtml(SampleEmails::make(EmailType::Shipped, $this->contract));

    expect(app(ContractContext::class)->has())->toBeFalse();
});

it('accepts only signed links of this site, and refuses expired or tampered ones', function () {
    expect(fn () => new EmailContent('x', actionLabel: 'Go', actionUrl: 'https://evil.example/x?signature=abc'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new EmailContent('x', actionLabel: 'Go', actionUrl: url('/orders/1')))->toThrow(InvalidArgumentException::class);

    $signed = URL::temporarySignedRoute('client-invitation.show', now()->addHour(), ['contract' => 1, 'token' => 't']);
    expect(URL::hasValidSignature(Request::create($signed)))->toBeTrue()
        ->and(URL::hasValidSignature(Request::create(str_replace('/t?', '/u?', $signed))))->toBeFalse();

    // The app's own guard: no expiry, or an expiry in the past, is refused.
    $noExpiry = URL::signedRoute('client-invitation.show', ['contract' => 1, 'token' => 't']);
    expect(fn () => new EmailContent('x', actionLabel: 'Go', actionUrl: $noExpiry))->toThrow(InvalidArgumentException::class);

    $this->travel(2)->hours();
    expect(fn () => new EmailContent('x', actionLabel: 'Go', actionUrl: $signed))->toThrow(InvalidArgumentException::class)
        ->and(URL::hasValidSignature(Request::create($signed)))->toBeFalse();
});

it('records each sent email in the audit log, with no body or link', function () {
    $user = User::factory()->create();
    $user->notifyNow(SampleEmails::make(EmailType::Shipped, $this->contract));

    $audit = inContract($this->contract, fn () => Audit::query()->where('event', 'email_sent')->sole());

    expect($audit->contract_id)->toBe($this->contract->id)
        ->and($audit->auditable_id)->toBe($user->id)
        ->and($audit->new_values)->toBe(['email' => 'shipped']);
});

it('audits a failed email and alerts at once', function () {
    $notification = SampleEmails::make(EmailType::Shipped, $this->contract);
    $notification->failed(new RuntimeException('smtp down'));

    $audit = inContract($this->contract, fn () => Audit::query()->where('event', 'email_failed')->sole());
    expect($audit->auditable_type)->toBe(Contract::class)->and($audit->new_values)->toBe(['email' => 'shipped']);

    $messages = sentMessages();
    expect($messages)->toHaveCount(1);
    $html = $messages[0]->getOriginalMessage()->getHtmlBody();
    expect($html)->toContain('An email failed to send')->not->toContain('smtp down');
});

it('shows times in Australia/Sydney', function () {
    $notification = new CardReceipt($this->contract->id, 'R1', 1000, Carbon\Carbon::parse('2026-12-10 00:00:00', 'UTC'), URL::temporarySignedRoute('client-invitation.show', now()->addHour(), ['contract' => 1, 'token' => 't']));

    expect(renderedHtml($notification))->toContain('10 Dec 2026, 11:00am AEDT')->toContain('$10.00');
});

it('lets staff with the permission use the staff screen, and refuses everyone else', function () {
    usePanel('lunar');
    $allowed = signedIn(staffWith(['View:ContractEmailsPage']));

    $this->followingRedirects()->get('/admin/contract-emails')->assertOk(); // the page is reachable over HTTP, not only through Livewire

    Livewire::test(ContractEmailsPage::class)
        ->set('contractSlug', $this->contract->slug)
        ->call('toggle', 'shipped')
        ->call('toggle', 'invoice_sent'); // required: refused

    expect(app(ContractEmails::class)->isEnabled($this->contract, EmailType::Shipped))->toBeFalse()
        ->and(app(ContractEmails::class)->isEnabled($this->contract, EmailType::InvoiceSent))->toBeTrue();

    Livewire::test(ContractEmailsPage::class)->set('contractSlug', $this->contract->slug)->call('sendTest', 'shipped');

    $this->flushSession(); // a fresh session for the second staff member
    signedIn(staffWith(['ViewAny:Staff']));
    $this->get('/admin/contract-emails')->assertForbidden();
    Livewire::test(ContractEmailsPage::class)->assertForbidden();
    expect($allowed)->not->toBeNull();
});

it('shows the contract’s email list to the main admin only, read only', function () {
    $w = clientWorld();
    usePanel('portal');

    actAs($w['owner']);
    app(ContractContext::class)->set($w['contract']);
    Livewire::test(EmailSettingsPage::class)->assertOk()->assertSee('Order confirmation')->assertSee('Required');

    foreach (['eastAdmin', 'eastUser'] as $who) {
        actAs($w[$who]);
        Livewire::test(EmailSettingsPage::class)->assertForbidden();
    }
});

it('writes plain-text links that keep their signature, and names with apostrophes', function () {
    $contract = Contract::factory()->create(['name' => "O'Brien & Sons"]);
    $notification = SampleEmails::make(EmailType::Shipped, $contract);
    User::factory()->create()->notifyNow($notification);
    $all = sentMessages();
    $message = end($all)->getOriginalMessage();
    $text = $message->getTextBody();

    expect($text)->not->toContain('&amp;')->not->toContain('&#039;')->toContain("O'Brien & Sons");
    preg_match('~https?://\S+~', $text, $link);
    expect(URL::hasValidSignature(Request::create($link[0])))->toBeTrue();
});
