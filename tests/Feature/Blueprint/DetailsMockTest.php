<?php

use App\Auth\StaffRoles;
use App\ContractEngine\AccountTree;
use App\ContractEngine\Components\BranchFieldValues;
use App\ContractEngine\Components\FieldUse;
use App\ContractEngine\Components\RequiredFieldGroups;
use App\Enums\ContractStatus;
use App\Enums\FieldFilledBy;
use App\Filament\Staff\Pages\ContractBlueprint;
use App\Lunar\Models\Product;
use App\Lunar\Models\ProductVariant;
use App\Lunar\Staff\ContractCatalogueWrites;
use App\Models\Account;
use App\Models\Audit;
use App\Models\Contract;
use App\Models\ContractPart;
use App\Models\ContractVersion;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Lunar\FieldTypes\TranslatedText;
use Lunar\Models\Currency;
use Lunar\Models\Language;

/**
 * The Details, Preview and Go live screens to the agreed mock: "+ Add a field" goes through the same engine path as Structure, values can
 * be kept for each branch or site, the Products step says which products still need a price, Preview reads the draft's own settings and
 * Go live calls the real publisher. Each is shown allowed and refused, and for two contracts.
 */
const DM_PERMISSIONS = ['ViewAny:Contract', 'Update:Contract', 'Create:Contract', 'Publish:Contract', 'Create:Membership', 'ViewAny:Membership', 'ViewAny:Account', 'Create:Account', 'Update:Account', 'ViewAny:ContractCatalogue', 'Update:ContractProduct', 'Update:ContractPrice'];

beforeEach(function () {
    Notification::fake();
    fakeBreachCheck();
    app(StaffRoles::class)->seedRoles();
    usePanel('lunar');
    $this->admin = staffWith(DM_PERMISSIONS);
    $this->viewer = staffWith(['ViewAny:Contract']);
    $this->a = Contract::factory()->create(['name' => 'Alpha', 'status' => ContractStatus::Draft]);
    $this->b = Contract::factory()->create(['name' => 'Bravo', 'status' => ContractStatus::Draft]);

    foreach ([$this->a, $this->b] as $contract) {
        app(AccountTree::class)->createHeadOffice($contract);
        inContract($contract, fn () => asStaff($this->admin, fn () => app(RequiredFieldGroups::class)->ensure($this->admin)));
    }
});

function dmPage(Contract $contract, string $step = '', array $query = []): Testable
{
    return Livewire::withQueryParams(['tab' => 'details', ...($step === '' ? [] : ['step' => $step]), ...$query])->test(ContractBlueprint::class, ['contract' => $contract->slug]);
}

function dmStep(Testable $page, string $key): array
{
    return collect((new ReflectionMethod($page->instance(), 'detailSteps'))->invoke($page->instance()))->firstWhere('key', $key);
}

/** A text field added to a step the way the window sends it. */
function dmAdd(Testable $page, string $step, string $label, array $extra = []): Testable
{
    $card = dmStep($page, $step)['card'];

    return $page->call('addStepField', $card, ['type' => 'text', 'label' => $label, 'required' => false, 'filled_by' => 'southern_uniforms', 'shows_on' => [], 'mode' => 'keep', 'choices' => '', 'source' => null, 'settings' => [], ...$extra], structureCode());
}

function dmStoredField(Contract $contract, string $label): ?array
{
    return inContract($contract, function () use ($label) {
        foreach (ContractPart::query()->get() as $part) {
            foreach ($part->blocks as $block) {
                foreach ($block['data']['fields'] ?? [] as $field) {
                    if (($field['label'] ?? null) === $label) {
                        return $field;
                    }
                }
            }
        }

        return null;
    });
}

function dmVariant(string $sku, string $product = 'Chef jacket'): ProductVariant
{
    Language::query()->firstOr(fn () => Language::factory()->create(['code' => 'en', 'default' => true]));
    Currency::query()->where('code', 'AUD')->firstOr(fn () => Currency::factory()->create(['code' => 'AUD', 'decimal_places' => 2]));
    $made = Product::factory()->create(['status' => 'published', 'attribute_data' => collect(['name' => new TranslatedText(collect(['en' => $product]))])]);

    return ProductVariant::factory()->for($made, 'product')->create(['sku' => $sku]);
}

describe('+ Add a field', function () {
    it('adds the field to the step’s field group, so it shows in the step and in Structure, and audits the change', function () {
        signedIn($this->admin);
        $before = DB::table('audits')->where('contract_id', $this->a->id)->count();
        $page = dmPage($this->a, 'delivery');
        $page->assertSee('Add a field');

        dmAdd($page, 'delivery', 'Gate code', ['required' => true, 'shows_on' => ['invoice']]);

        $field = dmStoredField($this->a, 'Gate code');
        expect($field)->not->toBeNull()->and($field['shows_on'])->toBe(['invoice'])->and($field['required'])->toBeTrue()
            ->and(DB::table('audits')->where('contract_id', $this->a->id)->count())->toBeGreaterThan($before);

        $again = dmPage($this->a, 'delivery');
        expect(dmStep($again, 'delivery')['added'][0]['editable'][0]['label'])->toBe('Gate code');
        $again->assertSee('Gate code')->assertSee('Printed on the invoice');

        $structure = Livewire::withQueryParams(['tab' => 'structure'])->test(ContractBlueprint::class, ['contract' => $this->a->slug]);
        expect(collect(inContract($this->a, fn () => $structure->instance()->board())['cards'])->pluck('fields')->flatten(1)->pluck('label'))->toContain('Gate code');
        expect(dmStoredField($this->b, 'Gate code'))->toBeNull();
    });

    it('keeps the choice of what a field does: asked on the order form, printed on the label, or only kept', function () {
        signedIn($this->admin);
        $page = dmPage($this->a, 'delivery');
        dmAdd($page, 'delivery', 'Order note', ['filled_by' => 'orderer', 'shows_on' => ['order_form']]);
        dmAdd($page, 'delivery', 'Dock', ['shows_on' => ['packing_slip']]);
        dmAdd($page, 'delivery', 'Aisle');

        expect(dmStoredField($this->a, 'Order note')['filled_by'])->toBe('orderer')->and(dmStoredField($this->a, 'Order note')['shows_on'])->toBe(['order_form'])
            ->and(dmStoredField($this->a, 'Dock')['shows_on'])->toBe(['packing_slip'])
            ->and(dmStoredField($this->a, 'Aisle')['shows_on'])->toBe([]);
    });

    it('takes the choices from another field group’s pick list when it is a "pick from a list" field', function () {
        signedIn($this->admin);
        $page = dmPage($this->a, 'delivery');
        $staffCard = dmStep(dmPage($this->a, 'staff_details'), 'staff_details')['card'];
        $page->call('saveField', $staffCard, null, ['type' => 'choice', 'label' => 'Site code', 'mode' => 'type', 'choices' => "A\nB", 'filled_by' => 'southern_uniforms', 'shows_on' => []], structureCode());
        $source = collect(dmPage($this->a, 'delivery')->instance()->board()['cards'])->firstWhere('id', $staffCard)['fields'];
        $pick = collect($source)->firstWhere('label', 'Site code');

        dmAdd(dmPage($this->a, 'delivery'), 'delivery', 'Gate site', ['type' => 'choice', 'mode' => 'from', 'source' => ['card' => $staffCard, 'field' => $pick['id']], 'settings' => ['multiple' => true]]);

        $stored = dmStoredField($this->a, 'Gate site');
        expect($stored['type'])->toBe('choice')->and($stored['from'])->not->toBeNull()->and($stored['settings']['multiple'])->toBeTrue();
    });

    it('offers only lists of people and places to pick from, and the server refuses any other source', function () {
        signedIn($this->admin);
        $page = dmPage($this->a, 'delivery');
        $view = (new ReflectionMethod($page->instance(), 'addFieldView'))->invoke($page->instance());
        $labels = array_column($view['sources'], 'label');

        expect($labels)->toContain('Department')->toContain('Job title')->toContain('Employment type')->toContain('Branches')->not->toContain('Site name')
            ->not->toContain('What they can do')->not->toContain('Who pays')->not->toContain('Who approves')->not->toContain('Deliver to')
            ->not->toContain('Freight')->not->toContain('Reasons')->not->toContain('How often')->not->toContain('Who signs in and orders');

        $board = collect($page->instance()->board()['cards']);
        $find = fn (string $label) => $board->flatMap(fn ($card) => collect($card['fields'])->map(fn ($field) => [...$field, 'cardId' => $card['id']]))->firstWhere('label', $label);

        foreach (['Reasons', 'What they can do', 'How often', 'Freight', 'Who signs in and orders'] as $i => $engine) {
            $source = $find($engine);
            expect($source)->not->toBeNull();
            dmAdd(dmPage($this->a, 'delivery'), 'delivery', 'From engine '.$i, ['type' => 'choice', 'mode' => 'from', 'source' => ['card' => $source['cardId'], 'field' => $source['id']]]);
            expect(dmStoredField($this->a, 'From engine '.$i))->toBeNull();
        }

        $department = $find('Department');
        dmAdd(dmPage($this->a, 'delivery'), 'delivery', 'From department', ['type' => 'choice', 'mode' => 'from', 'source' => ['card' => $department['cardId'], 'field' => $department['id']]]);
        expect(dmStoredField($this->a, 'From department')['from'])->not->toBeNull();
    });

    it('saves each of the three "who provides it" choices', function () {
        signedIn($this->admin);

        foreach (['southern_uniforms' => [], 'client_admin' => [], 'orderer' => ['order_form']] as $by => $shows) {
            dmAdd(dmPage($this->a, 'delivery'), 'delivery', 'Provided by '.$by, ['filled_by' => $by, 'shows_on' => $shows]);
            expect(dmStoredField($this->a, 'Provided by '.$by)['filled_by'])->toBe($by);
        }

        expect(array_keys(FieldFilledBy::options()))->toBe(['southern_uniforms', 'client_admin', 'orderer'])
            ->and(FieldFilledBy::options()['client_admin'])->toBe('The client admin')
            ->and(FieldFilledBy::tips())->each->not->toBe('');
    });

    it('takes "the person ordering" for any field and asks it on the order form automatically (never greyed)', function () {
        signedIn($this->admin);

        dmAdd(dmPage($this->a, 'delivery'), 'delivery', 'Order note', ['filled_by' => 'orderer', 'shows_on' => []]);

        expect(dmStoredField($this->a, 'Order note')['filled_by'])->toBe('orderer')
            ->and(dmStoredField($this->a, 'Order note')['shows_on'])->toBe(['order_form'])
            ->and(dmPage($this->a, 'delivery')->html())->not->toContain('Only for fields asked on the order form');
    });

    it('names the two kinds of pick list plainly, with an (i) for each', function () {
        signedIn($this->admin);
        $html = dmPage($this->a, 'delivery')->html();

        expect($html)->toContain('Your own choices')->toContain('From a list')->not->toContain('Pick from a list')->not->toContain('>Pick list<')
            ->and(FieldUse::TYPE_PILLS['choice'])->toBe(['Your own choices', 'Type the choices yourself.'])
            ->and(FieldUse::TYPE_PILLS['from'])->toBe(['From a list', 'Picks from departments, job titles, sites…']);
    });

    it('is refused for a person who may not change contracts, and for another contract’s field group', function () {
        signedIn($this->admin);
        $theirs = dmStep(dmPage($this->b, 'delivery'), 'delivery')['card'];
        dmPage($this->a, 'delivery')->call('addStepField', $theirs, ['type' => 'text', 'label' => 'Sneaky'], structureCode())->assertNotFound();
        expect(dmStoredField($this->b, 'Sneaky'))->toBeNull()->and(dmStoredField($this->a, 'Sneaky'))->toBeNull();

        $mine = dmStep(dmPage($this->a, 'delivery'), 'delivery')['card'];
        signedIn($this->viewer);
        $page = dmPage($this->a, 'delivery')->assertDontSee('Add a field');
        $page->call('addStepField', $mine, ['type' => 'text', 'label' => 'Nope'], structureCode())->assertForbidden();
        expect(dmStoredField($this->a, 'Nope'))->toBeNull();
    });
});

describe('Same for all / Per branch or site', function () {
    beforeEach(function () {
        signedIn($this->admin);
        $this->north = inContract($this->a, fn () => app(AccountTree::class)->addBranch(app(AccountTree::class)->headOffice()->getKey(), 'North', $this->admin));
        $this->theirs = inContract($this->b, fn () => app(AccountTree::class)->addBranch(app(AccountTree::class)->headOffice()->getKey(), 'Elsewhere', $this->admin));
    });

    it('is disabled with a Coming later note while the step has no field of its own, and a per-branch address is ignored', function () {
        $page = dmPage($this->a, 'delivery', ['scope' => 'branch'])->assertSee('Coming later')->assertSee('Same for all')->assertSee('Per branch or site');
        $page->call('setScope', 'branch')->assertSet('scope', 'all');
        dmPage($this->a, 'client_details')->assertDontSee('Per branch or site');
    });

    it('saves a value for one branch, audited, and shows it again', function () {
        $page = dmPage($this->a, 'delivery');
        dmAdd($page, 'delivery', 'Gate code');
        $key = dmStoredField($this->a, 'Gate code')['key'];
        $card = dmStep(dmPage($this->a, 'delivery'), 'delivery')['card'];

        $page = dmPage($this->a, 'delivery')->call('setScope', 'branch')->assertSet('scope', 'branch')->assertSee('North');
        $page->call('setBranch', $this->north->id)->set("data.branchValues.{$card}.{$key}", 'North gate 7')->call('saveStep');

        expect(inContract($this->a, fn () => Account::query()->find($this->north->id)->field_values))->toBe([$key => 'North gate 7'])
            ->and(Audit::query()->where('contract_id', $this->a->id)->where('auditable_type', Account::class)->where('event', 'updated')->exists())->toBeTrue();

        dmPage($this->a, 'delivery')->call('setScope', 'branch')->call('setBranch', $this->north->id)->assertSet("data.branchValues.{$card}.{$key}", 'North gate 7');
    });

    it('refuses another contract’s branch, from the screen and from the engine', function () {
        $page = dmPage($this->a, 'delivery');
        dmAdd($page, 'delivery', 'Gate code');
        $key = dmStoredField($this->a, 'Gate code')['key'];
        $card = dmStep(dmPage($this->a, 'delivery'), 'delivery')['card'];

        expect(fn () => dmPage($this->a, 'delivery')->call('setScope', 'branch')->call('setBranch', $this->theirs->id))->toThrow(ModelNotFoundException::class);
        expect(fn () => inContract($this->a, fn () => app(BranchFieldValues::class)->save($this->theirs->id, $card, [$key => 'Sneaky'], $this->admin)))->toThrow(AuthorizationException::class);
        expect(inContract($this->b, fn () => Account::query()->find($this->theirs->id)->field_values))->toBe([]);

        $viewer = staffWith(['ViewAny:Contract']);
        expect(fn () => inContract($this->a, fn () => app(BranchFieldValues::class)->save($this->north->id, $card, [$key => 'Nope'], $viewer)))->toThrow(AuthorizationException::class);
    });
});

describe('Products step', function () {
    it('says "Set a price for n products" until every sold product has a price', function () {
        signedIn($this->admin);
        $one = dmVariant('SKU-1', 'Apron');
        $two = dmVariant('SKU-2', 'Tunic');
        inContract($this->a, fn () => app(ContractCatalogueWrites::class)->addProducts($this->a, [$one->product_id, $two->product_id], 'seed'));

        $page = dmPage($this->a, 'products');
        $step = dmStep($page, 'products');
        expect($step['done'])->toBeFalse()->and(collect($step['reasons'])->pluck('text')->join(' | '))->toContain('Set a price for 2 products');
        $page->assertSee('Set a price for 2 products');

        $page->set('data.prices.'.$one->id, '10.00')->call('saveStep');
        expect(collect(dmStep(dmPage($this->a, 'products'), 'products')['reasons'])->pluck('text')->join(' | '))->toContain('Set a price for 1 product')->not->toContain('2 products');

        dmPage($this->a, 'products')->set('data.prices.'.$two->id, '12.00')->call('saveStep');
        expect(collect(dmStep(dmPage($this->a, 'products'), 'products')['reasons'])->pluck('text')->join(' | '))->not->toContain('Set a price');
    });
});

describe('Preview', function () {
    it('shows what each role would see, read from this draft', function () {
        signedIn($this->admin);
        $variant = dmVariant('SKU-9', 'Apron');
        inContract($this->a, fn () => app(ContractCatalogueWrites::class)->addProducts($this->a, [$variant->product_id], 'seed'));
        dmPage($this->a, 'products')->set('data.prices.'.$variant->id, '32.00')->call('saveStep');
        inContract($this->a, fn () => allowanceGroup('Tops', [], [['kind' => 'replacement', 'quantity' => 3]]));
        dmAdd(dmPage($this->a, 'delivery'), 'delivery', 'Order note', ['filled_by' => 'orderer', 'shows_on' => ['order_form']]);

        $staff = Livewire::withQueryParams(['tab' => 'preview'])->test(ContractBlueprint::class, ['contract' => $this->a->slug]);
        $staff->assertSee('Preview as')->assertSee('Staff member')->assertSee('Branch manager')->assertSee('Shop, as a staff member')
            ->assertSee('Your allowance: 3 tops left')->assertSee('Apron $32.00')->assertSee('Order note is asked when you order');

        $manager = Livewire::withQueryParams(['tab' => 'preview', 'as' => 'manager'])->test(ContractBlueprint::class, ['contract' => $this->a->slug]);
        $manager->assertSee('Shop, as a branch manager')->assertSee('Approvals waiting: 0')->assertSee('itemised by site')->assertDontSee('Your allowance');
    });

    it('says staff have no sign-in when only managers sign in, and never shows another contract’s products', function () {
        signedIn($this->admin);
        $mine = dmVariant('SKU-A', 'Apron');
        $theirs = dmVariant('SKU-B', 'Tunic');
        inContract($this->a, fn () => app(ContractCatalogueWrites::class)->addProducts($this->a, [$mine->product_id], 'seed'));
        inContract($this->b, fn () => app(ContractCatalogueWrites::class)->addProducts($this->b, [$theirs->product_id], 'seed'));

        Livewire::withQueryParams(['tab' => 'preview'])->test(ContractBlueprint::class, ['contract' => $this->a->slug])->assertSee('Apron')->assertDontSee('Tunic');

        inContract($this->a, function () {
            $blocks = ContractPart::query()->where('part', 'people_accounts')->first()->blocks;
            $at = collect($blocks)->search(fn ($block) => $block['type'] === 'structure_limits');
            $blocks[$at]['data']['who_orders'] = 'others';
            saveBuilderPart('people_accounts', $blocks, $this->admin);
        });

        Livewire::withQueryParams(['tab' => 'preview'])->test(ContractBlueprint::class, ['contract' => $this->a->slug])
            ->assertSee('Staff have no sign-in in this contract. Their manager orders for them.')->assertDontSee('Apron');
    });

    it('is refused for a contract the person may not see, and hides the catalogue from someone without its permission', function () {
        $limited = limitedStaff(['ViewAny:Contract'], [$this->a]);
        signedIn($limited);

        Livewire::withQueryParams(['tab' => 'preview'])->test(ContractBlueprint::class, ['contract' => $this->a->slug])->assertSee('Shop, as a staff member')->assertSee('you may not see the catalogue');
        Livewire::withQueryParams(['tab' => 'preview'])->test(ContractBlueprint::class, ['contract' => $this->b->slug])->assertNotFound();
    });
});

describe('Go live', function () {
    it('lists what is still needed, disables the button, and the server refuses when it is pressed anyway', function () {
        signedIn($this->admin);
        $page = Livewire::withQueryParams(['tab' => 'golive'])->test(ContractBlueprint::class, ['contract' => $this->a->slug]);

        $page->assertSee('Go live')->assertSee('Orders open on')->assertSee('Still needed')->assertSet('liveOn', now('Australia/Sydney')->format('d/m/Y'))
            ->assertSeeHtml('data-test="go-live-need"')->assertSeeHtml('disabled');
        $page->call('publishNow')->assertNotified('Not changed');

        expect(inContract($this->a, fn () => ContractVersion::query()->exists()))->toBeFalse()
            ->and(Contract::query()->find($this->a->id)->status)->toBe(ContractStatus::Draft);
    });

    it('publishes on the chosen date through the real publisher when nothing is still needed', function () {
        signedIn($this->admin);
        $ready = Contract::factory()->create(['name' => 'Ready', 'status' => ContractStatus::Draft]);
        app(AccountTree::class)->createHeadOffice($ready);
        inContract($ready, function () {
            completeContract($this->admin);
            ensurePublishable();
        });
        $this->a = $ready;
        $on = now('Australia/Sydney')->addDays(3);

        $page = Livewire::withQueryParams(['tab' => 'golive'])->test(ContractBlueprint::class, ['contract' => $this->a->slug]);
        $page->assertDontSee('Still needed');
        $page->set('liveOn', 'tomorrow')->call('publishNow')->assertNotified('Not changed');
        expect(inContract($this->a, fn () => ContractVersion::query()->exists()))->toBeFalse();

        $page->set('liveOn', $on->format('d/m/Y'))->call('publishNow')->assertNotified('Contract published');

        $version = inContract($this->a, fn () => ContractVersion::query()->sole());
        expect($version->effective_from->timezone('Australia/Sydney')->toDateString())->toBe($on->toDateString());
    });

    it('offers the Go live screen only to someone who may publish, on a draft', function () {
        signedIn($this->viewer);
        $page = Livewire::withQueryParams(['tab' => 'golive'])->test(ContractBlueprint::class, ['contract' => $this->a->slug]);
        $page->assertSet('tab', 'details')->assertDontSee('Still needed');
        $page->call('publishNow')->assertForbidden();

        signedIn($this->admin);
        Livewire::withQueryParams(['tab' => 'golive'])->test(ContractBlueprint::class, ['contract' => $this->a->slug])->assertSet('tab', 'golive');
        inContract($this->a, fn () => Contract::query()->whereKey($this->a->id)->update(['status' => ContractStatus::Live]));
        Livewire::withQueryParams(['tab' => 'golive'])->test(ContractBlueprint::class, ['contract' => $this->a->slug])->assertSet('tab', 'details');
    });
});
