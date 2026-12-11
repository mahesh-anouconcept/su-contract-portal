<?php

use App\Settings\Integrations;
use App\Shipping\PollShipStation;
use App\Shipping\ShipmentSync;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/*
 * Task 16A: ShipStation's unsigned webhook. Its secret address token is the only credential; the
 * body is never read, and the webhook only asks for a poll.
 */

beforeEach(function () {
    $this->fake = fakeShipStation();
    $this->token = configureShipStation();
    Queue::fake();
});

it('asks for a poll when the token is right, and reads nothing from the body', function () {
    $this->post("/shipstation/webhook/{$this->token}", ['resource_url' => 'https://evil.example/shipments?x=1', 'resource_type' => 'SHIP_NOTIFY'])->assertNoContent();

    Queue::assertPushed(PollShipStation::class, 1);
    Http::assertNothingSent();
    expect($this->fake->listed)->toBe([]);
});

it('answers 404 to a wrong token, an almost-right token and a missing setting, and starts no poll', function () {
    $this->post('/shipstation/webhook/wrong')->assertNotFound();
    $this->post('/shipstation/webhook/'.substr($this->token, 0, -1))->assertNotFound();
    $this->post('/shipstation/webhook/'.$this->token.'x')->assertNotFound();

    DB::table('integration_settings')->where('key', 'shipstation.webhook_token')->delete();
    app(Integrations::class)->flush();
    $this->post("/shipstation/webhook/{$this->token}")->assertNotFound();

    Queue::assertNothingPushed();
});

it('accepts only POST', function () {
    $this->get("/shipstation/webhook/{$this->token}")->assertStatus(405);
    Queue::assertNothingPushed();
});

it('throttles before the token is checked', function () {
    foreach (range(1, 30) as $ignored) {
        $this->post('/shipstation/webhook/wrong')->assertNotFound();
    }

    $this->post('/shipstation/webhook/wrong')->assertStatus(429);
    $this->post("/shipstation/webhook/{$this->token}")->assertStatus(429);
    Queue::assertNothingPushed();
});

it('runs one poll at a time: the job is unique and calls the sync', function () {
    expect(PollShipStation::class)->toImplement(ShouldBeUnique::class);

    (new PollShipStation)->handle(app(ShipmentSync::class));

    expect(array_column($this->fake->listed, 'kind'))->toBe(['created', 'voided']);
});

it('is exempt from CSRF checks like Stripe’s webhook, and from nothing else', function () {
    $source = file_get_contents(base_path('bootstrap/app.php'));

    expect($source)->toContain("except: ['stripe/webhook', 'shipstation/webhook/*', 'csp-report']");
});
