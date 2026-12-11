<?php

use App\Notifications\SecurityAlert;
use App\Payments\MailPaymentAlerts;
use App\Payments\Ports\PaymentAlerts;
use App\Security\SecurityAlerts;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    Notification::fake();
    $this->admin = superAdmin();
});

it('sends an alert key at most once every 15 minutes and reports the held-back repeats next time', function () {
    expect(SecurityAlerts::raise('k', 'Subject', ['Line']))->toBeTrue();
    expect(SecurityAlerts::raise('k', 'Subject', ['Line']))->toBeFalse();
    expect(SecurityAlerts::raise('k', 'Subject', ['Line']))->toBeFalse();
    Notification::assertSentOnDemandTimes(SecurityAlert::class, 1);

    $this->travel(14)->minutes();
    expect(SecurityAlerts::raise('k', 'Subject', ['Line']))->toBeFalse();

    $this->travel(2)->minutes();
    expect(SecurityAlerts::raise('k', 'Subject', ['Line']))->toBeTrue();
    Notification::assertSentOnDemandTimes(SecurityAlert::class, 2);
    Notification::assertSentOnDemand(SecurityAlert::class, function (SecurityAlert $alert) {
        return str_contains(json_encode((fn () => $this->lines)->call($alert)), 'Held back since the last alert: 3 repeats');
    });
});

it('throttles each key on its own', function () {
    SecurityAlerts::raise('a', 'A', []);
    SecurityAlerts::raise('b', 'B', []);

    Notification::assertSentOnDemandTimes(SecurityAlert::class, 2);
});

it('tells only active super admins', function () {
    staffMember(); // an Order desk member
    superAdmin(['deactivated_at' => now()]);

    SecurityAlerts::raise('k', 'Subject', []);

    Notification::assertSentOnDemandTimes(SecurityAlert::class, 1);
    Notification::assertSentOnDemand(SecurityAlert::class, fn ($n, $channels, $notifiable) => $notifiable->routes['mail'] === $this->admin->email);
});

it('queues the alert, encrypted, and sends it by email only', function () {
    $alert = new SecurityAlert('S', ['L']);

    expect($alert)->toBeInstanceOf(ShouldQueue::class)
        ->and($alert)->toBeInstanceOf(ShouldBeEncrypted::class)
        ->and($alert->via(new AnonymousNotifiable))->toBe(['mail']);
});

it('sends payment alerts by email through the PaymentAlerts port', function () {
    expect(app(PaymentAlerts::class))->toBeInstanceOf(MailPaymentAlerts::class);

    app(PaymentAlerts::class)->raise('refund_failed', ['order_id' => 7, 'amount_cents' => 1250]);
    app(PaymentAlerts::class)->raise('refund_failed', ['order_id' => 8, 'amount_cents' => 900]);

    Notification::assertSentOnDemandTimes(SecurityAlert::class, 2);

    app(PaymentAlerts::class)->raise('refund_failed', ['order_id' => 8, 'amount_cents' => 900]);

    Notification::assertSentOnDemandTimes(SecurityAlert::class, 2);
});

it('alerts the super admins when the Stripe webhook secret is missing, once per 15 minutes', function () {
    Log::spy();
    config(['services.stripe.webhook_secret' => null]);

    $this->postJson('/stripe/webhook', [])->assertStatus(500);
    $this->postJson('/stripe/webhook', [])->assertStatus(500);

    Notification::assertSentOnDemandTimes(SecurityAlert::class, 1);
});
