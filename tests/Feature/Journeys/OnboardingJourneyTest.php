<?php

use App\Auth\ClientPermissions as P;
use App\Auth\Notifications\ClientInvited;
use App\Auth\TermsAcceptance;
use App\ContractEngine\AccountAddresses;
use App\ContractEngine\ContractParts;
use App\ContractEngine\ContractPublisher;
use App\Enums\AllowanceMode;
use App\Enums\ContractPartName;
use App\Enums\ContractStatus;
use App\Enums\OrderState;
use App\Filament\Auth\Login;
use App\Filament\Client\Pages\AcceptTerms;
use App\Filament\Client\Pages\CheckoutPage;
use App\Filament\Client\Pages\OrderApprovalsInbox;
use App\Filament\Client\Resources\People\Pages\ManagePeople;
use App\Filament\Client\Resources\Roles\Pages\ManageClientRoles;
use App\Filament\Staff\Pages\AccountsPage;
use App\Filament\Staff\Pages\ContractList;
use App\Http\Middleware\ClientPanelAccess;
use App\Invoicing\InvoiceGenerator;
use App\Lunar\Cart\ContractCart;
use App\Lunar\ReferenceData;
use App\Lunar\Staff\ContractCatalogueWrites;
use App\Lunar\Staff\ProductWrites;
use App\Lunar\Staff\StockWrites;
use App\Lunar\Staff\VariantWrites;
use App\Models\Account;
use App\Models\ClientRole;
use App\Models\Contract;
use App\Models\Membership;
use App\Models\OrderApproval;
use App\Models\OrderDetail;
use App\Models\User;
use App\Orders\OrderApprovals;
use App\Orders\OrderRefused;
use App\Support\ContractContext;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Lunar\Models\Channel;
use Lunar\Models\ProductType;

/**
 * The first day of a new client, start to finish, through the real screens and services only:
 * staff create a contract (which makes its head office), set it up and publish it through
 * ContractPublisher, invite the main admin, who accepts and builds a role and invites an
 * employee, who accepts. The journey then goes on: staff stock the shop and price it, the employee signs
 * in, orders, the main admin approves, ShipStation ships, the portal records delivery and the contract
 * is invoiced. Nothing here seeds a membership, a role, a product, a version or an order by a helper.
 */
it('takes a new client from a staff-created contract to a signed-up employee', function () {
    Notification::fake();
    fakeBreachCheck();
    $shipStation = fakeShipStation();
    configureShipStation();
    app(ReferenceData::class)->provision(); // AUD, English, GST and a product type, from the real seeder
    Channel::factory()->create(['default' => true]); // Lunar's installer makes the sales channel on a real site
    $password = 'a long and fresh passphrase';

    // 1. Staff create the contract on the contracts list.
    Filament::setCurrentPanel(Filament::getPanel('lunar'));
    $staff = signedIn(staffWith(['ViewAny:Contract', 'Create:Contract', 'Update:Contract', 'Publish:Contract', 'ViewAny:ContractVersion', 'ViewAny:Account', 'Create:Membership', 'Update:Account', 'Create:Product', 'Update:Product', 'Create:ProductVariant', 'Update:ProductStock', 'Update:ContractProduct', 'Update:ContractPrice', 'ViewAny:ContractCatalogue']));

    Livewire::test(ContractList::class)->callAction('create', ['name' => 'Harbour Hotels 2027'])->assertHasNoActionErrors();
    $contract = Contract::query()->where('name', 'Harbour Hotels 2027')->firstOrFail();
    expect($contract->status)->toBe(ContractStatus::Draft);
    $head = inContract($contract, fn () => Account::query()->whereNull('parent_id')->sole());

    // The first publish needs a product and a main admin (the invitation stays held until then), so staff stock the shop and invite the admin first.
    // 2b. Staff stock the shop through the catalogue services: a product, a size, stock, the contract's selection and its price,
    //     and the head office's delivery address.
    $variant = inContract($contract, function () use ($contract, $head, $staff) {
        $product = app(ProductWrites::class)->create(['name' => 'Chef jacket', 'description' => 'Cotton chef jacket', 'status' => 'published', 'product_type_id' => ProductType::query()->firstOrFail()->getKey()]);
        $variant = app(VariantWrites::class)->create($product, ['sku' => 'JACKET-M']);
        app(StockWrites::class)->set($variant, 50, 'Opening stock');
        $writes = app(ContractCatalogueWrites::class);
        $writes->setProducts($contract, [$product->getKey()]);
        $writes->setVariants($contract, $product, [$variant->getKey()]);
        $writes->setPrice($contract, $variant, 2500, 'Contract price'); // $25.00 plus GST: $27.50 a jacket
        app(AccountAddresses::class)->save($head, [
            'address_recipient' => 'Harbour Hotels', 'address_line_one' => '1 Harbour Street', 'address_suburb' => 'Sydney', 'address_state' => 'NSW',
            'address_postcode' => '2000', 'address_phone' => '02 9000 0000', 'is_sub_agent' => false,
        ], $staff);

        return $variant;
    });

    // 3. Staff invite the main admin into the head office.
    Livewire::withQueryParams(['contract' => $contract->slug])->test(AccountsPage::class)
        ->callAction('inviteMainAdmin', ['name' => 'Mia Manager', 'email' => 'mia@harbour.test', 'account_id' => $head->id])
        ->assertNotified('Invitation saved. It is held until you publish.');

    // 2. Staff fill in every part with ContractParts::save and publish with ContractPublisher.
    // The employer pays for what people order, and the client's admin approves it. Invoices go out 14 days after delivery.
    $setup = [
        'basic_info' => [['type' => 'client_details', 'data' => ['client_name' => 'Harbour Hotels 2027']], ['type' => 'contract_dates', 'data' => ['ends_on' => null]]],
        // People and places is a required section (piece 2): the new contract starts with its settings, and a save cannot drop them.
        'people_accounts' => [...builderBlocks()['people_accounts'], ['type' => 'structure_limits', 'data' => limitsBlock()]],
        'client_access' => [['type' => 'access_ceiling', 'data' => ['permissions' => P::all()]]],
        'payments' => [['type' => 'who_pays', 'data' => ['payer_model' => 'employer', 'card_extras_allowed' => false]]],
        'ordering' => [['type' => 'who_can_order', 'data' => ['who_orders' => 'both', 'order_edit_hours' => 24]], ['type' => 'approval', 'data' => ['mode' => 'client_admin', 'expiry_days' => 14]]],
        'invoices' => [['type' => 'invoice_schedule', 'data' => ['billing_cycle_days' => 14, 'recipient_name' => 'Accounts', 'recipient_email' => 'accounts@harbour.test', 'payment_terms_days' => 14]]],
    ];
    $version = inContract($contract, function () use ($setup, $staff) {
        foreach (builderBlocks($setup) as $part => $blocks) {
            $name = ContractPartName::from($part);
            app(ContractParts::class)->save($name, $blocks, $staff, app(ContractParts::class)->token($name));
        }

        return app(ContractPublisher::class)->publish(now('Australia/Sydney')->toDateString(), AllowanceMode::NextReset, $staff, app(ContractParts::class)->stateToken());
    });
    expect($version->contract_id)->toBe($contract->id)->and($contract->fresh()->status)->toBe(ContractStatus::Live);

    $adminUser = User::query()->where('email', 'mia@harbour.test')->firstOrFail();
    $adminLink = null;
    Notification::assertSentTo($adminUser, ClientInvited::class, function (ClientInvited $mail) use (&$adminLink) {
        $adminLink = $mail->url;

        return true;
    });

    // 4. The admin opens the link as a guest and sets a password.
    auth('web')->logout();
    auth('staff')->logout();
    app(ContractContext::class)->clear();
    $this->get($adminLink)->assertOk();
    $this->post($adminLink, ['password' => $password, 'password_confirmation' => $password, 'terms' => '1', 'terms_version' => TermsAcceptance::VERSION])->assertRedirect('/login');
    expect($adminUser->fresh()->activated_at)->not->toBeNull()->and(Hash::check($password, $adminUser->fresh()->password))->toBeTrue();

    // 5. The admin, signed in to the client portal, builds a role and invites an employee.
    usePanel('portal');
    $admin = inContract($contract, fn () => Membership::query()->where('user_id', $adminUser->id)->sole());
    expect($admin->is_main_admin)->toBeTrue()->and($admin->account_id)->toBe($head->id);
    actAs($admin);
    app(ContractContext::class)->clear();
    // The terms were ticked on the invitation page, so the portal goes straight on to the authenticator.
    expect(app(TermsAcceptance::class)->hasAccepted($adminUser->fresh()))->toBeTrue();
    // The portal then asks for authenticator-app MFA. The enrolment is saved through the panel's own provider, as its set-up page does.
    $this->get('/')->assertRedirect('/multi-factor-authentication/set-up');
    Filament::getPanel('portal')->getMultiFactorAuthenticationProviders()['app']->saveSecret($adminUser->fresh(), 'JBSWY3DPEHPK3PXP');
    // Enrolling advances the session version, so the admin's session is renewed, as a fresh sign-in would.
    actAs($admin);
    $this->withSession([ClientPanelAccess::SESSION_VERSION => (int) $adminUser->fresh()->session_version]);
    $this->get('/')->assertOk();
    app(ContractContext::class)->set($contract);

    Livewire::test(ManageClientRoles::class)
        ->callAction('create', ['name' => 'Team member', 'level' => 10, 'permissions' => [P::ORDER_OWN]])
        ->assertHasNoActionErrors();
    $role = inContract($contract, fn () => ClientRole::query()->where('name', 'Team member')->sole());

    Livewire::test(ManagePeople::class)
        ->callAction('invite', ['name' => 'Eli Employee', 'email' => 'eli@harbour.test', 'account_id' => $head->id, 'role_id' => $role->id])
        ->assertHasNoActionErrors();

    $employeeUser = User::query()->where('email', 'eli@harbour.test')->firstOrFail();
    $employeeLink = null;
    Notification::assertSentTo($employeeUser, ClientInvited::class, function (ClientInvited $mail) use (&$employeeLink) {
        $employeeLink = $mail->url;

        return true;
    });

    // 6. The employee accepts.
    auth('web')->logout();
    app(ContractContext::class)->clear();
    $this->post($employeeLink, ['password' => $password, 'password_confirmation' => $password, 'terms' => '1', 'terms_version' => TermsAcceptance::VERSION])->assertRedirect('/login');

    $employee = inContract($contract, fn () => Membership::query()->where('user_id', $employeeUser->id)->sole());
    expect($employeeUser->fresh()->activated_at)->not->toBeNull()
        ->and($employee->isActive())->toBeTrue()
        ->and($employee->is_main_admin)->toBeFalse()
        ->and($employee->client_role_id)->toBe($role->id);

    // 7. The employee signs in through the sign-in page with the password they chose, accepts the terms
    //    and enrols an authenticator app, as the admin did.
    auth('web')->logout();
    app(ContractContext::class)->clear();
    Livewire::test(Login::class)->fillForm(['email' => 'eli@harbour.test', 'password' => $password])->call('authenticate')->assertHasNoFormErrors();
    expect(auth('web')->id())->toBe($employeeUser->id);

    actAs($employee);
    app(ContractContext::class)->set($contract);
    Livewire::test(AcceptTerms::class)->call('accept');
    app(ContractContext::class)->clear();
    Filament::getPanel('portal')->getMultiFactorAuthenticationProviders()['app']->saveSecret($employeeUser->fresh(), 'JBSWY3DPEHPK3PXP');
    actAs($employee);
    $this->withSession([ClientPanelAccess::SESSION_VERSION => (int) $employeeUser->fresh()->session_version]);
    $this->get('/')->assertOk();
    app(ContractContext::class)->set($contract);

    // 8. The employee orders 2 jackets ($55.00, GST $5.00) through the cart and the checkout page. The employer pays, so there is no card.
    app(ContractCart::class)->add($variant->getKey(), 2);
    Livewire::test(CheckoutPage::class)->assertSet('wearerId', $employee->id)->call('placeOrder')->assertHasNoErrors();
    $order = OrderDetail::query()->sole();
    expect([$order->employer_total_cents, $order->card_total_cents, $order->gst_total_cents])->toBe([5500, 0, 500])
        ->and($order->state)->toBe(OrderState::AwaitingApproval)
        ->and($order->wearer_membership_id)->toBe($employee->id);

    // 9. The approver the contract names, the client admin, sees the order and approves it. The employee cannot.
    actAs($employee);
    expect(fn () => app(OrderApprovals::class)->approve($order->order_id, $employee))->toThrow(OrderRefused::class);
    actAs($admin);
    Livewire::test(OrderApprovalsInbox::class)->callTableAction('approve', orderOf($order->order_id), data: ['note' => 'Welcome to the team'])->assertNotified('Order approved');
    expect(stateOf($order->order_id))->toBe('approved')
        ->and(OrderApproval::query()->where('order_id', $order->order_id)->sole()->decided_by_membership_id)->toBe($admin->id);

    // 10. ShipStation ships it, and the portal records delivery on 11 March 2027 (Sydney).
    demoShipAndDeliver(['contract' => $contract], $shipStation, $order->order_id);

    // 11. Delivered 11 March, billable 14 days later: the whole order is on the employer's invoice, to the cent.
    $result = inContract($contract, fn (): array => app(InvoiceGenerator::class)->run(CarbonImmutable::parse('2027-03-24 04:30:00', 'Australia/Sydney')));
    expect($result['billed_units'])->toBe(0);
    $result = inContract($contract, fn (): array => app(InvoiceGenerator::class)->run(CarbonImmutable::parse('2027-03-25 04:30:00', 'Australia/Sydney')));
    $draft = inContract($contract, fn () => invoicesNow()->sole()->load('lines'));
    expect($result['billed_units'])->toBe(2)->and([$draft->total_cents, $draft->gst_cents])->toBe([5500, 500])
        ->and($draft->lines->sole()->order_id)->toBe($order->order_id);

    $sent = inContract($contract, fn () => asStaffSend($draft));
    expect($sent->status)->toBe('sent')->and($sent->number)->toBe('INV-000001')->and($sent->recipient_email)->toBe('accounts@harbour.test');
});
