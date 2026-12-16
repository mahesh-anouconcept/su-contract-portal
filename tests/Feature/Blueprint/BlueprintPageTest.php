<?php

use App\Auth\StaffRoles;
use App\ContractEngine\Blocks\BlockRegistry;
use App\Enums\ContractPartName;
use App\Enums\ContractStatus;
use App\Filament\Staff\Pages\ContractBlueprint;
use App\Filament\Staff\Pages\ContractHub;
use App\Models\Contract;
use App\Models\ContractPart;
use App\Models\LibraryBlock;
use App\Models\LibraryBlockVersion;
use App\Support\ContractContext;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Builder;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function () {
    app(StaffRoles::class)->seedRoles();
    Filament::setCurrentPanel(Filament::getPanel('lunar'));
    $this->a = Contract::factory()->create(['name' => 'Alpha', 'status' => ContractStatus::Draft]);
    $this->b = Contract::factory()->create(['name' => 'Bravo', 'status' => ContractStatus::Draft]);
    $this->editor = builderStaff();
    $this->viewer = staffWith(['ViewAny:Contract']);
    app(ContractContext::class)->set($this->a);
});

function blueprintPage(Contract $contract): Testable
{
    return Livewire::test(ContractBlueprint::class, ['contract' => $contract->slug]);
}

/** Creates a block of your own through the page: an unsaved card, then a name and one field, which saves it. */
function newBlock(Testable $page, string $part, string $name = 'New block'): Testable
{
    return $page->call('addBlock', $part, 'new')
        ->set('data.name', $name)
        ->set('data.fields', [(string) Str::uuid() => ['type' => 'text', 'data' => ['key' => null, 'label' => 'Code', 'required' => false, 'filled_by' => 'orderer', 'shows_on' => ['order_form']]]])
        ->call('saveEditor');
}

/** @return list<array<string, mixed>> the blocks stored in a part of contract A */
function storedBlocks(string $part): array
{
    return ContractPart::query()->where('part', $part)->first()?->blocks ?? [];
}

describe('who can open the page', function () {
    it('opens for staff who can see contracts, and shows the three columns', function () {
        signedIn($this->viewer);

        $this->get("/admin/contracts/{$this->a->slug}/blueprint")->assertOk()
            ->assertSee('Block library')->assertSee('This contract’s blueprint')->assertSee('Block editor')->assertSee('Blueprint check')
            ->assertSee('Basic info')->assertSee('Invoices');
    });

    it('refuses staff without "See contracts", with 403', function () {
        signedIn(staffWith(['ViewAny:Staff', 'Update:Contract', 'Manage:BlockLibrary']));
        $this->get("/admin/contracts/{$this->a->slug}/blueprint")->assertForbidden();

        $this->flushSession();
        signedIn(staffMember());
        $this->get("/admin/contracts/{$this->a->slug}/blueprint")->assertForbidden();
    });

    it('answers 404 for a contract the staff member cannot see, and for one that does not exist', function () {
        signedIn(limitedStaff(['ViewAny:Contract', 'Update:Contract'], [$this->a]));

        $this->get("/admin/contracts/{$this->a->slug}/blueprint")->assertOk();
        $this->get("/admin/contracts/{$this->b->slug}/blueprint")->assertNotFound();
        $this->get('/admin/contracts/no-such-contract/blueprint')->assertNotFound();
    });

    it('sends guests to sign in and staff without MFA to set it up', function () {
        $this->get("/admin/contracts/{$this->a->slug}/blueprint")->assertRedirect('/admin');

        signedIn(staffMember(mfa: false, roles: ['super_admin']));
        $this->get("/admin/contracts/{$this->a->slug}/blueprint")->assertRedirect('/admin/multi-factor-authentication/set-up');
    });

    it('keeps client people out: the page is on the staff panel only', function () {
        $world = clientWorld();
        actAs($world['owner']);

        $this->get("/admin/contracts/{$world['contract']->slug}/blueprint")->assertRedirect('/admin');
    });

    it('is a tab of the contract hub, for the same people', function () {
        signedIn($this->viewer);

        $tabs = Livewire::test(ContractHub::class, ['contract' => $this->a->slug])->instance()->tabs();
        expect($tabs)->toHaveKey('blueprint');
    });
});

describe('changing the blueprint', function () {
    it('adds, moves and removes a block, and each change is stored', function () {
        signedIn($this->editor);
        $page = newBlock(blueprintPage($this->a), 'ordering')->assertSet('notice', '');

        expect(storedBlocks('ordering'))->toHaveCount(1)->and(storedBlocks('ordering')[0]['data']['name'])->toBe('New block');

        newBlock($page, 'ordering')->assertSet('notice', '');
        [$first, $second] = array_column(storedBlocks('ordering'), 'key');

        $page->call('moveBlock', 'ordering', $second, -1);
        expect(array_column(storedBlocks('ordering'), 'key'))->toBe([$second, $first]);

        $page->call('dropBlock', 'ordering', $second, 1);
        expect(array_column(storedBlocks('ordering'), 'key'))->toBe([$first, $second]);

        $page->call('select', 'ordering', $first)->call('removeBlock');
        expect(array_column(storedBlocks('ordering'), 'key'))->toBe([$second])->and($page->get('selKey'))->toBeNull();
    });

    it('saves the editor: a renamed block, and each field type with money stored in cents', function () {
        signedIn($this->editor);
        $page = newBlock(blueprintPage($this->a), 'payments');
        $key = storedBlocks('payments')[0]['key'];
        $item = fn (string $type, array $data): array => ['type' => $type, 'data' => ['key' => null, 'required' => false, 'filled_by' => 'orderer', 'shows_on' => ['order_form'], ...$data]];

        $page->assertSet('selKey', $key)
            ->set('data.name', 'Purchase order')
            ->set('data.fields', [
                (string) Str::uuid() => $item('text', ['label' => 'PO number']),
                (string) Str::uuid() => $item('money', ['label' => 'Budget', 'required' => true]),
                (string) Str::uuid() => $item('choice', ['label' => 'Level', 'choices' => ['A', 'B']]),
            ])
            ->call('saveEditor')->assertSet('notice', '');

        $block = storedBlocks('payments')[0];
        $fields = collect($block['data']['fields'])->keyBy('label');

        expect($block['key'])->toBe($key)->and($block['data']['name'])->toBe('Purchase order')
            ->and($fields['Budget']['type'])->toBe('number')->and($fields['Budget']['unit'])->toBe('cents')->and($fields['Budget']['required'])->toBeTrue()
            ->and($fields['Level']['choices'])->toBe(['A', 'B'])
            ->and($fields['PO number']['key'])->not->toBeNull();
    });

    it('links one block to another block’s field, and refuses to remove a target that is linked', function () {
        signedIn($this->editor);
        $page = newBlock(blueprintPage($this->a), 'payments');
        $target = addBlueprintBlock('delivery', 'Site', [bpField('Site code')], $this->editor);
        $page->call('reload');
        $from = storedBlocks('payments')[0]['key'];
        $page->call('select', 'payments', $from)
            ->set('data.fields', [(string) Str::uuid() => ['type' => 'relation', 'data' => ['key' => null, 'label' => 'Site', 'required' => false, 'kind' => 'many', 'block' => $target['key'], 'field' => $target['data']['fields'][0]['key']]]])
            ->call('saveEditor')->assertSet('notice', '');

        expect(storedBlocks('payments')[0]['data']['fields'][0]['relation'])->toEqual(['block' => $target['key'], 'field' => $target['data']['fields'][0]['key'], 'kind' => 'many']);

        $page->call('select', 'delivery', $target['key'])->call('removeBlock');
        expect($page->get('notice'))->toContain('Not saved')->and(storedBlocks('delivery'))->toHaveCount(1);
    });

    it('opens a ready-made block as not saved yet, and saves it once its settings are valid', function () {
        signedIn($this->editor);
        $page = blueprintPage($this->a)->call('addBlock', 'payments', 'ready:who_pays');

        expect(storedBlocks('payments'))->toBe([]);
        $page->assertSet('selType', 'who_pays')->assertSee('not saved yet');

        $page->call('saveEditor');
        expect($page->get('notice'))->toStartWith('Not saved')->and(storedBlocks('payments'))->toBe([]);

        $page->set('data.settings.payer_model', 'person')->call('saveEditor')->assertSet('notice', '');
        expect(storedBlocks('payments'))->toHaveCount(1)->and(storedBlocks('payments')[0]['type'])->toBe('who_pays');
    });

    it('refuses a ready-made block that belongs to another part', function () {
        signedIn($this->editor);

        blueprintPage($this->a)->call('addBlock', 'ordering', 'ready:who_pays')->assertNotFound();
    });

    it('copies a library block into a part with the screen’s token', function () {
        signedIn($this->editor);
        $library = LibraryBlock::factory()->create(['name' => 'Cost centre']);
        LibraryBlockVersion::factory()->create(['library_block_id' => $library->id, 'number' => 1, 'created_by' => $this->editor->id, 'fields' => [['label' => 'Code', 'type' => 'text', 'required' => true, 'filled_by' => 'orderer', 'shows_on' => ['order_form'], 'choices' => []]]]);

        blueprintPage($this->a)->call('addBlock', 'invoices', 'library:'.$library->id)->assertSet('notice', '');

        expect(storedBlocks('invoices')[0]['data']['name'])->toBe('Cost centre')->and(storedBlocks('invoices')[0]['data']['source']['library_block_id'])->toBe($library->id);
    });

    it('says so when someone else changed the part since the screen loaded it', function () {
        signedIn($this->editor);
        $page = blueprintPage($this->a);
        saveBlueprintPart('ordering', [bpBlock('Added elsewhere')], $this->editor);

        newBlock($page, 'ordering')->assertSet('notice', 'Someone else changed this part. Reload to see their change.');
        expect(storedBlocks('ordering'))->toHaveCount(1);

        newBlock($page->call('reload')->assertSet('notice', ''), 'ordering')->assertSet('notice', '');
        expect(storedBlocks('ordering'))->toHaveCount(2);
    });

    it('lets two people change different parts at once', function () {
        signedIn($this->editor);
        $page = blueprintPage($this->a);
        saveBlueprintPart('delivery', [bpBlock('Elsewhere')], $this->editor);

        newBlock($page, 'ordering')->assertSet('notice', '');
        expect(storedBlocks('ordering'))->toHaveCount(1);
    });

    it('keeps a new block of your own as an unsaved card until it has a name and a field, also on a live contract', function () {
        publishContractVersion();
        expect($this->a->fresh()->status)->toBe(ContractStatus::Live);
        $before = ContractPart::query()->where('part', 'invoices')->first()->blocks;
        signedIn($this->editor);
        $page = blueprintPage($this->a)->call('addBlock', 'invoices', 'new')->assertSee('not saved yet');

        $page->call('saveEditor');
        expect($page->get('notice'))->toBe('Not saved: give the block a name and add at least one field.')
            ->and(ContractPart::query()->where('part', 'invoices')->first()->blocks)->toBe($before);

        $page->set('data.name', 'Cost centre')->call('saveEditor');
        expect($page->get('notice'))->toStartWith('Not saved')->and(ContractPart::query()->where('part', 'invoices')->first()->blocks)->toBe($before);

        newBlock($page, 'invoices', 'Cost centre')->assertSet('notice', '');
        expect(ContractPart::query()->where('part', 'invoices')->first()->blocks)->toHaveCount(count($before) + 1);
    });

    it('refuses every change without "Change how a contract is set up", on the server', function () {
        signedIn($this->viewer);

        foreach ([['addBlock', ['ordering', 'new']], ['addBlock', ['payments', 'ready:who_pays']], ['saveEditor', []], ['removeBlock', []], ['moveBlock', ['ordering', 'x', 1]], ['dropBlock', ['ordering', 'x', 0]]] as [$method, $arguments]) {
            blueprintPage($this->a)->call($method, ...$arguments)->assertForbidden();
        }

        expect(ContractPart::query()->count())->toBe(0);
    });

    it('cannot open or change a block of another contract by its key', function () {
        $other = inContract($this->b, fn () => addBlueprintBlock('ordering', 'Bravo only', null, $this->editor));
        app(ContractContext::class)->set($this->a);
        signedIn($this->editor);
        $page = blueprintPage($this->a);

        $page->call('select', 'ordering', $other['key'])->assertNotFound();
        $page->call('moveBlock', 'ordering', $other['key'], 1)->assertNotFound();
        $page->set('selKey', $other['key'])->assertSet('selKey', null);
    });
});

describe('keep in my library', function () {
    it('is hidden without Manage:BlockLibrary, and shown with it', function () {
        signedIn($this->editor);
        $block = addBlueprintBlock('ordering', 'Cost centre', null, $this->editor);
        blueprintPage($this->a)->call('select', 'ordering', $block['key'])->assertActionHidden('keep')->assertDontSee('Keep in my library');

        $this->flushSession();
        signedIn(builderStaff(['Manage:BlockLibrary']));
        blueprintPage($this->a)->call('select', 'ordering', $block['key'])->assertActionVisible('keep')->assertSee('Keep in my library');
    });

    it('is refused by the server without the permission, and works with it', function () {
        $block = addBlueprintBlock('ordering', 'Cost centre', [bpField('Code', 'choice', ['choices' => ['Secret client list']])], $this->editor);
        signedIn($this->editor);
        $page = blueprintPage($this->a)->call('select', 'ordering', $block['key']);

        expect(fn () => $page->callAction('keep'))->toThrow(Exception::class);
        expect(LibraryBlock::query()->count())->toBe(0);

        $this->flushSession();
        signedIn(builderStaff(['Manage:BlockLibrary']));
        blueprintPage($this->a)->call('select', 'ordering', $block['key'])->callAction('keep');

        $saved = LibraryBlockVersion::query()->first();
        expect(LibraryBlock::query()->count())->toBe(1)->and($saved->fields[0]['choices'])->toBe([]);
    });
});

describe('what the page shows', function () {
    it('shows labels as escaped text', function () {
        saveBlueprintPart('ordering', [bpBlock('<script>alert(1)</script>', [bpField('<img src=x onerror=alert(2)>')])], $this->editor);
        signedIn($this->editor);
        $block = storedBlocks('ordering')[0];

        $html = $this->get("/admin/contracts/{$this->a->slug}/blueprint")->assertOk()->getContent();
        expect($html)->toContain('&lt;script&gt;alert(1)&lt;/script&gt;')->and($html)->not->toContain('<script>alert(1)</script>');

        $open = blueprintPage($this->a)->call('select', 'ordering', $block['key'])->html();
        expect($open)->not->toContain('<img src=x onerror=alert(2)>')->and($open)->not->toContain('<script>alert(1)</script>');
    });

    it('shows each block’s links as chips, and what the contract still needs', function () {
        $target = addBlueprintBlock('delivery', 'Site', [bpField('Site code')], $this->editor);
        saveBlueprintPart('payments', [bpBlock('Billing', [bpRelation('Site', $target['key'], $target['data']['fields'][0]['key'])])], $this->editor);
        signedIn($this->editor);

        blueprintPage($this->a)->assertSee('uses Site › Site code')->assertSee('Add the “Who pays” block.');
    });

    it('shows block help only behind an information icon, and gives each card its own accessible name', function () {
        signedIn($this->editor);
        $page = blueprintPage($this->a)->call('addBlock', 'payments', 'ready:who_pays');
        $description = app(BlockRegistry::class)->forPart(ContractPartName::Payments)['who_pays']->description();

        expect($page->html())->not->toContain('>'.e($description).'<')->and($page->html())->toContain('aria-label="'.e($description).'"');

        $page->set('data.settings.payer_model', 'person')->call('saveEditor');
        $page->assertSeeHtml('aria-label="Open the Who pays block in Payments"');
    });

    it('offers the Relation type only when another block has a field to link to', function () {
        signedIn($this->editor);
        $types = fn (Testable $page): array => array_map(fn ($block) => $block->getName(), collect($page->instance()->getSchema('form')->getComponents())->first(fn ($component) => $component instanceof Builder)->getBlocks());

        $page = newBlock(blueprintPage($this->a), 'payments');
        expect($types($page))->not->toContain('relation')->and($types($page))->toContain('text');

        addBlueprintBlock('delivery', 'Site', [bpField('Site code')], $this->editor);
        $page = blueprintPage($this->a)->call('select', 'payments', storedBlocks('payments')[0]['key']);
        expect($types($page))->toContain('relation');
    });

    it('shows each field as one row: name, type and detail', function () {
        saveBlueprintPart('ordering', [bpBlock('Levels', [bpField('Grade', 'choice', ['choices' => ['A', 'B'], 'required' => true])])], $this->editor);
        signedIn($this->editor);

        blueprintPage($this->a)->call('select', 'ordering', storedBlocks('ordering')[0]['key'])->assertSeeHtml('Grade')->assertSeeHtml('· Pick list')->assertSeeHtml('Required · 2 options');
    });

    it('says why a field that another block links to cannot be removed, and keeps the field', function () {
        $target = addBlueprintBlock('delivery', 'Site', [bpField('Site code')], $this->editor);
        saveBlueprintPart('payments', [bpBlock('Billing', [bpRelation('Site', $target['key'], $target['data']['fields'][0]['key'])])], $this->editor);
        signedIn($this->editor);

        $page = blueprintPage($this->a)->call('select', 'delivery', $target['key'])
            ->set('data.fields', [(string) Str::uuid() => ['type' => 'text', 'data' => ['key' => null, 'label' => 'Other', 'required' => false, 'filled_by' => 'orderer', 'shows_on' => ['order_form']]]]);

        // Changing the field list saves it (the Builder's own update), and the refusal says why.
        expect($page->get('notice'))->toContain('“Site code” is used by “Billing”')
            ->and(storedBlocks('delivery')[0]['data']['fields'])->toHaveCount(1)
            ->and(collect((array) $page->get('data.fields'))->pluck('data.label')->values()->all())->toBe(['Site code']);
        $page->assertSee('Billing');
    });

    it('shows the refusal when a linked field is deleted with the field row’s Delete action', function () {
        $target = addBlueprintBlock('delivery', 'Site', [bpField('Site code')], $this->editor);
        saveBlueprintPart('payments', [bpBlock('Billing', [bpRelation('Site', $target['key'], $target['data']['fields'][0]['key'])])], $this->editor);
        signedIn($this->editor);
        $page = blueprintPage($this->a)->call('select', 'delivery', $target['key']);
        $item = array_key_first((array) $page->get('data.fields'));

        $page->callAction(TestAction::make('delete')->schemaComponent('fields')->arguments(['item' => $item]))
            ->assertNotified('Not saved')
            ->assertSee('Billing');

        expect($page->get('notice'))->toContain('“Site code” is used by “Billing”')->and(storedBlocks('delivery')[0]['data']['fields'])->toHaveCount(1);

        // The blur that follows the dialog saves nothing and does not wipe the message; the editor shows it too.
        $page->call('saveEditor');
        expect($page->get('notice'))->toContain('“Site code” is used by “Billing”');
        $page->assertSeeHtml('data-test="editor-notice"');
    });

    it('on a live contract, says which block uses a deleted linked field, with the block’s own names', function (bool $twoFields) {
        publishContractVersion();
        expect($this->a->fresh()->status)->toBe(ContractStatus::Live);
        $target = addBlueprintBlock('invoices', 'Cost centres', [bpField('Cost centre'), ...($twoFields ? [bpField('Region')] : [])], $this->editor);
        $before = storedBlocks('payments');
        saveBlueprintPart('payments', [...$before, bpBlock('New block', [bpRelation('Centre', $target['key'], $target['data']['fields'][0]['key'])])], $this->editor);
        signedIn($this->editor);
        $page = blueprintPage($this->a)->call('select', 'invoices', $target['key']);
        $item = array_key_first((array) $page->get('data.fields'));

        $page->callAction(TestAction::make('delete')->schemaComponent('fields')->arguments(['item' => $item]))->assertNotified('Not saved');

        expect($page->get('notice'))->toBe('Not saved: “Cost centre” is used by “New block”. Remove that link first.')
            ->and($page->get('notice'))->not->toContain('Blueprint block')
            ->and(storedBlocks('invoices'))->toHaveCount(count(storedBlocks('invoices')))
            ->and(collect(storedBlocks('invoices'))->firstWhere('key', $target['key'])['data']['fields'])->toHaveCount($twoFields ? 2 : 1);
        $page->assertSeeHtml('data-test="editor-notice"');
    })->with(['the only field' => [false], 'one of two fields' => [true]]);

    it('names an unfinished blueprint block by its own name', function () {
        $missing = app(BlockRegistry::class)->missing(ContractPartName::Invoices, [bpBlock('Cost centres', [])]);

        expect(implode(' ', $missing))->toContain('“Cost centres”')->not->toContain('Blueprint block');
    });

    it('names new blocks New block, New block 2, New block 3', function () {
        signedIn($this->editor);
        $page = newBlock(blueprintPage($this->a), 'ordering', 'New block');
        $page->call('addBlock', 'ordering', 'new')->assertSet('data.name', 'New block 2');
        $page->set('data.name', 'New block 2');
        newBlock($page, 'ordering', 'New block 2');

        $page->call('addBlock', 'payments', 'new')->assertSet('data.name', 'New block 3');
    });

    it('gives the keyboard route: an "Add to this part" list for every part', function () {
        signedIn($this->editor);

        blueprintPage($this->a)->assertSeeHtml('data-add-to="ordering"')->assertSeeHtml('value="ready:who_pays"')->assertSeeHtml('aria-label="Add to Payments"');
    });

    it('does not offer changes to staff who cannot make them', function () {
        signedIn($this->viewer);

        blueprintPage($this->a)->assertDontSee('+ Create block')->assertDontSeeHtml('data-add-to=');
    });
});
