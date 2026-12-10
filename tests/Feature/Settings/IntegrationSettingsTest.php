<?php

use App\Auth\StaffPermissions;
use App\Auth\StepUp;
use App\Enums\OrderPaymentPosition;
use App\Filament\Staff\Pages\IntegrationsPage;
use App\Models\IntegrationSetting;
use App\Models\StripeEvent;
use App\Payments\Ports\PayableOrders;
use App\Settings\Integrations;
use App\Settings\ManageIntegrations;
use App\Shipping\ShipStationSettings;
use Filament\Notifications\Notification;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Lunar\Admin\Models\Staff;
use Stripe\StripeClient;
use Tests\Support\StubPayableOrders;

define('SK', fakeKey('sk_test', 'AbCdEf1234567890WXYZ'));
define('PK', fakeKey('pk_test', 'AbCdEf1234567890'));
define('WH', fakeKey('whsec', 'AbCdEf1234567890'));

/** A code works once and only the current time step (plus one either side) is accepted, so a later code moves the test clock on one step. */
function integrationCode(Staff $by, bool $nextStep = false): string
{
    if ($nextStep) {
        test()->travel(30)->seconds();
    }

    return totp($by);
}

beforeEach(function () {
    usePanel('lunar');
    $this->admin = signedIn(superAdmin());
    $this->steps = 0;
    $this->code = fn (): string => integrationCode($this->admin, $this->steps++ > 0);
});

describe('access', function () {
    it('lets a super admin open the page', function () {
        $this->get('/admin/integrations')->assertOk()->assertSee('Stripe settings');
    });

    it('refuses any other role, even one holding every permission', function () {
        foreach ([staffMember(), staffWith(StaffPermissions::names()), staffWith(['ViewAny:Staff'])] as $other) {
            $this->flushSession();
            signedIn($other);
            $this->get('/admin/integrations')->assertForbidden();
            Livewire::test(IntegrationsPage::class)->assertForbidden();
        }
    });

    it('sends someone who is not signed in to the sign-in page', function () {
        $this->flushSession();
        auth()->forgetGuards();
        $this->get('/admin/integrations')->assertRedirect('/admin/login');
    });

    it('refuses a client user', function () {
        $w = clientWorld();
        $this->flushSession();
        auth()->forgetGuards();
        actAs($w['eastAdmin']);
        $this->get('/admin/integrations')->assertRedirect();
    });

    it('refuses a super admin without an app code, a deactivated super admin, and someone who is not the signed-in person', function () {
        $manager = app(ManageIntegrations::class);
        $input = ['secret_key' => SK];
        $withoutMfa = superAdmin(['app_authentication_secret' => null]);
        $deactivated = superAdmin(['deactivated_at' => now()]);
        $other = superAdmin();

        foreach ([$withoutMfa, $deactivated] as $person) {
            asStaff($person, function () use ($manager, $input, $person) {
                expect(fn () => $manager->save('stripe', $input, '123456', $person))->toThrow(AuthorizationException::class)
                    ->and(fn () => $manager->clear('stripe', '123456', $person))->toThrow(AuthorizationException::class)
                    ->and(fn () => $manager->testStripe($person))->toThrow(AuthorizationException::class);
            });
        }

        // $other is a real super admin, but the signed-in person is $this->admin.
        expect(fn () => $manager->save('stripe', $input, integrationCode($other), $other))->toThrow(AuthorizationException::class)
            ->and(IntegrationSetting::count())->toBe(0);
    });

    it('refuses the writer to anyone but the signed-in super admin', function () {
        $other = staffWith(StaffPermissions::names());
        $other = signedIn($other);

        expect(fn () => app(ManageIntegrations::class)->save('stripe', ['secret_key' => SK], integrationCode($other), $other))->toThrow(AuthorizationException::class)
            ->and(fn () => app(ManageIntegrations::class)->clear('stripe', integrationCode($other, true), $other))->toThrow(AuthorizationException::class)
            ->and(fn () => app(ManageIntegrations::class)->testStripe($other))->toThrow(AuthorizationException::class)
            ->and(IntegrationSetting::count())->toBe(0);
    });
});

describe('saving', function () {
    it('saves, replaces and clears settings from the page', function () {
        $page = Livewire::test(IntegrationsPage::class)
            ->callAction('stripe', data: ['mode' => 'test', 'publishable_key' => PK, 'secret_key' => SK, 'webhook_secret' => WH, 'code' => ($this->code)()])
            ->assertNotified('Stripe settings saved');

        expect(app(Integrations::class)->get('stripe.secret_key'))->toBe(SK)
            ->and(app(Integrations::class)->endsWith('stripe.secret_key'))->toBe(substr(SK, -4));

        $page->callAction('stripe', data: ['mode' => 'test', 'publishable_key' => PK, 'secret_key' => fakeKey('sk_test', 'ReplacedKey99999999'), 'code' => ($this->code)()]);
        expect(app(Integrations::class)->get('stripe.secret_key'))->toBe(fakeKey('sk_test', 'ReplacedKey99999999'))
            ->and(app(Integrations::class)->get('stripe.webhook_secret'))->toBe(WH); // left empty: kept

        $page->callAction('clear_stripe', data: ['code' => ($this->code)()])->assertNotified('Saved values cleared');
        expect(IntegrationSetting::count())->toBe(0);
    });

    it('refuses to save or clear without a fresh code, or with a wrong or reused one', function () {
        $component = Livewire::test(IntegrationsPage::class);
        $component->callAction('stripe', data: ['mode' => 'test', 'secret_key' => SK, 'code' => '000000'])->assertNotified('Not changed');
        expect(IntegrationSetting::count())->toBe(0);

        $manager = app(ManageIntegrations::class);
        expect(fn () => $manager->save('stripe', ['secret_key' => SK], null, $this->admin))->toThrow(ValidationException::class);

        $code = integrationCode($this->admin);
        $manager->save('stripe', ['secret_key' => SK], $code, $this->admin);
        expect(fn () => $manager->save('stripe', ['secret_key' => fakeKey('sk_test', 'AnotherKey123456')], $code, $this->admin))->toThrow(ValidationException::class)
            ->and(fn () => $manager->clear('stripe', null, $this->admin))->toThrow(ValidationException::class)
            ->and(app(Integrations::class)->get('stripe.secret_key'))->toBe(SK);
    });

    it('does not use a code confirmed for one group on another', function () {
        $manager = app(ManageIntegrations::class);
        app(StepUp::class)->confirm('staff', ManageIntegrations::stepUpAction('save', 'shipstation'), 0, integrationCode($this->admin));

        expect(fn () => $manager->save('stripe', ['secret_key' => SK], null, $this->admin))->toThrow(ValidationException::class);
    });

    it('checks formats', function (string $field, string $value) {
        expect(fn () => app(ManageIntegrations::class)->save('stripe', ['mode' => 'test', $field => $value], integrationCode($this->admin), $this->admin))->toThrow(ValidationException::class)
            ->and(IntegrationSetting::count())->toBe(0);
    })->with([
        'publishable' => ['publishable_key', fakeKey('sk_test', 'AbCdEf1234567890')],
        'secret' => ['secret_key', fakeKey('pk_test', 'AbCdEf1234567890')],
        'webhook' => ['webhook_secret', fakeKey('sk_test', 'AbCdEf1234567890')],
        'bad mode' => ['mode', 'staging'],
    ]);

    it('accepts a restricted key', function () {
        app(ManageIntegrations::class)->save('stripe', ['mode' => 'test', 'secret_key' => fakeKey('rk_test', 'AbCdEf1234567890')], integrationCode($this->admin), $this->admin);
        expect(app(Integrations::class)->get('stripe.secret_key'))->toBe(fakeKey('rk_test', 'AbCdEf1234567890'));
    });

    it('refuses a key whose mode differs from the chosen mode, and a mode change that leaves a stored key behind', function () {
        $manager = app(ManageIntegrations::class);
        expect(fn () => $manager->save('stripe', ['mode' => 'test', 'secret_key' => fakeKey('sk_live', 'AbCdEf1234567890')], integrationCode($this->admin), $this->admin))->toThrow(ValidationException::class);

        $manager->save('stripe', ['mode' => 'test', 'secret_key' => SK], integrationCode($this->admin, true), $this->admin);
        app()->detectEnvironment(fn () => 'production');
        expect(fn () => $manager->save('stripe', ['mode' => 'live'], integrationCode($this->admin, true), $this->admin))->toThrow(ValidationException::class, 'Replace it too');
    });

    it('refuses live keys and live mode outside production, and allows them in production', function () {
        $manager = app(ManageIntegrations::class);
        $live = ['mode' => 'live', 'publishable_key' => fakeKey('pk_live', 'AbCdEf1234567890'), 'secret_key' => fakeKey('sk_live', 'AbCdEf1234567890')];

        expect(fn () => $manager->save('stripe', $live, integrationCode($this->admin), $this->admin))->toThrow(ValidationException::class, 'production')
            ->and(IntegrationSetting::count())->toBe(0);

        app()->detectEnvironment(fn () => 'production');
        $manager->save('stripe', $live, integrationCode($this->admin, true), $this->admin);
        expect(app(Integrations::class)->stripeMode())->toBe('live');
    });
});

describe('secrets stay secret', function () {
    it('stores the secret encrypted, not as plain text', function () {
        app(ManageIntegrations::class)->save('stripe', ['mode' => 'test', 'secret_key' => SK, 'publishable_key' => PK], integrationCode($this->admin), $this->admin);

        $raw = DB::table('integration_settings')->where('key', 'stripe.secret_key')->first();

        expect($raw->secret)->not->toContain(SK)->not->toContain(substr(SK, -8))
            ->and($raw->value)->toBeNull()
            ->and(IntegrationSetting::query()->where('key', 'stripe.secret_key')->sole()->secret)->toBe(SK)
            ->and(DB::table('integration_settings')->where('key', 'stripe.publishable_key')->value('value'))->toBe(PK);
    });

    it('never puts a stored secret in the page HTML or the Livewire payload', function () {
        app(ManageIntegrations::class)->save('stripe', ['mode' => 'test', 'secret_key' => SK, 'webhook_secret' => WH], integrationCode($this->admin), $this->admin);
        $page = $this->get('/admin/integrations')->assertOk()->assertSee('set, ends …'.substr(SK, -4));
        $body = $page->getContent();
        $component = Livewire::test(IntegrationsPage::class)->mountAction('stripe');
        $payload = $component->html().json_encode($component->snapshot).json_encode($component->effects);

        foreach ([SK, WH, substr(SK, 0, -4), substr(WH, 0, -4)] as $secret) {
            expect($body)->not->toContain($secret)
                ->and($payload)->not->toContain($secret);
        }
    });

    it('writes audit rows that say a secret changed but never hold it', function () {
        $manager = app(ManageIntegrations::class);
        $manager->save('stripe', ['mode' => 'test', 'secret_key' => SK], integrationCode($this->admin), $this->admin);
        $manager->save('stripe', ['secret_key' => fakeKey('sk_test', 'SecondSecret9999999')], integrationCode($this->admin, true), $this->admin);
        $manager->clear('stripe', integrationCode($this->admin, true), $this->admin);

        $audits = DB::table('audits')->where('auditable_type', (new IntegrationSetting)->getMorphClass())->get();
        $text = $audits->toJson();

        expect($audits->pluck('event')->unique()->sort()->values()->all())->toBe(['created', 'deleted', 'updated'])
            ->and($text)->not->toContain(substr(SK, -12))->not->toContain(substr(fakeKey('sk_test', 'SecondSecret9999999'), -12))
            ->and($text)->toContain('secret_version')
            ->and($audits->every(fn (object $audit) => (int) $audit->user_id === $this->admin->id))->toBeTrue();
    });
});

describe('the reader', function () {
    it('prefers a saved value, and falls back to the server file value', function () {
        config()->set('services.stripe.secret', fakeKey('sk_test', 'FromEnv1234567890'));
        $reader = app(Integrations::class);

        expect($reader->get('stripe.secret_key'))->toBe(fakeKey('sk_test', 'FromEnv1234567890'))
            ->and($reader->source('stripe.secret_key'))->toBe('server');

        app(ManageIntegrations::class)->save('stripe', ['secret_key' => SK], integrationCode($this->admin), $this->admin);

        expect(app(Integrations::class)->get('stripe.secret_key'))->toBe(SK)
            ->and(app(Integrations::class)->source('stripe.secret_key'))->toBe('saved');

        app(ManageIntegrations::class)->clear('stripe', integrationCode($this->admin, true), $this->admin);

        expect(app(Integrations::class)->get('stripe.secret_key'))->toBe(fakeKey('sk_test', 'FromEnv1234567890'));
    });

    it('is empty with no saved and no server value', function () {
        config()->set('services.stripe.secret', null);
        config()->set('services.stripe.key', '');

        expect(app(Integrations::class)->get('stripe.secret_key'))->toBeNull()
            ->and(app(Integrations::class)->has('stripe.publishable_key'))->toBeFalse()
            ->and(fn () => app(StripeClient::class))->toThrow(LogicException::class, 'not set');
    });

    it('reads a changed key on the next request, for the Stripe client', function () {
        app(ManageIntegrations::class)->save('stripe', ['secret_key' => SK], integrationCode($this->admin), $this->admin);
        $first = app(StripeClient::class);
        expect(app(StripeClient::class))->toBe($first);

        app(ManageIntegrations::class)->save('stripe', ['secret_key' => fakeKey('sk_test', 'NextKey123456789')], integrationCode($this->admin, true), $this->admin);

        expect(app(StripeClient::class)->getApiKey())->toBe(fakeKey('sk_test', 'NextKey123456789'));
    });

    it('treats a secret that cannot be decrypted as not set', function () {
        DB::table('integration_settings')->insert(['key' => 'stripe.secret_key', 'secret' => 'not-encrypted', 'secret_set' => true, 'secret_version' => 1, 'created_at' => now(), 'updated_at' => now()]);
        config()->set('services.stripe.secret', null);

        expect(app(Integrations::class)->get('stripe.secret_key'))->toBeNull();
    });
});

describe('Stripe readers use the setting', function () {
    it('verifies webhooks with the saved signing secret', function () {
        app(ManageIntegrations::class)->save('stripe', ['webhook_secret' => WH], integrationCode($this->admin), $this->admin);
        app()->forgetInstance(Integrations::class);
        config()->set('services.stripe.webhook_secret', fakeKey('whsec', 'fromenv'));

        $post = function (string $secret) {
            [$body, $headers] = signedStripeEvent('ping.unknown', ['id' => 'x'], secret: $secret);

            return test()->call('POST', '/stripe/webhook', [], [], [], ['HTTP_STRIPE_SIGNATURE' => $headers['Stripe-Signature'], 'CONTENT_TYPE' => 'application/json'], $body);
        };

        $post(fakeKey('whsec', 'fromenv'))->assertStatus(400);
        $post(WH)->assertOk();
    });

    it('answers 500 when no signing secret exists at all', function () {
        config()->set('services.stripe.webhook_secret', null);
        [$body, $headers] = signedStripeEvent('ping.unknown', ['id' => 'x']);

        test()->call('POST', '/stripe/webhook', [], [], [], ['HTTP_STRIPE_SIGNATURE' => $headers['Stripe-Signature'], 'CONTENT_TYPE' => 'application/json'], $body)->assertStatus(500);
    });
});

describe('test connection', function () {
    it('asks Stripe for the balance with the key in use and reports the mode', function () {
        $stripe = fakeStripe();
        Livewire::test(IntegrationsPage::class)->callAction('testStripe')->assertNotified('Stripe answered');

        expect($stripe->callsTo('GET', '/v1/balance'))->toHaveCount(1);
    });

    it('reports a Stripe refusal without echoing the key', function () {
        $stripe = fakeStripe();
        $key = fakeKey('sk_test', 'BrokenKey123456789');
        config()->set('services.stripe.secret', $key);
        app()->forgetInstance(StripeClient::class);
        $stripe->balanceRejectMessage = "Invalid API Key provided: {$key}";

        // The whole body is checked: only the status, never Stripe's text, which holds the key.
        Livewire::test(IntegrationsPage::class)->callAction('testStripe')
            ->assertNotified(Notification::make()->danger()->title('Not changed')->body('Stripe refused the connection (status 401). Check the secret key.')->persistent());
    });

    it('shows the reason, not an error page, when the key in use is a live key outside production', function () {
        config()->set('services.stripe.secret', fakeKey('sk_live', 'FromEnv1234567890'));
        app()->forgetInstance(StripeClient::class);

        Livewire::test(IntegrationsPage::class)->callAction('testStripe')
            ->assertNotified(Notification::make()->danger()->title('Not changed')->body('Only a Stripe test key may be used outside production.')->persistent());
    });

    it('shows the reason when there is no key at all', function () {
        config()->set('services.stripe.secret', null);

        Livewire::test(IntegrationsPage::class)->callAction('testStripe')
            ->assertNotified(Notification::make()->danger()->title('Not changed')->body('There is no Stripe secret key yet.')->persistent());
    });
});

describe('Stripe client and events', function () {
    it('refuses a non-test secret key outside production, from the database or from the server file', function () {
        config()->set('services.stripe.secret', fakeKey('sk_live', 'FromEnv1234567890'));
        expect(fn () => app(StripeClient::class))->toThrow(LogicException::class, 'test key');

        DB::table('integration_settings')->insert(['key' => 'stripe.secret_key', 'secret' => encrypt(fakeKey('sk_live', 'FromDb1234567890')), 'secret_set' => true, 'secret_version' => 1, 'created_at' => now(), 'updated_at' => now()]);
        app()->forgetInstance(StripeClient::class);
        app()->forgetInstance(Integrations::class);
        expect(fn () => app(StripeClient::class))->toThrow(LogicException::class, 'test key');

        app()->detectEnvironment(fn () => 'production');
        app()->forgetInstance(StripeClient::class);
        expect(app(StripeClient::class))->toBeInstanceOf(StripeClient::class);
    });

    it('allows test and restricted test keys outside production', function (string $key) {
        config()->set('services.stripe.secret', $key);
        app()->forgetInstance(StripeClient::class);

        expect(app(StripeClient::class)->getApiKey())->toBe($key);
    })->with([fakeKey('sk_test', 'AbCdEf1234567890'), fakeKey('rk_test', 'AbCdEf1234567890')]);

    it('ignores an event whose livemode differs from the configured mode', function () {
        $contract = contractWithVersion();
        $orders = new StubPayableOrders;
        app()->instance(PayableOrders::class, $orders);
        $orders->add(10, $contract->id, 5000, intent: 'pi_1', lines: [101 => 5000]);
        $intent = ['id' => 'pi_1', 'object' => 'payment_intent', 'amount' => 5000, 'amount_received' => 5000, 'currency' => 'aud', 'status' => 'succeeded',
            'metadata' => ['order_id' => '10', 'contract_id' => (string) $contract->id]];
        $send = function (bool $livemode, string $id) use ($intent) {
            [$body, $headers] = signedStripeEvent('payment_intent.succeeded', $intent, $id, livemode: $livemode);

            return test()->call('POST', '/stripe/webhook', [], [], [], ['HTTP_STRIPE_SIGNATURE' => $headers['Stripe-Signature'], 'CONTENT_TYPE' => 'application/json'], $body)->assertOk();
        };

        $send(true, 'evt_live_1'); // the site is in test mode
        expect(StripeEvent::query()->where('stripe_event_id', 'evt_live_1')->value('outcome'))->toBe('ignored:livemode_mismatch')
            ->and($orders->position(10))->toBe(OrderPaymentPosition::AwaitingPayment);

        $send(false, 'evt_test_1');
        expect(StripeEvent::query()->where('stripe_event_id', 'evt_test_1')->value('outcome'))->not->toStartWith('ignored:livemode');
    });

    it('ignores a test event when the site is in live mode', function () {
        app()->detectEnvironment(fn () => 'production');
        app(ManageIntegrations::class)->save('stripe', ['mode' => 'live', 'secret_key' => fakeKey('sk_live', 'AbCdEf1234567890')], integrationCode($this->admin), $this->admin);
        [$body, $headers] = signedStripeEvent('payment_intent.succeeded', ['id' => 'pi_9', 'metadata' => []], 'evt_t_9');

        test()->call('POST', '/stripe/webhook', [], [], [], ['HTTP_STRIPE_SIGNATURE' => $headers['Stripe-Signature'], 'CONTENT_TYPE' => 'application/json'], $body)->assertOk();

        expect(StripeEvent::query()->where('stripe_event_id', 'evt_t_9')->value('outcome'))->toBe('ignored:livemode_mismatch');
    });

    it('treats every event as test mode outside production, even with a live key and a live event', function () {
        config()->set('services.stripe.secret', fakeKey('sk_live', 'FromEnv1234567890'));
        [$body, $headers] = signedStripeEvent('payment_intent.succeeded', ['id' => 'pi_9', 'metadata' => []], 'evt_live_env', livemode: true);

        expect(app(Integrations::class)->stripeMode())->toBe('test');

        // The live key is refused by the Stripe client outside production; the mode check must hold even where a client exists.
        app()->instance(StripeClient::class, new StripeClient(fakeKey('sk_test', 'Placeholder1234')));

        test()->call('POST', '/stripe/webhook', [], [], [], ['HTTP_STRIPE_SIGNATURE' => $headers['Stripe-Signature'], 'CONTENT_TYPE' => 'application/json'], $body)->assertOk();

        expect(StripeEvent::query()->where('stripe_event_id', 'evt_live_env')->value('outcome'))->toBe('ignored:livemode_mismatch');
    });

    it('logs a livemode mismatch with only the event id and type', function () {
        Log::spy();
        [$body, $headers] = signedStripeEvent('payment_intent.succeeded', ['id' => 'pi_secret_9', 'metadata' => ['note' => 'private']], 'evt_log_1', livemode: true);

        test()->call('POST', '/stripe/webhook', [], [], [], ['HTTP_STRIPE_SIGNATURE' => $headers['Stripe-Signature'], 'CONTENT_TYPE' => 'application/json'], $body)->assertOk();

        Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context = []) => $context === ['event' => 'evt_log_1', 'type' => 'payment_intent.succeeded'])->once();
    });
});

describe('after the app key changes', function () {
    it('replaces a saved secret that can no longer be decrypted, and audits the swap', function () {
        $foreign = (new Encrypter(random_bytes(32), 'AES-256-CBC'))->encryptString(SK);
        DB::table('integration_settings')->insert(['key' => 'stripe.secret_key', 'secret' => $foreign, 'secret_set' => true, 'secret_version' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $new = fakeKey('sk_test', 'ReplacementAfterKeyChange');

        app(ManageIntegrations::class)->save('stripe', ['mode' => 'test', 'secret_key' => $new], integrationCode($this->admin), $this->admin);

        expect(app(Integrations::class)->get('stripe.secret_key'))->toBe($new)
            ->and(IntegrationSetting::query()->where('key', 'stripe.secret_key')->count())->toBe(1)
            ->and(DB::table('audits')->where('auditable_type', (new IntegrationSetting)->getMorphClass())->pluck('event')->sort()->values()->all())->toContain('deleted', 'created');
    });

    it('still clears a saved secret that can no longer be decrypted, and the audit never tries to read it', function () {
        $foreign = (new Encrypter(random_bytes(32), 'AES-256-CBC'))->encryptString(SK);
        DB::table('integration_settings')->insert(['key' => 'stripe.secret_key', 'secret' => $foreign, 'secret_set' => true, 'secret_version' => 1, 'created_at' => now(), 'updated_at' => now()]);
        config()->set('services.stripe.secret', null);

        expect(app(Integrations::class)->get('stripe.secret_key'))->toBeNull();

        app(ManageIntegrations::class)->clear('stripe', integrationCode($this->admin), $this->admin);

        expect(IntegrationSetting::count())->toBe(0)
            ->and(DB::table('audits')->where('auditable_type', (new IntegrationSetting)->getMorphClass())->where('event', 'deleted')->count())->toBe(1);
    });
});

describe('ShipStation (Task 16A)', function () {
    it('saves the store id and keeps the API secrets write-only', function () {
        app(ManageIntegrations::class)->save('shipstation', ['api_key' => 'test-key-1234', 'api_secret' => 'test-secret-1234', 'store_id' => '4242'], integrationCode($this->admin), $this->admin);

        expect(app(Integrations::class)->get('shipstation.store_id'))->toBe('4242')
            ->and(app(ShipStationSettings::class)->isReady())->toBeTrue();
        Livewire::test(IntegrationsPage::class)->assertSee('Store id: 4242')->assertDontSee('test-secret-1234');
    });

    it('refuses a store id that is not a number', function () {
        expect(fn () => app(ManageIntegrations::class)->save('shipstation', ['store_id' => '12ab'], integrationCode($this->admin), $this->admin))->toThrow(ValidationException::class);
    });

    it('makes a webhook token with a fresh code, stores it as a secret, shows the address once and replaces the old token', function () {
        $page = Livewire::test(IntegrationsPage::class);
        $page->callAction('shipstationToken', data: ['code' => '000000'])->assertNotified('Not changed');
        expect(app(Integrations::class)->has('shipstation.webhook_token'))->toBeFalse();

        $first = app(ManageIntegrations::class)->regenerateShipStationToken(integrationCode($this->admin), $this->admin);
        $second = app(ManageIntegrations::class)->regenerateShipStationToken(integrationCode($this->admin, true), $this->admin);

        expect($first)->not->toBe($second)->and(strlen($second))->toBe(48)
            ->and(app(Integrations::class)->get('shipstation.webhook_token'))->toBe($second)
            ->and(IntegrationSetting::query()->where('key', 'shipstation.webhook_token')->sole()->getRawOriginal('secret'))->not->toContain($second)
            ->and(json_encode(DB::table('audits')->where('auditable_type', IntegrationSetting::class)->get()))->not->toContain($second);
    });

    it('refuses the token action to a person who is not a super admin, and to no code', function () {
        expect(fn () => app(ManageIntegrations::class)->regenerateShipStationToken(null, $this->admin))->toThrow(ValidationException::class);

        $other = signedIn(staffWith(StaffPermissions::names()));
        expect(fn () => app(ManageIntegrations::class)->regenerateShipStationToken('123456', $other))->toThrow(AuthorizationException::class);
    });
});
