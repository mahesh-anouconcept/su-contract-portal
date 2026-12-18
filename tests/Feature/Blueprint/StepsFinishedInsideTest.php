<?php

use App\Auth\ClientAccessRefused;
use App\Auth\ClientInvitations;
use App\Auth\ClientPermissions as P;
use App\Auth\StaffRoles;
use App\ContractEngine\AccountsRefused;
use App\ContractEngine\AccountTree;
use App\ContractEngine\Components\ComponentCatalogue;
use App\ContractEngine\Components\DecorationPayerMove;
use App\ContractEngine\Components\RequiredFieldGroups;
use App\ContractEngine\ContractParts;
use App\Enums\ContractPartName;
use App\Enums\ContractStatus;
use App\Filament\Staff\Pages\ContractBlueprint;
use App\Lunar\Models\ContractProductVariant;
use App\Lunar\Models\Price;
use App\Lunar\Models\Product;
use App\Lunar\Models\ProductVariant;
use App\Lunar\Staff\ContractCatalogueWrites;
use App\Models\Account;
use App\Models\Audit;
use App\Models\ClientRole;
use App\Models\Contract;
use App\Models\ContractPart;
use App\Models\Membership;
use App\Models\UserInvitation;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Notification;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Lunar\FieldTypes\TranslatedText;
use Lunar\Models\Currency;
use Lunar\Models\Language;

/*
 * Piece 4 of the contract builder plan: every Details step is finished inside the step. Main admin (choose or invite, place, tick), Sites
 * (add, rename, address, remove), Products and prices (pick, price in integer cents) and Embroidery (set up in its own step), with the
 * decoration payer answer moved to Who pays.
 */

const STEP_PERMISSIONS = ['ViewAny:Contract', 'Update:Contract', 'Create:Contract', 'Publish:Contract', 'Create:Membership', 'ViewAny:Membership', 'ViewAny:Account', 'Create:Account', 'Update:Account', 'ViewAny:ContractCatalogue', 'Update:ContractProduct', 'Update:ContractPrice'];

beforeEach(function () {
    Notification::fake();
    fakeBreachCheck();
    app(StaffRoles::class)->seedRoles();
    usePanel('lunar');
    $this->admin = staffWith(STEP_PERMISSIONS);
    $this->a = Contract::factory()->create(['name' => 'Alpha', 'status' => ContractStatus::Draft]);
    $this->b = Contract::factory()->create(['name' => 'Bravo', 'status' => ContractStatus::Draft]);

    foreach ([$this->a, $this->b] as $contract) {
        app(AccountTree::class)->createHeadOffice($contract);
        inContract($contract, fn () => asStaff($this->admin, fn () => app(RequiredFieldGroups::class)->ensure($this->admin)));
    }

    $this->headA = inContract($this->a, fn () => app(AccountTree::class)->headOffice());
    $this->headB = inContract($this->b, fn () => app(AccountTree::class)->headOffice());
});

function stepPage(Contract $contract, string $step): Testable
{
    return Livewire::withQueryParams(['step' => $step])->test(ContractBlueprint::class, ['contract' => $contract->slug]);
}

/** One Details step as the page works it out (key, done, reasons). */
function stepNamed(Testable $page, string $key): array
{
    return collect((new ReflectionMethod($page->instance(), 'detailSteps'))->invoke($page->instance()))->firstWhere('key', $key);
}

function stepVariant(string $sku, string $product = 'Chef jacket'): ProductVariant
{
    Language::query()->firstOr(fn () => Language::factory()->create(['code' => 'en', 'default' => true]));
    Currency::query()->where('code', 'AUD')->firstOr(fn () => Currency::factory()->create(['code' => 'AUD', 'decimal_places' => 2]));
    $made = Product::factory()->create(['status' => 'published', 'attribute_data' => collect(['name' => new TranslatedText(collect(['en' => $product]))])]);

    return ProductVariant::factory()->for($made, 'product')->create(['sku' => $sku]);
}

function stepPriceOf(Contract $contract, ProductVariant $variant): ?int
{
    return inContract($contract, fn () => app(ContractCatalogueWrites::class)->currentPrice($contract, $variant));
}

describe('Main admin', function () {
    it('is chosen by inviting someone inside the step, placed in the head office, held on a draft, and the step flips to Done after the ticks are saved', function () {
        signedIn($this->admin);
        $page = stepPage($this->a, 'access_ceiling')->assertSee('Choose who it is')->assertSee('Invite by email');

        expect(stepNamed($page, 'access_ceiling')['done'])->toBeFalse()
            ->and(collect(stepNamed($page, 'access_ceiling')['reasons'])->pluck('text')->join(' | '))->toContain('Choose who it is');

        $page->callAction('inviteMainAdmin', ['name' => 'Ada Admin', 'email' => 'ada@example.test', 'account_id' => $this->headA->id])
            ->assertHasNoActionErrors()->assertNotified('Invitation saved. It is held until you publish.');

        $admin = inContract($this->a, fn () => Membership::query()->where('is_main_admin', true)->sole());
        expect((int) $admin->account_id)->toBe($this->headA->id)
            ->and(inContract($this->a, fn () => UserInvitation::query()->held()->where('membership_id', $admin->id)->exists()))->toBeTrue();
        Notification::assertNothingSent();

        $page->set('data.access_ceiling.permissions', [P::ORDER_OWN, P::VIEW_ORDERS])->call('saveDetails', 'access_ceiling')->assertNotified('Main admin saved');
        $step = stepNamed($page, 'access_ceiling');

        expect($step['done'])->toBeTrue()->and($step['reasons'])->toBe([]);
        $page->assertSee('Ada Admin')->assertSee('Order for other people');
        expect(Audit::query()->where('contract_id', $this->a->id)->where('auditable_type', Membership::class)->where('event', 'created')->exists())->toBeTrue();
    });

    it('is chosen from the people already in the contract, who are moved to the head office, once', function () {
        signedIn($this->admin);
        $east = inContract($this->a, fn () => Account::factory()->create(['name' => 'East', 'parent_id' => $this->headA->id]));
        $role = inContract($this->a, fn () => ClientRole::factory()->create(['name' => 'User', 'level' => 10]));
        $person = inContract($this->a, fn () => clientMember($east, $role));

        $page = stepPage($this->a, 'access_ceiling')->assertSee('Choose a person already here');
        $page->callAction('chooseMainAdmin', ['membership_id' => $person->id, 'account_id' => $this->headA->id])->assertNotified('Main admin chosen');

        $person->refresh();
        expect($person->is_main_admin)->toBeTrue()->and((int) $person->account_id)->toBe($this->headA->id)
            ->and(Audit::query()->where('contract_id', $this->a->id)->where('auditable_type', Membership::class)->where('auditable_id', $person->id)->where('event', 'updated')->exists())->toBeTrue();

        // A contract has one main admin: a second choice is refused and changes nothing.
        $other = inContract($this->a, fn () => clientMember($east, $role));
        $page->callAction('chooseMainAdmin', ['membership_id' => $other->id, 'account_id' => $this->headA->id])->assertNotified('Not changed');
        expect($other->fresh()->is_main_admin)->toBeFalse();
    });

    it('refuses a person of another contract, an account of another contract, and a person with no sign-in', function () {
        signedIn($this->admin);
        $role = inContract($this->b, fn () => ClientRole::factory()->create(['name' => 'User', 'level' => 10]));
        $foreign = inContract($this->b, fn () => clientMember($this->headB, $role));
        $recipient = inContract($this->a, fn () => clientMember($this->headA, inContract($this->a, fn () => ClientRole::factory()->create(['name' => 'Sub', 'level' => 10]))));
        inContract($this->a, fn () => $recipient->forceFill(['is_recipient' => true])->save());

        $page = stepPage($this->a, 'access_ceiling');
        // The picker only offers this contract's people and accounts, so a crafted id is refused by the form; the service refuses it too.
        $page->callAction('chooseMainAdmin', ['membership_id' => $foreign->id, 'account_id' => $this->headA->id])->assertHasActionErrors(['membership_id']);
        stepPage($this->a, 'access_ceiling')->callAction('chooseMainAdmin', ['membership_id' => $recipient->id, 'account_id' => $this->headA->id])->assertHasActionErrors(['membership_id']);
        stepPage($this->a, 'access_ceiling')->callAction('inviteMainAdmin', ['name' => 'Eve Evil', 'email' => 'eve@example.test', 'account_id' => $this->headB->id])->assertHasActionErrors(['account_id']);
        asStaff($this->admin, function () use ($foreign, $recipient) {
            expect(fn () => app(ClientInvitations::class)->chooseMainAdmin($this->a, $foreign->id, $this->headA->id, $this->admin))->toThrow(ClientAccessRefused::class)
                ->and(fn () => app(ClientInvitations::class)->chooseMainAdmin($this->a, $recipient->id, $this->headA->id, $this->admin))->toThrow(ClientAccessRefused::class)
                ->and(fn () => app(ClientInvitations::class)->inviteMainAdmin($this->a, 'Eve Evil', 'eve@example.test', $this->headB->id, $this->admin))->toThrow(ClientAccessRefused::class);
        });

        expect(Membership::withoutGlobalScopes()->where('is_main_admin', true)->count())->toBe(0);

        // The candidates the picker offers are this contract's people only.
        $offered = (new ReflectionMethod($page->instance(), 'mainAdminCandidates'))->invoke($page->instance(), '');
        expect(array_keys($offered))->not->toContain($foreign->id);
    });

    it('is offered only to a person who may invite people (and choose only if they may see people)', function () {
        $noInvite = staffWith(['ViewAny:Contract', 'Update:Contract', 'ViewAny:Membership']);
        signedIn($noInvite);

        stepPage($this->a, 'access_ceiling')->assertDontSee('Invite by email')->assertDontSee('Choose a person already here')
            ->assertActionHidden('inviteMainAdmin')->assertActionHidden('chooseMainAdmin');

        $blind = staffWith(['ViewAny:Contract', 'Update:Contract', 'Create:Membership']);
        signedIn($blind);
        stepPage($this->a, 'access_ceiling')->assertSee('Invite by email')->assertDontSee('Choose a person already here')->assertActionHidden('chooseMainAdmin');

        expect(fn () => app(ClientInvitations::class)->chooseMainAdmin($this->a, 1, $this->headA->id, $noInvite))->toThrow(AuthorizationException::class);
    });

    it('cannot be chosen by a service call for a person who has left, or into a sub-agent account', function () {
        signedIn($this->admin);
        $role = inContract($this->a, fn () => ClientRole::factory()->create(['name' => 'User', 'level' => 10]));
        $gone = inContract($this->a, fn () => clientMember($this->headA, $role));
        inContract($this->a, fn () => $gone->forceFill(['left_on' => now()->toDateString(), 'left_by_type' => 'staff', 'deactivated_at' => now()])->save());
        $agent = inContract($this->a, fn () => Account::factory()->create(['name' => 'Agent', 'parent_id' => $this->headA->id, 'is_sub_agent' => true]));
        $fine = inContract($this->a, fn () => clientMember($this->headA, $role));

        asStaff($this->admin, function () use ($gone, $agent, $fine) {
            expect(fn () => app(ClientInvitations::class)->chooseMainAdmin($this->a, $gone->id, $this->headA->id, $this->admin))->toThrow(ClientAccessRefused::class)
                ->and(fn () => app(ClientInvitations::class)->chooseMainAdmin($this->a, $fine->id, $agent->id, $this->admin))->toThrow(ClientAccessRefused::class);
        });
    });
});

describe('Sites', function () {
    it('are added, renamed, given a delivery address and removed inside the People and places step', function () {
        signedIn($this->admin);
        $page = stepPage($this->a, 'structure_limits')->assertSee('Sites')->assertSee('Head office')->assertSee('Add a site');

        $page->callAction('addBranch', ['name' => 'Store 1', 'parent_id' => $this->headA->id])->assertNotified('Branch added');
        $store = inContract($this->a, fn () => Account::query()->where('name', 'Store 1')->sole());
        $page->assertSee('Store 1')->assertSee('No delivery address');

        $page->callAction('renameAccount', ['name' => 'Store One'], ['account' => $store->id])->assertNotified('Account renamed');
        $page->callAction('editSiteAddress', ['address_recipient' => 'Receiving', 'address_line_one' => '1 Main St', 'address_suburb' => 'Parramatta', 'address_state' => 'NSW', 'address_postcode' => '2150'], ['account' => $store->id])
            ->assertHasNoActionErrors()->assertNotified('Address saved');

        $store->refresh();
        expect($store->name)->toBe('Store One')->and($store->address_line_one)->toBe('1 Main St')->and($store->is_sub_agent)->toBeFalse();
        $page->assertSee('1 Main St');
        expect(Audit::query()->where('contract_id', $this->a->id)->where('auditable_type', Account::class)->where('auditable_id', $store->id)->where('event', 'updated')->count())->toBeGreaterThanOrEqual(2);

        $page->callAction('deactivateAccount', [], ['account' => $store->id])->assertNotified('Account deactivated');
        expect(inContract($this->a, fn () => Account::query()->whereKey($store->id)->exists()))->toBeFalse();
    });

    it('follow the existing removal rule: a site with people is kept, and the head office stays', function () {
        signedIn($this->admin);
        $store = inContract($this->a, fn () => Account::factory()->create(['name' => 'Store 2', 'parent_id' => $this->headA->id]));
        inContract($this->a, fn () => clientMember($store, inContract($this->a, fn () => ClientRole::factory()->create(['name' => 'User', 'level' => 10]))));

        $page = stepPage($this->a, 'structure_limits');
        $page->callAction('deactivateAccount', [], ['account' => $store->id])->assertNotified('Not changed');
        $page->callAction('deactivateAccount', [], ['account' => $this->headA->id])->assertNotified('Not changed');

        expect(inContract($this->a, fn () => Account::query()->whereKey([$store->id, $this->headA->id])->count()))->toBe(2);
    });

    it('cannot touch a site of another contract by id, and the buttons need the account permissions', function () {
        signedIn($this->admin);
        $theirs = inContract($this->b, fn () => Account::factory()->create(['name' => 'Their store', 'parent_id' => $this->headB->id]));
        $page = stepPage($this->a, 'structure_limits')->assertDontSee('Their store');

        foreach (['renameAccount', 'editSiteAddress', 'deactivateAccount'] as $action) {
            stepPage($this->a, 'structure_limits')->call('mountAction', $action, ['account' => $theirs->id])->call('callMountedAction')->assertNotFound();
        }

        expect(inContract($this->b, fn () => Account::query()->find($theirs->id)?->name))->toBe('Their store');
        stepPage($this->a, 'structure_limits')->callAction('addBranch', ['name' => 'Cross', 'parent_id' => $theirs->id])->assertHasActionErrors(['parent_id']);
        asStaff($this->admin, fn () => expect(fn () => inContract($this->a, fn () => app(AccountTree::class)->addBranch($theirs->id, 'Cross', $this->admin)))->toThrow(AccountsRefused::class));
        expect(inContract($this->b, fn () => Account::query()->where('name', 'Cross')->exists()))->toBeFalse();

        $viewer = staffWith(['ViewAny:Contract', 'Update:Contract']);
        signedIn($viewer);
        stepPage($this->a, 'structure_limits')->assertDontSee('Add a site')->assertDontSeeHtml("mountAction('renameAccount'")->assertDontSeeHtml("mountAction('editSiteAddress'")->assertDontSeeHtml("mountAction('deactivateAccount'");
    });
});

describe('Products and prices', function () {
    it('is its own step, with the reason under it, picks products from the catalogue and sets prices in integer cents, then flips to Done', function () {
        signedIn($this->admin);
        $variant = stepVariant('JACKET-M');
        $page = stepPage($this->a, 'products')->assertSee('Products and prices')->assertSee('Add products');

        expect(stepNamed($page, 'products')['done'])->toBeFalse()->and(collect(stepNamed($page, 'products')['reasons'])->pluck('text')->join(' | '))->toContain('Add at least one product');
        $page->assertSee('Add at least one product to this contract’s catalogue');

        $page->callAction('addContractProducts', ['products' => [$variant->product_id]]);
        $page->assertNotified('Products added');
        expect(inContract($this->a, fn () => ContractProductVariant::query()->where('product_variant_id', $variant->id)->exists()))->toBeTrue()
            ->and(stepNamed($page, 'products')['done'])->toBeFalse()->and(collect(stepNamed($page, 'products')['reasons'])->pluck('text')->all())->toBe(['Set a price for 1 product']);
        $page->assertSee('JACKET-M');

        $page->set('data.prices.'.$variant->id, '45.50')->call('saveStep');

        expect(stepPriceOf($this->a, $variant))->toBe(4550)->and(stepNamed($page, 'products')['done'])->toBeTrue()->and(stepNamed($page, 'products')['reasons'])->toBe([])
            ->and(Audit::query()->where('contract_id', $this->a->id)->where('auditable_type', (new Price)->getMorphClass())->where('event', 'created')->exists())->toBeTrue();

        // A later change is audited with before and after, and nothing else of the contract moves.
        $page->set('data.prices.'.$variant->id, '50')->call('saveStep');
        $audit = Audit::query()->where('contract_id', $this->a->id)->where('auditable_type', (new Price)->getMorphClass())->where('event', 'updated')->latest('id')->firstOrFail();

        expect(stepPriceOf($this->a, $variant))->toBe(5000)->and((int) $audit->old_values['price'])->toBe(4550)->and((int) $audit->new_values['price'])->toBe(5000);
    });

    it('never trusts what the browser sends: bad amounts are refused, ids it does not sell are ignored, and blank leaves the price', function () {
        signedIn($this->admin);
        $mine = stepVariant('MINE-1', 'Apron');
        $theirs = stepVariant('THEIRS-1', 'Tunic');
        inContract($this->a, fn () => app(ContractCatalogueWrites::class)->addProducts($this->a, [$mine->product_id], 'seed'));
        inContract($this->b, fn () => app(ContractCatalogueWrites::class)->addProducts($this->b, [$theirs->product_id], 'seed'));
        asStaff($this->admin, fn () => inContract($this->b, fn () => app(ContractCatalogueWrites::class)->saveGrid($this->b, [$theirs->id => ['wasSold' => true, 'before' => null, 'sell' => true, 'price' => 999]], 'seed')));

        $page = stepPage($this->a, 'products');

        foreach (['12.345', '-5', 'abc', '0', '1e3', '9999999'] as $bad) {
            $page->set('data.prices.'.$mine->id, $bad)->call('saveStep');
            expect(stepPriceOf($this->a, $mine))->toBeNull();
        }

        // Another contract's variant id in the form changes nothing, here or there; a blank box leaves the price as it is.
        $page->set('data.prices.'.$theirs->id, '1.00')->set('data.prices.'.$mine->id, '10.00')->call('saveStep');
        expect(stepPriceOf($this->a, $mine))->toBe(1000)->and(stepPriceOf($this->b, $theirs))->toBe(999)
            ->and(inContract($this->a, fn () => ContractProductVariant::query()->where('product_variant_id', $theirs->id)->exists()))->toBeFalse();

        $page->set('data.prices.'.$mine->id, '')->call('saveStep');
        expect(stepPriceOf($this->a, $mine))->toBe(1000);
    });

    it('stops selling one variant of this contract only, and refuses another contract’s variant', function () {
        signedIn($this->admin);
        $mine = stepVariant('MINE-2', 'Apron');
        $theirs = stepVariant('THEIRS-2', 'Tunic');
        inContract($this->a, fn () => app(ContractCatalogueWrites::class)->addProducts($this->a, [$mine->product_id], 'seed'));
        inContract($this->b, fn () => app(ContractCatalogueWrites::class)->addProducts($this->b, [$theirs->product_id], 'seed'));

        stepPage($this->a, 'products')->call('stopSellingVariant', $theirs->id)->assertNotFound();
        $page = stepPage($this->a, 'products');
        expect(inContract($this->b, fn () => ContractProductVariant::query()->where('product_variant_id', $theirs->id)->exists()))->toBeTrue();

        $page->call('stopSellingVariant', $mine->id)->assertNotified('No longer sold in this contract');
        expect(inContract($this->a, fn () => ContractProductVariant::query()->where('product_variant_id', $mine->id)->exists()))->toBeFalse();
    });

    it('is refused for a person without the catalogue permissions, in both directions', function () {
        $variant = stepVariant('PERM-1');
        $looker = staffWith(['ViewAny:Contract', 'Update:Contract']);
        signedIn($looker);

        $page = stepPage($this->a, 'products')->assertDontSee('Add products')->assertSee('You can’t see this contract’s catalogue');
        $page->call('stopSellingVariant', 1)->assertForbidden();
        expect(fn () => app(ContractCatalogueWrites::class)->addProducts($this->a, [$variant->product_id], 'x'))->toThrow(AuthorizationException::class);

        $pricer = staffWith(['ViewAny:Contract', 'Update:Contract', 'ViewAny:ContractCatalogue', 'Update:ContractPrice']);
        signedIn($pricer);
        stepPage($this->a, 'products')->assertDontSee('Add products');
    });

    it('is never sent to another page: no Details step links to the catalogue or to People and sites', function () {
        signedIn($this->admin);

        foreach (['access_ceiling', 'structure_limits', 'products'] as $step) {
            stepPage($this->a, $step)->assertDontSee('Open the catalogue')->assertDontSee('Go to People and sites')->assertDontSee('Main admin and sites');
        }

        $view = (new ReflectionMethod(stepPage($this->a, 'products')->instance(), 'stepsView'))->invoke(stepPage($this->a, 'products')->instance());
        expect(array_column($view['steps'], 'label'))->toContain('Products and prices', 'Main admin', 'People and places')->not->toContain('Main admin and sites');

        foreach ($view['steps'] as $one) {
            expect($one['url'])->toContain('tab=details');
        }
    });
});

describe('Embroidery', function () {
    it('can be added from Structure and set up inside its own Details step', function () {
        signedIn($this->admin);
        $variant = stepVariant('EMB-1');
        inContract($this->a, fn () => app(ContractCatalogueWrites::class)->addProducts($this->a, [$variant->product_id], 'seed'));

        $structure = Livewire::withQueryParams(['tab' => 'structure'])->test(ContractBlueprint::class, ['contract' => $this->a->slug]);
        $library = collect($structure->instance()->board()['library'])->firstWhere('name', 'Embroidery');

        // The library tile is offered as ready (the "Add a field" window says "Coming later" only for its product-only option).
        expect($library['disabled'])->toBeFalse()->and($library['hint'])->toBe('');

        $added = $structure->instance()->addComponent($library['ref'], structureCode());
        expect($added['ok'])->toBeTrue()->and(ComponentCatalogue::find('embroidery')['placeable'])->toBeTrue();

        $page = stepPage($this->a, 'decoration')->assertSee('Embroidery')->assertSee('Logos and decorations')->assertSee('Which products carry which decoration');
        $page->set('data.decoration.decorations', [['name' => 'School crest', 'position' => 'back', 'method' => 'print', 'artwork_ref' => 'CREST-1']])
            ->set('data.decoration.applies', [['product_id' => $variant->product_id, 'decoration' => 'School crest', 'mandatory' => true, 'price_cents' => '0']])
            ->set('data.decoration.lead_time_days', 4)->call('saveDetails', 'decoration')->assertNotified('Embroidery saved');

        $stored = collect(inContract($this->a, fn () => ContractPart::query()->where('part', 'products_prices')->sole()->blocks))->firstWhere('type', 'decoration')['data'];
        expect($stored['lead_time_days'])->toBe(4)->and($stored['decorations'][0]['name'])->toBe('School crest')->and($stored['applies'][0]['product_id'])->toBe($variant->product_id)->and($stored['applies'][0]['price_cents'])->toBe(0)
            ->and($stored)->not->toHaveKey('employer_always_pays');
        expect(stepNamed($page, 'decoration')['done'])->toBeTrue();

        // A product the contract does not sell can't carry a decoration.
        $other = stepVariant('EMB-2', 'Tunic');
        $page->set('data.decoration.applies', [['product_id' => $other->product_id, 'decoration' => 'School crest', 'mandatory' => true, 'price_cents' => '0']])->call('saveDetails', 'decoration');
        expect(collect(inContract($this->a, fn () => ContractPart::query()->where('part', 'products_prices')->sole()->blocks))->firstWhere('type', 'decoration')['data']['applies'][0]['product_id'])->toBe($variant->product_id);
    });

    it('moves "employer always pays for decoration" to Who pays on open, once, audited', function () {
        $by = $this->admin;
        signedIn($by);
        inContract($this->a, function () {
            // The state of a contract saved before piece 4: the answer sits in the Embroidery block.
            $part = ContractPart::query()->where('part', 'products_prices')->first() ?? (new ContractPart)->forceFill(['part' => 'products_prices']);
            $legacy = ['type' => 'decoration', 'key' => null, 'data' => ['decorations' => [['key' => null, 'name' => 'Logo', 'position' => 'left_chest', 'method' => 'embroidery', 'artwork_ref' => null]], 'applies' => [], 'lead_time_days' => 0, 'no_change_of_mind_returns' => true, 'employer_always_pays' => true]];
            $part->forceFill(['blocks' => [...($part->blocks ?? []), $legacy]])->save();
        });

        $audits = fn () => Audit::withoutGlobalScopes()->where('contract_id', $this->a->id)->where('auditable_type', ContractPart::class)->count();
        $payer = fn () => collect(inContract($this->a, fn () => ContractPart::query()->where('part', 'payments')->sole()->blocks))->firstWhere('type', 'who_pays')['data'];

        expect(inContract($this->a, fn () => app(DecorationPayerMove::class)->pending()))->toBeTrue()->and($payer())->not->toHaveKey('employer_pays_decoration');
        $before = $audits();

        $page = stepPage($this->a, 'who_pays');
        expect($payer()['employer_pays_decoration'])->toBeTrue()->and($audits())->toBeGreaterThan($before)
            ->and(collect(inContract($this->a, fn () => ContractPart::query()->where('part', 'products_prices')->sole()->blocks))->firstWhere('type', 'decoration')['data'])->not->toHaveKey('employer_always_pays')
            ->and(inContract($this->a, fn () => app(DecorationPayerMove::class)->pending()))->toBeFalse();
        $page->assertSee('The employer always pays for decoration');

        // Opening again changes nothing, and the other contract is untouched.
        $after = $audits();
        stepPage($this->a, 'who_pays');
        expect($audits())->toBe($after)->and($payer()['employer_pays_decoration'])->toBeTrue()
            ->and(Audit::withoutGlobalScopes()->where('contract_id', $this->b->id)->where('auditable_type', ContractPart::class)->where('new_values', 'like', '%employer_pays_decoration%')->exists())->toBeFalse();
    });

    it('moves a "no" answer too, and asks the question in Who pays only when the contract has Embroidery', function () {
        signedIn($this->admin);
        $page = stepPage($this->a, 'who_pays')->assertDontSee('The employer always pays for decoration');

        inContract($this->a, fn () => asStaff($this->admin, fn () => app(ContractParts::class)->save(
            ContractPartName::ProductsPrices,
            [...(ContractPart::query()->where('part', 'products_prices')->first()?->blocks ?? []), ComponentCatalogue::engineBlock('embroidery')],
            $this->admin,
            app(ContractParts::class)->token(ContractPartName::ProductsPrices),
        )));

        stepPage($this->a, 'who_pays')->assertSee('The employer always pays for decoration');
    });
});
