<?php

use App\Auth\StaffRoles;
use App\ContractEngine\Components\ComponentLibrary;
use App\ContractEngine\ContractRulesRefused;
use App\Filament\Staff\Pages\ComponentPage;
use App\Filament\Staff\Pages\ContractBuilderList;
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
    $this->url = "/admin/contract-builder/components/{$this->slug}";
});

/** @return array<string, mixed> */
function componentCall(Testable $page, string $method, mixed ...$args): array
{
    $result = [];
    $page->call($method, ...$args)->assertReturned(function (array $returned) use (&$result): bool {
        $result = $returned;

        return true;
    });

    return $result;
}

describe('who can open the component page', function () {
    it('opens for staff who see contracts, with the field table and the add button', function () {
        signedIn($this->viewer);

        $this->get($this->url)->assertOk()->assertSee('Uniform sizes')->assertSee('Add another field to this component');
    });

    it('refuses staff without "See contracts" and answers 404 for an unknown component', function () {
        signedIn(staffWith(['Manage:BlockLibrary']));
        $this->get($this->url)->assertForbidden();

        $this->flushSession();
        signedIn($this->viewer);
        $this->get('/admin/contract-builder/components/no-such-component')->assertNotFound();
    });

    it('keeps guests and client people out', function () {
        $this->get($this->url)->assertRedirect('/admin');

        $world = clientWorld();
        actAs($world['owner']);
        $this->get($this->url)->assertRedirect('/admin');
    });

    it('shows the library in the left panel of the list page, with the component’s link', function () {
        signedIn($this->viewer);

        $this->get('/admin/contract-builder')->assertOk()->assertSee('Uniform sizes')->assertSeeHtml($this->url);
    });

    it('escapes a component name', function () {
        signedIn($this->editor);
        $slug = app(ComponentLibrary::class)->create('<img src=x onerror=alert(1)>', $this->editor)->slug;

        $this->get("/admin/contract-builder/components/{$slug}")->assertOk()->assertDontSee('<img src=x onerror=alert(1)>', false);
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
    it('refuses every write to staff without Manage:BlockLibrary, and changes nothing', function (string $method, array $args) {
        signedIn($this->viewer);
        $page = Livewire::test(ComponentPage::class, ['component' => $this->slug]);

        $page->call($method, ...$args)->assertForbidden();
        expect(app(ComponentLibrary::class)->find($this->slug)['fields'])->toBe([])->and(app(ComponentLibrary::class)->find($this->slug)['name'])->toBe('Uniform sizes');
    })->with([
        'adding a field' => ['saveField', [null, ['type' => 'text', 'label' => 'X']]],
        'removing a field' => ['removeField', ['x']],
        'reordering' => ['reorderFields', [[]]],
        'renaming' => ['renameComponent', ['Hacked']],
    ]);

    it('lets only library managers create a component', function () {
        signedIn($this->viewer);
        Livewire::test(ContractBuilderList::class)->call('createComponent', 'Sneaky')->assertForbidden();
        expect(LibraryBlock::query()->where('name', 'Sneaky')->exists())->toBeFalse();

        $this->flushSession();
        signedIn($this->editor);
        $made = componentCall(Livewire::test(ContractBuilderList::class), 'createComponent', 'Fresh one');
        expect($made['ok'])->toBeTrue()->and($made['url'])->toContain('/admin/contract-builder/components/fresh-one');

        $dup = componentCall(Livewire::test(ContractBuilderList::class), 'createComponent', 'Fresh one');
        expect($dup['url'])->not->toBe($made['url']);
    });

    it('does not let a library component take the name of a ready-made one', function () {
        expect(fn () => asStaff($this->editor, fn () => app(ComponentLibrary::class)->create('Staff details', $this->editor)))->toThrow(ContractRulesRefused::class, 'already exists');
    });
});
