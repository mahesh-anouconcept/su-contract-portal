<?php

use App\Auth\StaffRoles;
use App\ContractEngine\Components\BuiltInFields;
use App\ContractEngine\Components\ComponentCatalogue;
use App\ContractEngine\Components\ComponentLibrary;
use App\ContractEngine\Components\ContractBoards;
use App\ContractEngine\Components\FieldGroupControls;
use App\ContractEngine\ContractRulesRefused;
use App\Enums\ContractStatus;
use App\Filament\Staff\Pages\ComponentPage;
use App\Filament\Staff\Pages\ContractBlueprint;
use App\Models\Audit;
use App\Models\Contract;
use App\Models\LibraryBlock;
use App\Support\ContractContext;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Livewire\Livewire;

/*
 * The field group controls on the shared library (Field groups): Lock, Disable and Required on or off, with the same permission and
 * one-time code as a contract's, audited. A disabled library group is not offered to a contract, but a contract that has it keeps it.
 */

beforeEach(function () {
    config(['ops.add_required_groups_on_open' => false]);
    app(StaffRoles::class)->seedRoles();
    Filament::setCurrentPanel(Filament::getPanel('lunar'));
    $this->boss = staffWith(['ViewAny:Contract', 'Update:Contract', 'Manage:BlockLibrary', FieldGroupControls::PERMISSION]);
    $this->editor = staffWith(['ViewAny:Contract', 'Update:Contract', 'Manage:BlockLibrary']);
    $this->slug = asStaff($this->boss, fn () => app(ComponentLibrary::class)->create('Badges', $this->boss)->slug);
    $this->library = LibraryBlock::query()->where('slug', $this->slug)->sole();
});

function libraryPage(string $slug)
{
    return Livewire::test(ComponentPage::class, ['component' => $slug]);
}

it('locks, disables and enables a library field group with the permission and a one-time code, and audits each', function () {
    signedIn($this->boss);

    libraryPage($this->slug)->callAction('controlGroup', ['code' => totp($this->boss)], ['control' => 'lock', 'on' => true])->assertNotified('Saved');
    $this->travel(30)->seconds();
    libraryPage($this->slug)->callAction('controlGroup', ['code' => totp($this->boss)], ['control' => 'disable', 'on' => true])->assertNotified('Saved');

    $block = $this->library->fresh();
    expect($block->locked)->toBeTrue()->and($block->locked_by)->toBe($this->boss->id)->and($block->disabled)->toBeTrue()
        ->and(Audit::withoutGlobalScopes()->where('auditable_type', $block->getMorphClass())->where('auditable_id', $block->id)->where('event', 'updated')->count())->toBe(2);

    $this->travel(30)->seconds();
    libraryPage($this->slug)->callAction('controlGroup', ['code' => totp($this->boss)], ['control' => 'disable', 'on' => false])->assertNotified('Saved');
    expect($this->library->fresh()->disabled)->toBeFalse();
});

it('shows who made the group and when, and the controls, only to staff with the control permission', function () {
    signedIn($this->boss);
    $this->get("/admin/contracts/field-groups/{$this->slug}")->assertOk()->assertSee('Field group controls')->assertSee('Created')->assertSee('Lock')->assertSee('Disable');

    $this->flushSession();
    signedIn($this->editor);
    $this->get("/admin/contracts/field-groups/{$this->slug}")->assertOk()->assertDontSee('Field group controls');
    libraryPage($this->slug)->assertActionHidden('controlGroup');
    expect(fn () => app(FieldGroupControls::class)->setLibrary($this->editor, $this->slug, 'disable', true))->toThrow(AuthorizationException::class);
    expect($this->library->fresh()->disabled)->toBeFalse();
});

it('refuses a missing or wrong code and spends a code once', function () {
    signedIn($this->boss);
    $args = ['control' => 'disable', 'on' => true];

    libraryPage($this->slug)->callAction('controlGroup', ['code' => ''], $args)->assertHasActionErrors(['code' => 'required']);
    libraryPage($this->slug)->callAction('controlGroup', ['code' => '000000'], $args)->assertNotified('Code not accepted');
    expect($this->library->fresh()->disabled)->toBeFalse();

    expect(fn () => app(FieldGroupControls::class)->setLibrary($this->boss, $this->slug, 'disable', true))->toThrow(ContractRulesRefused::class);
    expect($this->library->fresh()->disabled)->toBeFalse();
});

it('lets only the person who locked a library group change or unlock it', function () {
    $other = staffWith(['ViewAny:Contract', 'Update:Contract', 'Manage:BlockLibrary', FieldGroupControls::PERMISSION]);
    $this->library->forceFill(['locked' => true, 'locked_by' => $this->boss->id])->save();

    expect(fn () => asStaff($other, fn () => app(ComponentLibrary::class)->rename($this->slug, 'Pins', $other)))->toThrow(ContractRulesRefused::class, 'locked')
        ->and(fn () => asStaff($other, fn () => app(ComponentLibrary::class)->saveField($this->slug, null, ['type' => 'text', 'label' => 'Size'], 1, $other)))->toThrow(ContractRulesRefused::class, 'locked');

    asStaff($this->boss, fn () => app(ComponentLibrary::class)->rename($this->slug, 'Pins', $this->boss));
    expect($this->library->fresh()->name)->toBe('Pins');
});

it('makes a ready-made library group optional where it has a safe default, and refuses it where it has none', function () {
    $ready = collect(ComponentCatalogue::all())->first(fn (array $c): bool => $c['required'] && $c['placeable'] && $c['defaults'] !== null);
    $key = array_search($ready, ComponentCatalogue::all(), true);
    $slug = str_replace('_', '-', $key);
    $none = collect(ComponentCatalogue::all())->first(fn (array $c): bool => $c['required'] && $c['placeable'] && $c['defaults'] === null);
    $noneSlug = str_replace('_', '-', array_search($none, ComponentCatalogue::all(), true));
    signedIn($this->boss);

    libraryPage($slug)->callAction('controlGroup', ['code' => totp($this->boss)], ['control' => 'required', 'on' => false])->assertNotified('Saved');
    expect(LibraryBlock::query()->where('component', $key)->sole()->optional)->toBeTrue()
        ->and(app(ContractContext::class)->run(Contract::factory()->create(), fn () => app(FieldGroupControls::class)->optionalComponents()))->toContain($key);

    $this->travel(30)->seconds();
    libraryPage($noneSlug)->callAction('controlGroup', ['code' => totp($this->boss)], ['control' => 'required', 'on' => false])->assertNotified('Not changed');
    expect(LibraryBlock::query()->where('component', array_search($none, ComponentCatalogue::all(), true))->where('optional', true)->exists())->toBeFalse();
});

describe('a disabled library group on a contract', function () {
    beforeEach(function () {
        $this->contract = Contract::factory()->create(['name' => 'Alpha', 'status' => ContractStatus::Draft]);
        $this->other = Contract::factory()->create(['name' => 'Bravo', 'status' => ContractStatus::Draft]);
        $this->ref = 'l:'.$this->slug;
        $offered = fn (Contract $contract): array => collect(app(ContractContext::class)->run($contract, fn () => app(ContractBoards::class)->board(false, app(ComponentLibrary::class)->all()))['library'])->firstWhere('ref', $this->ref);
        $this->offered = $offered;
    });

    it('is not offered under Create field group for any contract, and cannot be added', function () {
        expect(($this->offered)($this->contract)['disabled'])->toBeFalse();

        signedIn($this->boss);
        libraryPage($this->slug)->callAction('controlGroup', ['code' => totp($this->boss)], ['control' => 'disable', 'on' => true])->assertNotified('Saved');

        expect(($this->offered)($this->contract))->toMatchArray(['disabled' => true, 'hint' => 'Disabled'])
            ->and(($this->offered)($this->other)['disabled'])->toBeTrue();

        $page = Livewire::test(ContractBlueprint::class, ['contract' => $this->contract->slug]);
        $answer = $page->call('addComponent', $this->ref, structureCode())->effects['returns'][0] ?? [];
        expect($answer['ok'] ?? null)->toBeFalse()->and($answer['message'] ?? '')->toContain('disabled');
    });

    it('stays on a contract that already has it, shown as disabled', function () {
        signedIn($this->boss);
        $page = Livewire::test(ContractBlueprint::class, ['contract' => $this->contract->slug]);
        expect($page->call('addComponent', $this->ref, structureCode())->effects['returns'][0]['ok'] ?? null)->toBeTrue();

        $this->library->forceFill(['disabled' => true])->save();
        $page = Livewire::test(ContractBlueprint::class, ['contract' => $this->contract->slug]);
        $card = collect($page->instance()->board()['cards'])->firstWhere('name', 'Badges');

        expect($card['control']['libraryDisabled'])->toBeTrue()
            ->and(($this->offered)($this->contract)['used'])->toBeTrue();
        $this->get(ContractBlueprint::tabUrl($this->contract->slug, 'structure'))->assertOk()->assertSee('Disabled');
    });
});

it('gives a greyed Rename, Hide and Require on the Structure tab the reason from the rule that greys it', function () {
    $contract = Contract::factory()->create(['status' => ContractStatus::Draft]);
    app(ContractContext::class)->set($contract);
    $ready = addComponent('who_pays', $this->boss);
    signedIn($this->boss);

    $cards = Livewire::test(ContractBlueprint::class, ['contract' => $contract->slug])->instance()->board()['cards'];
    $card = collect($cards)->firstWhere('id', $ready['key']);
    $field = collect($card['fields'])->first(fn (array $f): bool => $f['engine'] && ! $f['optional']);

    expect($card['renamable'])->toBeTrue()
        ->and($field['requireWhy'])->toBe(BuiltInFields::ALWAYS_REQUIRED);
    $this->get(ContractBlueprint::tabUrl($contract->slug, 'structure'))->assertOk()->assertSee('can’t be changed');
});
