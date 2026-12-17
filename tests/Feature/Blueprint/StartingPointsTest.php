<?php

use App\Allowances\AllowanceRules;
use App\Auth\ClientAccessRefused;
use App\Auth\StaffRoles;
use App\ContractEngine\Blocks\BlueprintBlock;
use App\ContractEngine\CanvasLayout;
use App\ContractEngine\Components\GoLiveChecklist;
use App\ContractEngine\ContractParts;
use App\ContractEngine\ContractPublisher;
use App\ContractEngine\ContractRulesRefused;
use App\ContractEngine\Guided\GuidedContract;
use App\ContractEngine\Guided\GuidedTree;
use App\ContractEngine\NewContract;
use App\ContractEngine\Starts\ContractTemplates;
use App\ContractEngine\Starts\StartingPoints;
use App\ContractEngine\TimeWindows;
use App\Enums\AllowanceMode;
use App\Enums\ContractPartName;
use App\Enums\ContractStatus;
use App\Filament\Staff\Pages\ContractBlueprint;
use App\Filament\Staff\Pages\NewContractAssistant;
use App\Filament\Staff\Pages\TemplatesPage;
use App\Lunar\Catalogue;
use App\Lunar\Models\ContractProductVariant;
use App\Lunar\Models\ProductVariant;
use App\Lunar\ReferenceData;
use App\Lunar\Staff\ContractCatalogueWrites;
use App\Models\Account;
use App\Models\AllowanceGroup;
use App\Models\AllowanceRule;
use App\Models\Contract;
use App\Models\ContractCanvasLayout;
use App\Models\ContractPart;
use App\Models\ContractTemplate;
use App\Models\Membership;
use App\Models\UserInvitation;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Lunar\Admin\Models\Staff;
use Lunar\Models\Channel;
use Lunar\Models\Product;
use Lunar\Models\TaxClass;

/*
 * Piece 5: Copy another contract and Templates (plan 1a and 5). A starting point is a copy of a contract's setup and nothing of its client.
 * The copy is always a new draft made with the same audited saves as New contract, in one transaction.
 */

beforeEach(function () {
    app(StaffRoles::class)->seedRoles();
    usePanel('lunar');
    Notification::fake();
});

/** Every part's blocks of a contract, keyed by part. */
function spParts(Contract $contract): array
{
    return inContract($contract, fn (): array => ContractPart::query()->get()->mapWithKeys(fn (ContractPart $part): array => [$part->part->value => $part->blocks])->all());
}

/** The parts with the client's own blocks taken out, to compare what a copy must keep. */
function spSetup(array $parts): array
{
    foreach ($parts as $part => $blocks) {
        $parts[$part] = array_values(array_filter($blocks, fn (array $block): bool => ! in_array($block['type'], ['client_details', 'help_contact', 'contract_dates'], true)));
    }

    return $parts;
}

/** A contract ready to go live, from the guided answers (money limit, items limit, one product at $10.00), with the people a client has. */
function spSource(string $name = 'Source Care', bool $live = false, bool $siteRule = true): Contract
{
    app(ReferenceData::class)->provision();
    Channel::query()->where('default', true)->exists() || Channel::factory()->create(['default' => true]);
    $by = signedIn(superAdmin());
    $product = Product::factory()->create(['status' => 'published']);
    $variant = ProductVariant::factory()->for($product, 'product')->create(['sku' => fake()->unique()->bothify('SP-####'), 'tax_class_id' => TaxClass::query()->where('default', true)->value('id')]);

    $contract = app(GuidedContract::class)->build([
        'name' => $name, 'org' => 'branches', 'who' => 'people', 'pays' => 'allowance', 'unit' => ['money', 'items'], 'above' => 'card', 'diff' => 'job_title', 'inv' => 'head', 'goes' => ['branch'],
        'limit' => ['money_cents' => 25000, 'items' => 3], 'contact' => ['name' => 'Ada Admin', 'email' => 'ada@'.Str::slug($name).'.test'], 'products' => [$product->id],
    ], $by, withValues: true);

    inContract($contract, function () use ($contract, $variant, $by, $siteRule) {
        app(ContractCatalogueWrites::class)->saveGrid($contract, [$variant->id => ['wasSold' => true, 'before' => $variant->basePriceCents(), 'sell' => true, 'price' => 1000]], 'price');
        // A card moved on the Structure canvas: the layout is copied too.
        $key = collect(ContractPart::query()->get()->flatMap->blocks)->firstWhere('type', BlueprintBlock::TYPE)['key'];
        app(CanvasLayout::class)->move([$key => ['x' => 0, 'y' => 42]], $by);
        // A rule for one site names this client's account: it is not copied.
        $site = Account::query()->whereNull('parent_id')->value('id');
        $group = AllowanceGroup::query()->where('unit', 'items')->sole();
        app(AllowanceRules::class)->saveRules($group, [['kind' => 'replacement', 'quantity' => 3], ...($siteRule ? [['kind' => 'replacement', 'quantity' => 9, 'account_id' => $site]] : [])], $by);
    });

    $live && inContract($contract, fn () => app(ContractPublisher::class)->publish(CarbonImmutable::now(TimeWindows::ZONE)->toDateString(), AllowanceMode::NextReset, $by, app(ContractParts::class)->stateToken()));

    return $contract->refresh();
}

/** What a copy's staff user needs. */
function spStaff(array $extra = []): Staff
{
    return staffWith(['ViewAny:Contract', 'Create:Contract', 'Update:Contract', 'Update:ContractProduct', 'Update:ContractPrice', 'ViewAny:ContractCatalogue', 'Create:Membership', ...$extra]);
}

describe('Copy another contract', function () {
    it('makes a draft with the same parts, layout, products and allowance rules, and none of the client', function () {
        $source = spSource();
        $by = signedIn(superAdmin());

        $copy = app(StartingPoints::class)->copy($source->id, 'Copy Care', $by);

        $copy = $copy->fresh();
        expect($copy->status)->toBe(ContractStatus::Draft)
            ->and($copy->name)->toBe('Copy Care')
            ->and($copy->client_name)->toBe('Copy Care')
            ->and($copy->is($source))->toBeFalse();

        $from = spParts($source);
        $to = spParts($copy);
        expect(spSetup($to))->toEqual(spSetup($from));

        // The client's own blocks: the new name, no contact, no help contact, no end date.
        $details = collect($to['basic_info'])->firstWhere('type', 'client_details')['data'];
        expect($details)->toBe(['client_name' => 'Copy Care'])
            ->and(collect($to['basic_info'])->firstWhere('type', 'help_contact')['data'] ?? [])->toBe([]);

        inContract($copy, function () {
            // The layout of the cards, by the same keys.
            $moved = ContractCanvasLayout::query()->first()->cards;
            expect(collect($moved)->pluck('y')->all())->toContain(42);

            // Products with their contract price.
            $prices = app(Catalogue::class)->unitPricesByVariant();
            expect(ContractProductVariant::query()->count())->toBe(1)->and(array_values($prices))->toBe([1000]);

            // Allowance groups and rules; the rule for one site is left behind.
            expect(AllowanceGroup::query()->orderBy('name')->pluck('unit', 'name')->all())->toBe(['Items limit' => 'items', 'Spending limit' => 'money']);
            $items = AllowanceGroup::query()->where('unit', 'items')->sole();
            expect($items->rules()->pluck('quantity')->all())->toBe([3])->and($items->products()->count())->toBe(1);
            expect(AllowanceRule::query()->whereNotNull('account_id')->count())->toBe(0);
            expect(AllowanceRule::query()->where('amount_cents', 25000)->count())->toBe(1);
        });

        // No people, invitations, accounts of the client or orders: only the head office every contract starts with.
        inContract($copy, function () {
            expect(Membership::query()->count())->toBe(0)->and(UserInvitation::query()->count())->toBe(0)->and(Account::query()->count())->toBe(1)
                ->and(DB::table('lunar_orders')->where('contract_id', $this->contract ?? 0)->count())->toBe(0);
        });
    });

    it('is ready to go live once the main contact is answered, when the source was', function () {
        $source = spSource();
        expect(inContract($source, fn () => app(GoLiveChecklist::class)->items()))->toBe([]);
        $by = signedIn(superAdmin());

        $bare = app(StartingPoints::class)->copy($source->id, 'Needs Contact', $by);
        expect(inContract($bare, fn (): array => array_column(app(GoLiveChecklist::class)->items(), 'group')))->not->toBe([]);

        $copy = app(StartingPoints::class)->copy($source->id, 'Ready Copy', $by, GuidedTree::contact(['name' => 'Bea Boss', 'email' => 'bea@copy.test']));
        expect(inContract($copy, fn () => app(GoLiveChecklist::class)->items()))->toBe([]);

        // The contact is the client contact, the help contact and an invited main admin held until go live.
        $parts = spParts($copy);
        expect(collect($parts['basic_info'])->firstWhere('type', 'client_details')['data'])->toMatchArray(['client_name' => 'Ready Copy', 'contact_name' => 'Bea Boss', 'contact_email' => 'bea@copy.test'])
            ->and(collect($parts['basic_info'])->firstWhere('type', 'help_contact')['data']['email'])->toBe('bea@copy.test');
        expect(inContract($copy, fn () => Membership::query()->where('is_main_admin', true)->count()))->toBe(1);
    });

    it('takes a live contract’s published settings, not the draft changes made after', function () {
        $source = spSource('Live Care', live: true, siteRule: false);
        $by = signedIn(superAdmin());
        inContract($source, function () use ($by) {
            $parts = app(ContractParts::class);
            $blocks = collect($parts->all()['returns']->blocks)->map(function (array $block): array {
                $block['type'] === 'returns' && $block['data']['return_days'] = 45;

                return $block;
            })->all();
            $parts->save(ContractPartName::Returns, $blocks, $by, $parts->token(ContractPartName::Returns));
        });

        $copy = app(StartingPoints::class)->copy($source->id, 'From Live', $by);

        expect(collect(spParts($copy)['returns'])->firstWhere('type', 'returns')['data']['return_days'])->toBe(30)
            ->and($copy->status)->toBe(ContractStatus::Draft);
    });

    it('leaves nothing behind when it is refused half way (the contact’s email is already in use)', function () {
        $source = spSource();
        $by = signedIn(superAdmin());
        $count = fn (): array => [Contract::query()->count(), DB::table('contract_parts')->count(), DB::table('allowance_groups')->count(), DB::table('audits')->count(), DB::table('contract_product_variants')->count()];
        $before = $count();

        // The source's own main admin already holds this email, so the invitation (the last step) is refused after everything else was written.
        expect(fn () => app(StartingPoints::class)->copy($source->id, 'Half Made', $by, GuidedTree::contact(['name' => 'Ada Again', 'email' => 'ada@source-care.test'])))->toThrow(ClientAccessRefused::class);

        expect($count())->toBe($before)->and(Contract::query()->where('name', 'Half Made')->exists())->toBeFalse();
    });

    it('is audited: the new contract and its parts name the person who copied it', function () {
        $source = spSource();
        $by = signedIn(superAdmin());
        $copy = app(StartingPoints::class)->copy($source->id, 'Audited Copy', $by);

        $events = DB::table('audits')->where('contract_id', $copy->id)->get();
        expect($events->pluck('event')->unique()->all())->toContain('created', 'updated')
            ->and($events->pluck('user_id')->unique()->all())->toBe([$by->id])
            ->and($events->pluck('auditable_type')->unique()->all())->toContain((new ContractPart)->getMorphClass());
    });

    it('refuses a contract the person may not see, even when its id is posted directly', function () {
        $mine = spSource('Mine Care');
        $theirs = spSource('Theirs Care');
        $limited = limitedStaff(['ViewAny:Contract', 'Create:Contract', 'Update:Contract'], [$mine]);
        signedIn($limited);

        expect(fn () => app(StartingPoints::class)->copy($theirs->id, 'Stolen', $limited))->toThrow(ContractRulesRefused::class);
        expect(Contract::query()->where('name', 'Stolen')->exists())->toBeFalse();

        // On the screen: the contract is not offered, and picking its id is refused.
        $page = Livewire::test(NewContractAssistant::class)->call('chooseStart', 'copy');
        $page->assertSee('Mine Care')->assertDontSee('Theirs Care');
        $page->call('pickSource', $theirs->id)->assertNotFound();
        $page->call('pickSource', $mine->id)->assertHasNoErrors();
        expect(Contract::query()->where('name', 'Stolen')->exists())->toBeFalse();
    });

    it('needs the permission to create a contract and to see the source', function () {
        $source = spSource();

        $cannotCreate = signedIn(staffWith(['ViewAny:Contract', 'Update:Contract']));
        expect(fn () => app(StartingPoints::class)->copy($source->id, 'No Create', $cannotCreate))->toThrow(AuthorizationException::class);

        $cannotSee = signedIn(staffWith(['Create:Contract', 'Update:Contract']));
        expect(fn () => app(StartingPoints::class)->copy($source->id, 'No View', $cannotSee))->toThrow(AuthorizationException::class);

        expect(Contract::query()->whereIn('name', ['No Create', 'No View'])->exists())->toBeFalse();
    });
});

describe('Templates', function () {
    it('round-trips: save a template from a contract, then start a new draft from it', function () {
        $source = spSource();
        $keeper = signedIn(staffWith(['ViewAny:Contract', 'Manage:ContractTemplate']));

        $template = app(ContractTemplates::class)->save($source, 'Care starter', $keeper);

        expect($template->name)->toBe('Care starter')->and($template->source_contract_name)->toBe('Source Care')->and($template->created_by)->toBe($keeper->id);
        // No client data in what was kept.
        $json = json_encode($template->fresh()->setup);
        expect($json)->not->toContain('ada@source-care.test')->not->toContain('Ada Admin')->not->toContain('Source Care');

        $maker = signedIn(spStaff());
        $copy = app(ContractTemplates::class)->start($template->id, 'From Template', $maker, GuidedTree::contact(['name' => 'Cy Client', 'email' => 'cy@template.test']));

        expect($copy->status)->toBe(ContractStatus::Draft)
            ->and(spSetup(spParts($copy)))->toEqual(spSetup(spParts($source)))
            ->and(inContract($copy, fn () => app(GoLiveChecklist::class)->items()))->toBe([])
            ->and(inContract($copy, fn () => ContractProductVariant::query()->count()))->toBe(1);
    });

    it('keeps a template after the contract it came from has changed', function () {
        $source = spSource();
        $keeper = signedIn(staffWith(['ViewAny:Contract', 'Manage:ContractTemplate']));
        $template = app(ContractTemplates::class)->save($source, 'Frozen', $keeper);
        $before = $template->fresh()->setup;

        $by = signedIn(superAdmin());
        inContract($source, function () use ($by) {
            $parts = app(ContractParts::class);
            $blocks = collect($parts->all()['returns']->blocks)->map(function (array $block): array {
                $block['type'] === 'returns' && $block['data']['return_days'] = 99;

                return $block;
            })->all();
            $parts->save(ContractPartName::Returns, $blocks, $by, $parts->token(ContractPartName::Returns));
        });

        expect(ContractTemplate::query()->find($template->id)->setup)->toBe($before);
    });

    it('deletes softly and restores, with the name kept unique among the kept ones', function () {
        $source = spSource();
        $keeper = signedIn(staffWith(['ViewAny:Contract', 'Manage:ContractTemplate']));
        $service = app(ContractTemplates::class);
        $template = $service->save($source, 'Care starter', $keeper);

        expect(fn () => $service->save($source, 'CARE STARTER', $keeper))->toThrow(ContractRulesRefused::class);

        $service->delete($template->id, $keeper);
        expect(ContractTemplate::query()->count())->toBe(0)->and(ContractTemplate::onlyTrashed()->count())->toBe(1);
        expect(fn () => app(ContractTemplates::class)->start($template->id, 'From Deleted', signedIn(spStaff())))->toThrow(ContractRulesRefused::class);

        // The name can be used again while it is deleted; then the old one can't come back under it.
        $signedIn = signedIn($keeper);
        $other = $service->save($source, 'Care starter', $signedIn);
        expect(fn () => $service->restore($template->id, $signedIn))->toThrow(ContractRulesRefused::class);
        $service->rename($other->id, 'Care starter 2', $signedIn);
        $service->restore($template->id, $signedIn);
        expect(ContractTemplate::query()->count())->toBe(2);
    });

    it('is audited without the copy of the setup', function () {
        $source = spSource();
        $keeper = signedIn(staffWith(['ViewAny:Contract', 'Manage:ContractTemplate']));
        $template = app(ContractTemplates::class)->save($source, 'Audited', $keeper);
        app(ContractTemplates::class)->rename($template->id, 'Audited again', $keeper);
        app(ContractTemplates::class)->delete($template->id, $keeper);

        $rows = DB::table('audits')->where('auditable_type', (new ContractTemplate)->getMorphClass())->where('auditable_id', $template->id)->orderBy('id')->get();
        expect($rows->pluck('event')->all())->toBe(['created', 'updated', 'deleted'])
            ->and($rows->pluck('user_id')->unique()->all())->toBe([$keeper->id])
            ->and(json_encode($rows->all()))->not->toContain('ada@source-care.test')->not->toContain('"setup"');
    });

    it('needs its own permission, in both directions', function () {
        $source = spSource();
        $keeper = staffWith(['ViewAny:Contract', 'Manage:ContractTemplate']);
        $maker = staffWith(['ViewAny:Contract', 'Create:Contract', 'Update:Contract']);
        $service = app(ContractTemplates::class);

        // Create:Contract alone can't keep templates.
        signedIn($maker);
        expect(fn () => $service->save($source, 'Nope', $maker))->toThrow(AuthorizationException::class);
        $this->get('/admin/contracts/templates')->assertForbidden();
        $this->flushSession();

        // The template permission alone can keep templates but can't start a contract.
        signedIn($keeper);
        $template = $service->save($source, 'Mine', $keeper);
        $this->get('/admin/contracts/templates')->assertOk()->assertSee('Mine');
        expect(fn () => $service->start($template->id, 'No Create', $keeper))->toThrow(AuthorizationException::class);
        $service->rename($template->id, 'Mine too', $keeper);

        // Create:Contract starts from it, and can't rename, delete or restore it.
        $this->flushSession();
        signedIn($maker);
        expect(fn () => $service->rename($template->id, 'Hijack', $maker))->toThrow(AuthorizationException::class)
            ->and(fn () => $service->delete($template->id, $maker))->toThrow(AuthorizationException::class)
            ->and(fn () => $service->restore($template->id, $maker))->toThrow(AuthorizationException::class);
        expect(ContractTemplate::query()->find($template->id)->name)->toBe('Mine too');
    });

    it('can only be saved from a contract the person may see', function () {
        $mine = spSource('Mine Care');
        $theirs = spSource('Theirs Care');
        $limited = limitedStaff(['ViewAny:Contract', 'Manage:ContractTemplate'], [$mine]);
        signedIn($limited);

        expect(fn () => app(ContractTemplates::class)->save($theirs, 'Leak', $limited))->toThrow(ContractRulesRefused::class);
        expect(ContractTemplate::query()->count())->toBe(0);
        app(ContractTemplates::class)->save($mine, 'Allowed', $limited);
        expect(ContractTemplate::query()->count())->toBe(1);
    });
});

describe('the screens', function () {
    it('lists the templates with who made them, when and from which contract, and renames, deletes and restores', function () {
        $source = spSource();
        $keeper = signedIn(staffWith(['ViewAny:Contract', 'Manage:ContractTemplate'], ['first_name' => 'Kim', 'last_name' => 'Keeper']));
        $template = app(ContractTemplates::class)->save($source, 'Care starter', $keeper);

        Livewire::test(TemplatesPage::class)->assertSee('Care starter')->assertSee('Source Care')->assertSee('Kim Keeper')
            ->assertDontSee('Coming later')
            ->callTableAction('rename', (string) $template->id, ['name' => 'Care starter v2'])->assertSee('Care starter v2')
            ->callTableAction('delete', (string) $template->id)->assertDontSee('Care starter v2')
            ->set('deleted', true)->assertSee('Care starter v2')
            ->callTableAction('restore', (string) $template->id)->assertDontSee('Care starter v2');

        expect(ContractTemplate::query()->find($template->id)->name)->toBe('Care starter v2');
    });

    it('offers Save as template on a contract page only with the template permission', function () {
        $source = spSource();

        signedIn(staffWith(['ViewAny:Contract', 'Update:Contract']));
        $this->get(ContractBlueprint::urlFor($source->slug))->assertOk()->assertDontSee('Save as template');

        $this->flushSession();
        $keeper = signedIn(staffWith(['ViewAny:Contract', 'Manage:ContractTemplate']));
        $this->get(ContractBlueprint::urlFor($source->slug))->assertOk()->assertSee('Save as template');

        Livewire::test(ContractBlueprint::class, ['contract' => $source->slug])->callAction('saveTemplate', ['name' => 'From the page'])->assertHasNoActionErrors();
        expect(ContractTemplate::query()->where('name', 'From the page')->where('source_contract_id', $source->id)->exists())->toBeTrue();
    });

    it('copies another contract from New contract: pick, name, the main contact, then the go-live reasons', function () {
        $source = spSource();
        signedIn(superAdmin());

        $page = Livewire::test(NewContractAssistant::class)->assertDontSee('Coming later')->assertSee('Copy another contract')->assertSee('Start from a template')
            ->call('chooseStart', 'copy')->assertSee('Source Care');
        $page->call('continueToContact')->assertHasErrors(['sourceId', 'copyName']);
        $page->call('pickSource', $source->id)->set('copyName', 'Screen Copy')->call('continueToContact')->assertHasNoErrors()
            ->assertSee('Who is the main contact?')->assertSee('Create contract');
        $page->set('contactName', 'Dee Dee')->set('contactEmail', 'not-an-email')->call('createFromStart')->assertHasErrors(['answers.contact']);
        expect(Contract::query()->where('name', 'Screen Copy')->exists())->toBeFalse();

        $page->set('contactEmail', 'dee@screen.test')->call('createFromStart')->assertHasNoErrors()->assertSee('Ready to go live')->assertSee('Go live');
        expect(Contract::query()->where('name', 'Screen Copy')->sole()->status)->toBe(ContractStatus::Draft);
    });

    it('shows the real go-live reasons when the copy is not ready', function () {
        signedIn(superAdmin());
        $blank = app(NewContract::class)->create('Blank Source', auth('staff')->user());

        Livewire::test(NewContractAssistant::class)->call('chooseStart', 'copy')->call('pickSource', $blank->id)->set('copyName', 'Not Ready')->call('continueToContact')
            ->set('contactName', 'Fay')->set('contactEmail', 'fay@notready.test')->call('createFromStart')
            ->assertSee('Not ready to go live yet')->assertDontSee('Ready to go live')->assertSee('Review details first');
    });

    it('starts from a template on New contract, and shows the real reasons when it is not ready', function () {
        $source = spSource();
        $keeper = signedIn(superAdmin());
        $template = app(ContractTemplates::class)->save($source, 'Care starter', $keeper);

        $page = Livewire::test(NewContractAssistant::class)->call('chooseStart', 'template')->assertSee('Care starter');
        $page->call('pickSource', $template->id)->set('copyName', 'Template Screen')->call('continueToContact')
            ->set('contactName', 'Eve')->set('contactEmail', 'eve@template.test')->call('createFromStart')->assertSee('Ready to go live');

        $page->call('chooseStart', 'template')->assertStatus(422);
        Livewire::test(NewContractAssistant::class)->call('chooseStart', 'template')->call('pickSource', 99999)->assertNotFound();
    });
});
