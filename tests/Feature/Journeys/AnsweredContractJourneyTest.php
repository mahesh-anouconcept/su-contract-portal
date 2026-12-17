<?php

use App\Allowances\AllowanceRules;
use App\Allowances\Allowances;
use App\Auth\ClientInvitations;
use App\Auth\ClientPermissions as P;
use App\Auth\Recipients;
use App\Auth\StaffRoles;
use App\Auth\TermsAcceptance;
use App\ContractEngine\AccountAddresses;
use App\ContractEngine\AccountTree;
use App\ContractEngine\Components\GoLiveChecklist;
use App\ContractEngine\ContractParts;
use App\ContractEngine\ContractPublisher;
use App\ContractEngine\ContractRulesRefused;
use App\ContractEngine\Guided\GuidedContract;
use App\Enums\AllowanceMode;
use App\Enums\ContractPartName;
use App\Enums\ContractStatus;
use App\Filament\Staff\Pages\ContractBlueprint;
use App\Filament\Staff\Pages\NewContractAssistant;
use App\Invoicing\InvoiceGenerator;
use App\Lunar\Models\ContractProduct;
use App\Lunar\Models\ProductVariant;
use App\Lunar\ReferenceData;
use App\Lunar\Staff\ContractCatalogueWrites;
use App\Models\Account;
use App\Models\AllowanceGroup;
use App\Models\ClientRole;
use App\Models\Contract;
use App\Models\ContractPart;
use App\Models\ContractVersion;
use App\Models\Invoice;
use App\Models\Membership;
use App\Models\OrderApproval;
use App\Models\OrderDetail;
use App\Models\UserInvitation;
use App\Orders\Checkout;
use App\Orders\OrderApprovals;
use App\Orders\OrderExits;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Lunar\FieldTypes\Number;
use Lunar\FieldTypes\Text;
use Lunar\FieldTypes\TranslatedText;
use Lunar\Models\Channel;
use Lunar\Models\Product;
use Lunar\Models\TaxClass;

/*
 * The questionnaire's answers drive the rest of the site (owner, 17/12/2026: "a choice that is stored but does nothing is a broken link").
 * Each journey starts from answers, builds the contract with GuidedContract, fills only what no answer can default (the limit amounts, products
 * and prices, the main contact and the people) through the real services, publishes it with ContractPublisher, and then orders through the real
 * cart and Checkout::place. Nothing here writes an order, a ledger entry or an approval by hand. Prices: a Polo is $10.00 plus GST ($11.00), a Cap
 * $5.00 plus GST ($5.50).
 */

beforeEach(function () {
    app(StaffRoles::class)->seedRoles();
    usePanel('lunar');
    Notification::fake();
    $this->fake = fakeShipStation();
    configureShipStation();
    config(['emails.alert_to' => 'ops@example.test']);
});

/** Replaces (or adds) the data of one engine block of a part, through the builder's own save. */
function answeredBlock(ContractPartName $name, string $type, array $data, $by): void
{
    $parts = app(ContractParts::class);
    $blocks = [];
    $found = false;

    foreach ($parts->all()[$name->value]->blocks ?? [] as $block) {
        if ($block['type'] === $type) {
            $block['data'] = [...$block['data'], ...$data];
            $found = true;
        }

        $blocks[] = $block;
    }

    $found || $blocks[] = ['type' => $type, 'key' => null, 'data' => $data];
    $parts->save($name, $blocks, $by, $parts->token($name));
}

/** A product with one variant, sold by the contract at $cents (before GST) through the staff catalogue grid. */
function answeredProduct(Contract $contract, string $name, int $cents, $by): ProductVariant
{
    $product = Product::factory()->create(['status' => 'published', 'attribute_data' => collect(['name' => new TranslatedText(collect(['en' => new Text($name)]))])]);
    $variant = ProductVariant::factory()->for($product, 'product')->create(['sku' => fake()->unique()->bothify('ANS-####'), 'tax_class_id' => TaxClass::query()->where('default', true)->value('id'), 'stock' => 100, 'purchasable' => 'in_stock']);
    $writes = app(ContractCatalogueWrites::class);
    $writes->addProducts($contract, [$product->id], 'journey');
    $writes->saveGrid($contract, [$variant->id => ['wasSold' => true, 'before' => null, 'sell' => true, 'price' => $cents]], 'journey');

    return $variant;
}

/** A person who has accepted their invitation: the sign-in, one-time-code app and terms are done. */
function answeredActivated(Membership $person): Membership
{
    $person->user->forceFill(['activated_at' => now(), 'app_authentication_secret' => 'JBSWY3DPEHPK3PXP', 'terms_accepted_at' => now(), 'terms_version' => TermsAcceptance::VERSION])->save();

    return $person->fresh();
}

/**
 * The answers become a contract (GuidedContract). Then only what no answer can default is filled, through the real services: the main contact,
 * what a client may do, products and prices, return reasons, the invoice cycle and recipient, and the delivery address of each place.
 *
 * @param  array<string, mixed>  $answers
 * @return array<string, mixed> by, contract, head, east, west (accounts), cap and polo (variants), admin (main admin membership)
 */
function answeredContract(array $answers, ?Closure $before = null): array
{
    app(ReferenceData::class)->provision();
    Channel::query()->where('default', true)->exists() || Channel::factory()->create(['default' => true]);
    $by = signedIn(superAdmin());
    $contract = app(GuidedContract::class)->build($answers, $by);
    $w = ['by' => $by, 'contract' => $contract];

    inContract($contract, function () use (&$w, $by, $contract, $answers, $before) {
        $w['head'] = Account::query()->whereNull('parent_id')->sole();

        if (($answers['org'] ?? 'one') !== 'one') {
            $w['east'] = app(AccountTree::class)->addBranch($w['head']->id, 'East', $by);
            $w['west'] = app(AccountTree::class)->addBranch($w['head']->id, 'West', $by);
        }

        foreach (['head', 'east', 'west'] as $place) {
            isset($w[$place]) && app(AccountAddresses::class)->save($w[$place], ['is_sub_agent' => false, 'address_recipient' => 'Store manager', 'address_line_one' => '1 '.$w[$place]->name.' Street', 'address_suburb' => 'Parramatta', 'address_state' => 'NSW', 'address_postcode' => '2150'], $by);
        }

        answeredBlock(ContractPartName::BasicInfo, 'client_details', ['contact_name' => 'Ada Admin', 'contact_email' => 'ada@example.test'], $by);
        answeredBlock(ContractPartName::ClientAccess, 'access_ceiling', ['permissions' => P::all()], $by);
        answeredBlock(ContractPartName::ProductsPrices, 'products', ['price_display' => 'show'], $by);
        answeredBlock(ContractPartName::Returns, 'returns', ['return_days' => 30, 'reasons' => ['Wrong size', 'Changed my mind']], $by);
        answeredBlock(ContractPartName::Invoices, 'invoice_schedule', ['billing_cycle_days' => 14, 'recipient_mode' => 'main_contact', 'payment_terms_days' => 14], $by);
        $w['polo'] = answeredProduct($contract, 'Polo shirt', 1000, $by);
        $w['cap'] = answeredProduct($contract, 'Cap', 500, $by);
        $w['admin'] = app(ClientInvitations::class)->inviteMainAdmin($contract, 'Ada Admin', 'ada@example.test', $w['head']->id, $by);
        $before !== null && $before($w, $by);
    });

    return $w;
}

/** The stored data of the first engine block of a type, in any part of the contract. */
function answeredParts(Contract $contract): array
{
    return inContract($contract, fn (): array => ContractPart::query()->get()->mapWithKeys(fn ($part): array => [$part->part->value => $part->blocks])->all());
}

function answeredData(array $parts, string $type): ?array
{
    foreach ($parts as $blocks) {
        foreach ($blocks as $block) {
            if ($block['type'] === $type) {
                return $block['data'];
            }
        }
    }

    return null;
}

/** Publishes the contract the way the staff page does. Returns nothing: the contract is live when it works. */
function answeredGoLive(array $w): void
{
    inContract($w['contract'], function () use ($w): void {
        expect(app(ContractPublisher::class)->missing())->toBe([])->and(app(ContractPublisher::class)->blockers())->toBe([]);
        app(ContractPublisher::class)->publish(now('Australia/Sydney')->toDateString(), AllowanceMode::NextReset, $w['by'], app(ContractParts::class)->stateToken());
        app(Allowances::class)->start($w['admin'] = answeredActivated($w['admin']->fresh()));
    });
}

/** The person puts items in their cart and checks out through the real checkout, for themselves or for $wearer, at the place of that person. */
function answeredCheckout(Membership $buyer, array $lines, ?Membership $wearer = null, ?string $deliveryKey = null): OrderDetail
{
    $wearer ??= $buyer;

    foreach ($lines as [$variant, $quantity]) {
        stockCart($buyer, $variant, $quantity);
    }

    actAs($buyer);

    return app(Checkout::class)->place($wearer->id, $deliveryKey ?? 'branch:'.$wearer->account_id, [], (string) Str::uuid());
}

describe('profile A: one place, everyone, company up to a money limit, card past it, differs by job title', function () {
    it('limits each person’s money by their job title, takes the rest by card, gives it back on cancel and return, and invoices head office', function () {
        $w = answeredContract(
            ['name' => 'Alpha Care', 'org' => 'one', 'who' => 'people', 'pays' => 'allowance', 'unit' => ['money'], 'above' => 'card', 'diff' => 'job_title'],
            function (array &$w, $by): void {
                $money = AllowanceGroup::query()->where('unit', 'money')->sole();
                // The limit is the one thing no answer can default: $50.00 a year for a Chef, $10.00 for anyone else with a job title.
                app(AllowanceRules::class)->saveRules($money, [
                    ['kind' => 'replacement', 'amount_cents' => 5000, 'job_role' => 'Chef'],
                    ['kind' => 'replacement', 'amount_cents' => 1000, 'job_role' => 'Waiter'],
                ], $by);
                $w['money'] = $money;
                $role = ClientRole::factory()->create(['name' => 'User', 'level' => 10, 'permissions' => [P::ORDER_OWN, P::VIEW_ORDERS]]);
                $w['chef'] = app(ClientInvitations::class)->inviteNewByStaff($w['contract'], 'Chef Charlie', 'charlie@example.test', $w['head']->id, $role->id, $by, send: false);
                $w['waiter'] = app(ClientInvitations::class)->inviteNewByStaff($w['contract'], 'Waiter Wendy', 'wendy@example.test', $w['head']->id, $role->id, $by, send: false);
                $w['chef']->forceFill(['job_role' => 'Chef'])->save();
                $w['waiter']->forceFill(['job_role' => 'Waiter'])->save();
            },
        );

        // The answers are the settings.
        inContract($w['contract'], function () use ($w) {
            $parts = answeredParts($w['contract']);
            expect(answeredData($parts, 'who_pays'))->toMatchArray(['payer_model' => 'allowance', 'card_extras_allowed' => true])
                ->and(answeredData($parts, 'approval')['mode'])->toBe('none')
                ->and(answeredData($parts, 'delivery')['destinations'])->toBe(['branch'])
                ->and(AllowanceGroup::query()->where('unit', 'money')->count())->toBe(1);
        });

        answeredGoLive($w);
        inContract($w['contract'], function () use (&$w) {
            foreach (['chef', 'waiter'] as $who) {
                $w[$who] = answeredActivated($w[$who]->fresh());
                app(Allowances::class)->start($w[$who]);
            }

            // The limit follows the job title.
            expect(figures($w['chef'], $w['money'])[0])->toBe(5000)->and(figures($w['waiter'], $w['money'])[0])->toBe(1000);

            // Four Polos ($44.00) fit inside the Chef's $50.00: the company pays all of it, so no card, no approval.
            $first = answeredCheckout($w['chef'], [[$w['polo'], 4]]);
            expect([$first->employer_total_cents, $first->card_total_cents])->toBe([4400, 0])
                ->and(stateOf($first->order_id))->toBe('approved')
                ->and(figures($w['chef'], $w['money']))->toBe([600, 4400, 0]);

            // The next Polo costs $11.00 and only $6.00 is left: over the limit pays by card (nothing is reserved).
            $second = answeredCheckout($w['chef'], [[$w['polo'], 1]]);
            expect([$second->employer_total_cents, $second->card_total_cents])->toBe([0, 1100])
                ->and(stateOf($second->order_id))->toBe('awaiting_payment')
                ->and(figures($w['chef'], $w['money']))->toBe([600, 4400, 0]);

            // The Waiter's $10.00 does not cover a $11.00 Polo, but covers a Cap ($5.50): the Cap is the company's, the Polo is the card's.
            $third = answeredCheckout($w['waiter'], [[$w['polo'], 1], [$w['cap'], 1]]);
            expect([$third->employer_total_cents, $third->card_total_cents])->toBe([550, 1100])
                ->and(figures($w['waiter'], $w['money']))->toBe([450, 550, 0]);

            // Delivery goes only to the answered place: the person's home is not offered, so it is refused.
            stockCart($w['waiter'], $w['cap'], 1);
            actAs($w['waiter']);
            expect(fn () => app(Checkout::class)->place($w['waiter']->id, 'person', [], (string) Str::uuid()))->toThrow(ContractRulesRefused::class, 'delivery addresses your contract allows');

            // A Cap ($5.50) fits in the $6.00 left: reserved, then given back when the chef cancels it.
            $cap = answeredCheckout($w['chef'], [[$w['cap'], 1]]);
            expect([$cap->employer_total_cents, $cap->card_total_cents])->toBe([550, 0])->and(figures($w['chef'], $w['money']))->toBe([50, 4950, 0]);
            actAs($w['chef']);
            expect(app(OrderExits::class)->cancel($cap->order_id, $w['chef'], 'Changed my mind'))->toBeTrue()
                ->and(figures($w['chef'], $w['money']))->toBe([600, 4400, 0]);

            // The first order ships and is delivered: the money moves from reserved to used. Billed 14 days later to the main contact, on the default terms.
            demoShipAndDeliver($w, $this->fake, $first->order_id);
            expect(figures($w['chef'], $w['money']))->toBe([600, 0, 4400]);
            $this->travelTo(CarbonImmutable::parse('2027-03-25 04:30:00', 'Australia/Sydney'));
            $run = app(InvoiceGenerator::class)->run(CarbonImmutable::parse('2027-03-25 04:30:00', 'Australia/Sydney'));
            $draft = Invoice::query()->sole();
            expect($run['billed_units'])->toBe(4)
                ->and([$draft->total_cents, $draft->gst_cents, $draft->recipient_email, $draft->payment_terms_days])->toBe([4400, 400, 'ada@example.test', 14]);
        });
    });
});

describe('profile B: head office with branches, managers only, company pays all, Southern Uniforms approves, one invoice', function () {
    it('lets a manager order for people with no sign-in, holds every order for Southern Uniforms, delivers to the person’s site only and invoices head office', function () {
        $w = answeredContract(
            ['name' => 'Bravo Group', 'org' => 'branches', 'who' => 'others', 'pays' => 'employer', 'appr' => 'su', 'inv' => 'head', 'goes' => ['branch']],
            function (array &$w, $by): void {
                $manager = ClientRole::factory()->create(['name' => 'Manager', 'level' => 20, 'permissions' => [P::ORDER_FOR_OTHERS, P::VIEW_ORDERS, P::VIEW_PEOPLE]]);
                $staffRole = ClientRole::factory()->create(['name' => 'Staff', 'level' => 10, 'permissions' => [P::ORDER_OWN]]);
                $w['manager'] = app(ClientInvitations::class)->inviteNewByStaff($w['contract'], 'Manny Manager', 'manny@example.test', $w['east']->id, $manager->id, $by, send: false);
                $w['eastStaff'] = app(Recipients::class)->addByStaff($w['contract'], 'Eddie East', $w['east']->id, $staffRole->id, $by);
                $w['westStaff'] = app(Recipients::class)->addByStaff($w['contract'], 'Wendy West', $w['west']->id, $staffRole->id, $by);
            },
        );

        inContract($w['contract'], function () use ($w) {
            $parts = answeredParts($w['contract']);
            expect(answeredData($parts, 'who_pays'))->toMatchArray(['payer_model' => 'employer'])
                ->and(answeredData($parts, 'approval')['mode'])->toBe('su')
                ->and(answeredData($parts, 'delivery')['destinations'])->toBe(['branch'])
                ->and(AllowanceGroup::query()->count())->toBe(0);
        });

        answeredGoLive($w);
        inContract($w['contract'], function () use (&$w) {
            $w['manager'] = answeredActivated($w['manager']->fresh());

            // The manager orders for Eddie (East). The company pays everything, so there is no card and no limit, but Southern Uniforms must approve.
            $order = answeredCheckout($w['manager'], [[$w['polo'], 2], [$w['cap'], 1]], $w['eastStaff']);
            expect([$order->employer_total_cents, $order->card_total_cents, $order->gst_total_cents])->toBe([2750, 0, 250])
                ->and(stateOf($order->order_id))->toBe('awaiting_approval')
                ->and(OrderApproval::query()->where('order_id', $order->order_id)->get()->map(fn ($a): string => "{$a->kind}:{$a->decision}")->all())->toBe(['su:pending']);

            // Delivery goes to the answered place only (the wearer's site): home and other sites are refused.
            stockCart($w['manager'], $w['cap'], 1);
            actAs($w['manager']);

            foreach (['person', 'branch:'.$w['west']->id, 'branch:'.$w['head']->id] as $key) {
                expect(fn () => app(Checkout::class)->place($w['eastStaff']->id, $key, [], (string) Str::uuid()))->toThrow(ContractRulesRefused::class, 'delivery addresses your contract allows');
            }

            // A client person cannot approve it: only Southern Uniforms staff can.
            expect(fn () => app(OrderApprovals::class)->approve($order->order_id, $w['manager'], null))->toThrow(Exception::class)
                ->and(stateOf($order->order_id))->toBe('awaiting_approval');

            $staff = signedIn(staffWith(['Approve:Order']));
            app(OrderApprovals::class)->approve($order->order_id, $staff, 'Approved');
            expect(stateOf($order->order_id))->toBe('approved')
                ->and(DB::table('lunar_order_addresses')->where('order_id', $order->order_id)->where('type', 'shipping')->value('line_one'))->toBe('1 East Street');

            // Delivered, then invoiced to head office in one invoice at the default terms.
            demoShipAndDeliver($w, $this->fake, $order->order_id);
            $this->travelTo(CarbonImmutable::parse('2027-03-25 04:30:00', 'Australia/Sydney'));
            $run = app(InvoiceGenerator::class)->run(CarbonImmutable::parse('2027-03-25 04:30:00', 'Australia/Sydney'));
            $draft = Invoice::query()->sole();
            expect($run['billed_units'])->toBe(3)
                ->and([$draft->total_cents, $draft->gst_cents, $draft->recipient_email, $draft->payment_terms_days])->toBe([2750, 250, 'ada@example.test', 14]);
        });
    });
});

describe('over the limit: the main admin approves it', function () {
    /** One place, everyone orders, company pays up to $10.00, and an over-limit order goes to the main admin. */
    function overLimitWorld(): array
    {
        return answeredContract(
            ['name' => 'Charlie Co', 'org' => 'one', 'who' => 'people', 'pays' => 'allowance', 'unit' => ['money'], 'above' => 'client_admin', 'diff' => 'same'],
            function (array &$w, $by): void {
                $money = AllowanceGroup::query()->where('unit', 'money')->sole();
                app(AllowanceRules::class)->saveRules($money, [['kind' => 'replacement', 'amount_cents' => 1000]], $by);
                $w['money'] = $money;
                $role = ClientRole::factory()->create(['name' => 'User', 'level' => 10, 'permissions' => [P::ORDER_OWN]]);
                $w['pat'] = app(ClientInvitations::class)->inviteNewByStaff($w['contract'], 'Pat Person', 'pat@example.test', $w['head']->id, $role->id, $by, send: false);
            },
        );
    }

    it('holds an over-limit order for the main admin, charges the company the whole order when it is approved and records the over-limit part as approved', function () {
        $w = overLimitWorld();
        answeredGoLive($w);
        inContract($w['contract'], function () use (&$w) {
            $w['pat'] = answeredActivated($w['pat']->fresh());
            app(Allowances::class)->start($w['pat']);

            // Inside the limit nothing waits for anyone.
            $inside = answeredCheckout($w['pat'], [[$w['cap'], 1]]);
            expect(stateOf($inside->order_id))->toBe('approved')->and(figures($w['pat'], $w['money']))->toBe([450, 550, 0]);

            // A Polo is $11.00 and only $4.50 is left: the order goes to the main admin. No card is asked, and the company is the payer.
            $over = answeredCheckout($w['pat'], [[$w['polo'], 1]]);
            expect([$over->employer_total_cents, $over->card_total_cents])->toBe([1100, 0])
                ->and(stateOf($over->order_id))->toBe('awaiting_approval')
                ->and(OrderApproval::query()->where('order_id', $over->order_id)->sole()->kind)->toBe('client_admin')
                ->and(DB::table('lunar_order_lines')->where('order_id', $over->order_id)->first())->toMatchObject(['over_limit' => true, 'payer' => 'employer', 'allowance_group_id' => null, 'over_limit_approved_at' => null])
                ->and(figures($w['pat'], $w['money']))->toBe([450, 550, 0]);

            // The person cannot approve their own order.
            actAs($w['pat']);
            expect(fn () => app(OrderApprovals::class)->approve($over->order_id, $w['pat'], null))->toThrow(Exception::class);

            // The main admin approves: the company pays the whole order and the over-limit line is stamped approved.
            $admin = answeredActivated($w['admin']->fresh());
            actAs($admin);
            app(OrderApprovals::class)->approve($over->order_id, $admin, 'Needed for the new start');
            expect(stateOf($over->order_id))->toBe('approved')
                ->and(DB::table('lunar_order_lines')->where('order_id', $over->order_id)->value('over_limit_approved_at'))->not->toBeNull()
                ->and(OrderDetail::query()->where('order_id', $over->order_id)->value('employer_total_cents'))->toBe(1100)
                ->and(figures($w['pat'], $w['money']))->toBe([450, 550, 0]);
        });
    });

    it('releases the order and charges nothing when the main admin rejects it, or nobody answers in time', function () {
        $w = overLimitWorld();
        answeredGoLive($w);
        inContract($w['contract'], function () use (&$w) {
            $w['pat'] = answeredActivated($w['pat']->fresh());
            app(Allowances::class)->start($w['pat']);

            // A Cap ($5.50) inside the limit and a Polo ($11.00) over it, in one order: the Cap's money is held until the order is decided.
            $first = answeredCheckout($w['pat'], [[$w['cap'], 1], [$w['polo'], 1]]);
            expect(stateOf($first->order_id))->toBe('awaiting_approval')->and(figures($w['pat'], $w['money']))->toBe([450, 550, 0]);

            $admin = answeredActivated($w['admin']->fresh());
            actAs($admin);
            app(OrderApprovals::class)->reject($first->order_id, $admin, 'Not needed');
            expect(stateOf($first->order_id))->toBe('rejected')->and(figures($w['pat'], $w['money']))->toBe([1000, 0, 0]);

            // Nobody answers: the step expires after the contract's window, and the money comes back.
            $second = answeredCheckout($w['pat'], [[$w['cap'], 1], [$w['polo'], 1]]);
            expect(figures($w['pat'], $w['money']))->toBe([450, 550, 0]);
            $this->travel(30)->days();
            expect(app(OrderExits::class)->expireApproval($second->order_id))->toBeTrue()
                ->and(stateOf($second->order_id))->toBe('approval_expired')
                ->and(figures($w['pat'], $w['money']))->toBe([1000, 0, 0])
                ->and(DB::table('lunar_order_lines')->whereIn('order_id', [$first->order_id, $second->order_id])->whereNotNull('over_limit_approved_at')->count())->toBe(0)
                ->and(DB::table('lunar_transactions')->count())->toBe(0);
        });
    });
});

describe('answering the questions is enough to go live (owner, 17/12/2026)', function () {
    /** @return array<string, mixed> */
    function liveProfileA(): array
    {
        return ['name' => 'Alpha Care', 'org' => 'one', 'who' => 'people', 'pays' => 'allowance', 'unit' => ['money'], 'above' => 'card', 'diff' => 'job_title'];
    }

    /** @return array<string, mixed> */
    function liveProfileB(): array
    {
        return ['name' => 'Bravo Group', 'org' => 'branches', 'who' => 'others', 'pays' => 'employer', 'appr' => 'su', 'inv' => 'head', 'goes' => ['branch']];
    }

    /** Active catalogue products with one variant each and a base price of $10.00 and $5.00 (cents, before GST). */
    function liveCatalogue(): array
    {
        app(ReferenceData::class)->provision();
        Channel::query()->where('default', true)->exists() || Channel::factory()->create(['default' => true]);
        $made = [];

        foreach (['Polo shirt' => 1000, 'Cap' => 500] as $name => $cents) {
            $product = Product::factory()->create(['status' => 'published', 'attribute_data' => collect(['name' => new TranslatedText(collect(['en' => new Text($name)]))])]);
            ProductVariant::factory()->for($product, 'product')->create(['sku' => fake()->unique()->bothify('LIVE-####'), 'tax_class_id' => TaxClass::query()->where('default', true)->value('id'), 'stock' => 100, 'purchasable' => 'in_stock', 'attribute_data' => collect(['base_price_cents' => new Number($cents)])]);
            $made[$name] = $product->id;
        }

        return $made;
    }

    /** Answers the questions on the real screen, in order, up to (not including) $stopAt. Returns the page. */
    function liveAnswer(array $answers, array $values, ?string $stopAt = null)
    {
        $page = Livewire::test(NewContractAssistant::class)->set('client', $answers['name'])->call('answer', 'name');

        foreach (['org', 'who', 'pays', 'unit', 'above', 'diff', 'appr', 'inv', 'goes', 'first'] as $key) {
            if (! array_key_exists($key, $answers)) {
                continue;
            }

            if (is_array($answers[$key])) {
                foreach ($answers[$key] as $tick) {
                    $page->call('toggleTick', $tick);
                }

                $page->call('confirmTicks');
            } else {
                $page->call('answer', $key, $answers[$key]);
            }
        }

        if (($answers['pays'] ?? null) === 'allowance') {
            $page->set('limitMoney', $values['limit']['money'] ?? '')->set('limitItems', $values['limit']['items'] ?? '')->call('answer', 'limit');
        }

        if ($stopAt === 'contact') {
            return $page;
        }

        $page->set('contactName', $values['name'])->set('contactEmail', $values['email'])->call('answer', 'contact');

        if ($stopAt === 'products') {
            return $page;
        }

        foreach ($values['products'] as $id) {
            $page->call('toggleTick', (string) $id);
        }

        return $page->call('confirmTicks');
    }

    it('gives a contract with nothing left to do, then goes live from the end screen', function (string $profile) {
        Notification::fake();
        $products = liveCatalogue();
        signedIn(superAdmin());
        $answers = $profile();

        $page = liveAnswer($answers, ['name' => 'Ada Admin', 'email' => 'Ada@Example.test', 'limit' => ['money' => '50.00'], 'products' => array_values($products)])
            ->assertSee('Set up so far')->assertSee('Main contact: Ada Admin, ada@example.test')->assertSee('Create contract')->assertDontSee('Ready to go live')
            ->call('create')
            ->assertSee('Ready to go live')->assertSee('Go live')->assertSee('Review details first')->assertSee('Starts '.now('Australia/Sydney')->format('d/m/Y'));

        $contract = Contract::query()->where('name', $answers['name'])->sole();
        inContract($contract, function () use ($products) {
            // Nothing to do: the go-live list is empty and the publisher agrees.
            expect(app(GoLiveChecklist::class)->items())->toBe([])->and(app(ContractPublisher::class)->missing())->toBe([])->and(app(ContractPublisher::class)->blockers())->toBe([]);

            // One main admin, invited once (held until the contract is live).
            expect(Membership::query()->where('is_main_admin', true)->count())->toBe(1)->and(UserInvitation::query()->count())->toBe(1);

            // The products are on the contract, each at its catalogue price.
            $priced = collect($products)->map(fn (int $id): int => (int) app(ContractCatalogueWrites::class)->currentPrice(Contract::query()->sole(), ProductVariant::query()->where('product_id', $id)->sole()))->all();
            expect(ContractProduct::query()->pluck('product_id')->sort()->values()->all())->toBe(collect($products)->sort()->values()->all())->and($priced)->toBe(['Polo shirt' => 1000, 'Cap' => 500]);
        });

        $page->call('goLive')->assertRedirect();
        expect($contract->fresh()->status)->toBe(ContractStatus::Live)->and(inContract($contract, fn (): int => ContractVersion::query()->count()))->toBe(1);
    })->with(['profile A' => 'liveProfileA', 'profile B' => 'liveProfileB']);

    it('refuses a bad email, no products, an archived product and a product outside the catalogue, on the server', function () {
        $products = liveCatalogue();
        signedIn(superAdmin());
        $archived = Product::factory()->create(['status' => 'published']);
        ProductVariant::factory()->for($archived, 'product')->create(['sku' => 'LIVE-ARCH', 'tax_class_id' => TaxClass::query()->where('default', true)->value('id')]);
        $archived->fresh()->delete();
        $draft = Product::factory()->create(['status' => 'draft']);
        ProductVariant::factory()->for($draft, 'product')->create(['sku' => 'LIVE-DRAFT', 'tax_class_id' => TaxClass::query()->where('default', true)->value('id')]);
        $values = ['name' => 'Ada Admin', 'email' => 'ada@example.test', 'products' => []];

        foreach (['not an email', '', 'ada@'] as $bad) {
            liveAnswer(liveProfileB(), [...$values, 'email' => $bad], 'contact')
                ->set('contactName', 'Ada')->set('contactEmail', $bad)->call('answer', 'contact')->assertHasErrors(['answers.contact']);
        }

        liveAnswer(liveProfileB(), $values, 'contact')->set('contactName', '')->set('contactEmail', 'ada@example.test')->call('answer', 'contact')->assertHasErrors(['answers.contact']);

        $page = liveAnswer(liveProfileB(), $values, 'products');
        $page->call('confirmTicks')->assertHasErrors(['answers.products']);

        foreach ([[$archived->id], [$draft->id], [999999], [$products['Cap'], $archived->id]] as $ids) {
            $page = liveAnswer(liveProfileB(), $values, 'products');

            foreach ($ids as $id) {
                $page->call('toggleTick', (string) $id);
            }

            $page->call('confirmTicks')->assertHasErrors(['answers.products'])->assertSet('answers', fn (array $set): bool => ! array_key_exists('products', $set));
        }

        expect(Contract::query()->count())->toBe(0);
    });

    it('asks for the limit amount, refuses a bad one, and gives an items limit its own group of the chosen products', function () {
        Notification::fake();
        $products = liveCatalogue();
        signedIn(superAdmin());
        $items = [...liveProfileA(), 'name' => 'Items Co', 'unit' => ['items', 'money'], 'diff' => 'same'];
        $values = ['name' => 'Ada Admin', 'email' => 'ada@example.test', 'products' => array_values($products)];

        foreach ([['', ''], ['0', '2'], ['abc', '2'], ['50.123', '2'], ['50', '0'], ['50', '1000'], ['50', '']] as [$money, $count]) {
            Livewire::test(NewContractAssistant::class)->set('client', 'Items Co')->call('answer', 'name')->call('answer', 'org', 'one')->call('answer', 'who', 'people')->call('answer', 'pays', 'allowance')
                ->call('toggleTick', 'items')->call('toggleTick', 'money')->call('confirmTicks')->call('answer', 'above', 'card')->call('answer', 'diff', 'same')
                ->assertSee('How much is each person’s limit?')->set('limitMoney', $money)->set('limitItems', $count)->call('answer', 'limit')->assertHasErrors(['answers.limit']);
        }

        liveAnswer($items, [...$values, 'limit' => ['money' => '50.00', 'items' => '2']])->call('create')->assertSee('Ready to go live');
        $contract = Contract::query()->where('name', 'Items Co')->sole();
        inContract($contract, function () use ($products) {
            $group = AllowanceGroup::query()->where('unit', 'items')->sole();
            expect(app(GoLiveChecklist::class)->items())->toBe([])
                ->and($group->products()->pluck('product_id')->sort()->values()->all())->toBe(collect($products)->sort()->values()->all())
                ->and($group->rules()->sole()->quantity)->toBe(2)
                ->and(AllowanceGroup::query()->where('unit', 'money')->sole()->rules()->sole()->amount_cents)->toBe(5000);
        });
    });

    it('still starts blank with an empty draft', function () {
        liveCatalogue();
        signedIn(superAdmin());

        Livewire::test(NewContractAssistant::class)->call('chooseStart', 'blank')->set('blankName', 'Blank Co')->call('createBlank');
        $contract = Contract::query()->where('name', 'Blank Co')->sole();
        Livewire::test(NewContractAssistant::class)->call('chooseStart', 'blank')->set('blankName', 'Blank Two')->call('createBlank')
            ->assertRedirect(ContractBlueprint::tabUrl((string) Contract::query()->where('name', 'Blank Two')->sole()->slug, ContractBlueprint::STRUCTURE));

        expect($contract->status)->toBe(ContractStatus::Draft)->and(inContract($contract, fn (): array => [app(GoLiveChecklist::class)->items() === [], ContractProduct::query()->count(), Membership::query()->count()]))->toBe([false, 0, 0]);

        // Staff who may not change set-up land on Details instead.
        $this->flushSession();
        signedIn(staffWith(['ViewAny:Contract', 'Create:Contract']));
        Livewire::test(NewContractAssistant::class)->call('chooseStart', 'blank')->set('blankName', 'Blank Three')->call('createBlank')
            ->assertRedirect(ContractBlueprint::tabUrl((string) Contract::query()->where('name', 'Blank Three')->sole()->slug, ContractBlueprint::DETAILS));
    });

    it('lets allowed staff create and go live, and refuses staff who lack the permission', function () {
        Notification::fake();
        $products = liveCatalogue();
        $values = ['name' => 'Ada Admin', 'email' => 'ada@example.test', 'products' => array_values($products)];
        $create = ['ViewAny:Contract', 'Create:Contract', 'Update:Contract', 'Update:ContractProduct', 'ViewAny:ContractCatalogue', 'Update:ContractPrice', 'Create:Membership'];

        // Without Publish:Contract: Create works, Go live is refused and the contract stays a draft.
        signedIn(staffWith($create));
        $page = liveAnswer(liveProfileB(), $values)->call('create')->assertSee('Ready to go live');
        $page->call('goLive')->assertForbidden();
        expect(Contract::query()->where('name', 'Bravo Group')->sole()->status)->toBe(ContractStatus::Draft);

        // With it: Go live publishes.
        $this->flushSession();
        signedIn(staffWith([...$create, 'Publish:Contract']));
        liveAnswer([...liveProfileB(), 'name' => 'Bravo Two'], [...$values, 'email' => 'ada2@example.test'])->call('create')->call('goLive')->assertRedirect();
        expect(Contract::query()->where('name', 'Bravo Two')->sole()->status)->toBe(ContractStatus::Live);

        // Without Create:Contract the screen is refused. Without Create:Membership no contract is left behind (the invitation is part of Create).
        $this->flushSession();
        signedIn(staffWith(['ViewAny:Contract']));
        Livewire::test(NewContractAssistant::class)->assertForbidden();

        $this->flushSession();
        signedIn(staffWith(array_values(array_diff($create, ['Create:Membership']))));
        liveAnswer([...liveProfileB(), 'name' => 'Bravo Three'], [...$values, 'email' => 'ada3@example.test'])->call('create')->assertDontSee('Ready to go live');
        expect(Contract::query()->where('name', 'Bravo Three')->exists())->toBeFalse();
    });
});
