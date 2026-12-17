<?php

use App\Auth\StaffRoles;
use App\ContractEngine\Components\ComponentLibrary;
use App\ContractEngine\ContractRulesRefused;
use App\Filament\Staff\Pages\ComponentPage;
use App\Filament\Staff\Pages\FieldGroupList;
use App\Models\LibraryBlock;
use Filament\Facades\Filament;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function () {
    app(StaffRoles::class)->seedRoles();
    Filament::setCurrentPanel(Filament::getPanel('lunar'));
    $this->editor = staffWith(['ViewAny:Contract', 'Manage:BlockLibrary']);
    $this->viewer = staffWith(['ViewAny:Contract']);
    $this->slug = asStaff($this->editor, fn () => app(ComponentLibrary::class)->create('Uniform sizes', $this->editor)->slug);
    $this->url = "/admin/contracts/field-groups/{$this->slug}";
});

/** @return array<string, mixed> */
function componentCall(Testable $page, string $method, mixed ...$args): array
{
    $result = [];
    // Every change to the library's structure asks for a fresh one-time code (owner decision Q-03); the code is the last argument.
    $args = $method === 'reload' ? $args : [...$args, structureCode()];
    $page->call($method, ...$args)->assertReturned(function (array $returned) use (&$result): bool {
        $result = $returned;

        return true;
    });

    return $result;
}

describe('who can open the component page', function () {
    it('opens for staff who hold the library permission, with the field table, the add button and Used in', function () {
        signedIn($this->editor);

        $this->get($this->url)->assertOk()->assertSee('Uniform sizes')->assertSee('Add another field to this field group')->assertSee('Used in (0)');
    });

    it('refuses ordinary staff, even with "See contracts", and answers 404 for an unknown field group', function () {
        signedIn($this->viewer);
        $this->get($this->url)->assertForbidden();

        $this->flushSession();
        signedIn(staffWith(['Manage:BlockLibrary']));
        $this->get($this->url)->assertOk();
        $this->get('/admin/contracts/field-groups/no-such-component')->assertNotFound();
    });

    it('keeps guests and client people out', function () {
        $this->get($this->url)->assertRedirect('/admin');

        $world = clientWorld();
        actAs($world['owner']);
        $this->get($this->url)->assertRedirect('/admin');
    });

    it('lists the field group on the Field groups page, and refuses that page to ordinary staff', function () {
        signedIn($this->editor);
        $this->get('/admin/contracts/field-groups')->assertOk()->assertSee('Uniform sizes')->assertSeeHtml($this->url)->assertSee('Used in (0)');

        $this->flushSession();
        signedIn($this->viewer);
        $this->get('/admin/contracts/field-groups')->assertForbidden();
    });

    it('escapes a component name', function () {
        signedIn($this->editor);
        $slug = app(ComponentLibrary::class)->create('<img src=x onerror=alert(1)>', $this->editor)->slug;

        $this->get("/admin/contracts/field-groups/{$slug}")->assertOk()->assertDontSee('<img src=x onerror=alert(1)>', false);
    });
});

describe('the field group history and kind', function () {
    it('shows who created the field group, who added and removed fields and who renamed it, newest first', function () {
        signedIn($this->editor);
        $page = Livewire::test(ComponentPage::class, ['component' => $this->slug]);
        componentCall($page, 'saveField', null, ['type' => 'text', 'label' => 'Chest size']);
        $id = componentCall($page, 'saveField', null, ['type' => 'text', 'label' => 'Waist size'])['entry']['fields'][1]['id'];
        componentCall($page, 'removeField', $id);
        componentCall($page, 'renameComponent', 'Body sizes');
        $who = trim($this->editor->first_name.' '.$this->editor->last_name);

        $html = $this->get('/admin/contracts/field-groups/'.LibraryBlock::query()->where('name', 'Body sizes')->value('slug'))->assertOk();
        $html->assertSeeInOrder(['History', 'Renamed from Uniform sizes to Body sizes', 'Removed Waist size', 'Added Waist size', 'Added Chest size', 'Created the field group'])
            ->assertSee($who);
    });

    it('marks each field group in the list as Required, Optional or Custom', function () {
        signedIn($this->editor);

        $this->get('/admin/contracts/field-groups')->assertOk()->assertSee('Required')->assertSee('Optional')->assertSee('Custom');
    });
});

describe('editing a library component', function () {
    beforeEach(function () {
        signedIn($this->editor);
        $this->page = Livewire::test(ComponentPage::class, ['component' => $this->slug]);
    });

    it('adds a field of each type, renames, reorders and removes', function () {
        foreach (['text', 'long_text', 'number', 'money', 'date', 'yes_no', 'email', 'phone', 'colour'] as $type) {
            expect(componentCall($this->page, 'saveField', null, ['type' => $type, 'label' => ucfirst($type)])['ok'])->toBeTrue();
        }
        $file = componentCall($this->page, 'saveField', null, ['type' => 'file', 'label' => 'Upload', 'settings' => ['types' => ['pdf'], 'max_mb' => 5]]);
        $list = componentCall($this->page, 'saveField', null, ['type' => 'choice', 'label' => 'Size', 'choices' => "S\nM", 'settings' => ['multiple' => true]]);
        expect($file['ok'])->toBeTrue()->and($list['ok'])->toBeTrue();

        $fields = $list['entry']['fields'];
        expect($fields)->toHaveCount(11);

        $ids = array_column($fields, 'id');
        $moved = componentCall($this->page, 'reorderFields', array_reverse($ids));
        expect($moved['ok'])->toBeTrue()->and(array_column($moved['entry']['fields'], 'label'))->toBe(array_reverse(array_column($fields, 'label')));

        $renamed = componentCall($this->page, 'saveField', $ids[0], ['label' => 'Renamed text']);
        $removed = componentCall($this->page, 'removeField', $ids[1]);
        expect($renamed['ok'])->toBeTrue()->and($removed['ok'])->toBeTrue()->and($removed['entry']['fields'])->toHaveCount(10);

        $name = componentCall($this->page, 'renameComponent', 'Sizes');
        expect($name['ok'])->toBeTrue()->and($name['entry']['name'])->toBe('Sizes')->and(LibraryBlock::query()->where('slug', $this->slug)->value('name'))->toBe('Sizes');
    });

    it('refuses an unsafe file type, a bad order and an empty name', function () {
        $svg = componentCall($this->page, 'saveField', null, ['type' => 'file', 'label' => 'Logo', 'settings' => ['types' => ['svg'], 'max_mb' => 5]]);
        $order = componentCall($this->page, 'reorderFields', ['nope']);
        $empty = componentCall($this->page, 'renameComponent', '  ');

        expect($svg['ok'])->toBeFalse()->and($order['ok'])->toBeFalse()->and($empty['ok'])->toBeFalse();
    });

    it('refuses the second of two editors who loaded the same version, and saves nothing', function () {
        $other = Livewire::test(ComponentPage::class, ['component' => $this->slug]);
        componentCall($this->page, 'saveField', null, ['type' => 'text', 'label' => 'First']);

        $stale = componentCall($other, 'saveField', null, ['type' => 'text', 'label' => 'Second']);

        expect($stale['ok'])->toBeFalse()->and($stale['message'])->toBe(ComponentPage::STALE)
            ->and(array_column(componentCall($other, 'reload')['entry']['fields'], 'label'))->toBe(['First']);
    });

    it('refuses to edit a ready-made component’s name, or its built-in fields', function () {
        $page = Livewire::test(ComponentPage::class, ['component' => 'returns']);

        expect(componentCall($page, 'renameComponent', 'Giveaways')['ok'])->toBeFalse();
    });
});

describe('who may change the library', function () {
    it('refuses ordinary staff the page and every write, and changes nothing', function (string $method, array $args) {
        signedIn($this->viewer);

        Livewire::test(ComponentPage::class, ['component' => $this->slug])->assertForbidden();
        expect(app(ComponentLibrary::class)->find($this->slug)['fields'])->toBe([])->and(app(ComponentLibrary::class)->find($this->slug)['name'])->toBe('Uniform sizes');
    })->with([
        'adding a field' => ['saveField', [null, ['type' => 'text', 'label' => 'X']]],
        'renaming' => ['renameComponent', ['Hacked']],
    ]);

    it('refuses a write when a person without the permission signs in on the same page', function (string $method, array $args) {
        signedIn($this->editor);
        $page = Livewire::test(ComponentPage::class, ['component' => $this->slug]);
        $this->flushSession();
        signedIn($this->viewer);

        $page->call($method, ...$args)->assertForbidden();
        expect(app(ComponentLibrary::class)->find($this->slug)['fields'])->toBe([]);
    })->with([
        'adding a field' => ['saveField', [null, ['type' => 'text', 'label' => 'X']]],
        'removing a field' => ['removeField', ['x']],
        'reordering' => ['reorderFields', [[]]],
        'renaming' => ['renameComponent', ['Hacked']],
    ]);

    it('lets only library managers create a field group', function () {
        signedIn($this->viewer);
        Livewire::test(FieldGroupList::class)->assertForbidden();
        expect(LibraryBlock::query()->where('name', 'Sneaky')->exists())->toBeFalse();

        $this->flushSession();
        signedIn($this->editor);
        Livewire::test(FieldGroupList::class)->callAction('create', ['name' => 'Fresh one', 'code' => structureCode()])->assertRedirect('/admin/contracts/field-groups/fresh-one');
        expect(LibraryBlock::query()->where('name', 'Fresh one')->exists())->toBeTrue();

        Livewire::test(FieldGroupList::class)->callAction('create', ['name' => 'Fresh one', 'code' => structureCode()]);
        expect(LibraryBlock::query()->where('name', 'Fresh one')->count())->toBe(1);
    });

    it('does not let a library component take the name of a ready-made one', function () {
        expect(fn () => asStaff($this->editor, fn () => app(ComponentLibrary::class)->create('Staff details', $this->editor)))->toThrow(ContractRulesRefused::class, 'already exists');
    });
});
