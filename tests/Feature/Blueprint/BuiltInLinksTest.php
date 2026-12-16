<?php

use App\Auth\StaffRoles;
use App\ContractEngine\Components\ComponentCatalogue;
use App\ContractEngine\Components\ComponentLibrary;
use App\ContractEngine\Components\Relationships;
use App\Enums\ContractStatus;
use App\Models\Contract;
use App\Support\ContractContext;
use Filament\Facades\Filament;

beforeEach(function () {
    app(StaffRoles::class)->seedRoles();
    Filament::setCurrentPanel(Filament::getPanel('lunar'));
});

describe('the built-in links of the ready-made field groups', function () {
    it('only name components and built-in fields that exist, with a plain sentence', function () {
        $links = ComponentCatalogue::builtInLinks();
        expect($links)->not->toBeEmpty();

        foreach ($links as $link) {
            expect(ComponentCatalogue::engineFields($link['component']))->toHaveKey($link['field'])
                ->and(ComponentCatalogue::find($link['to']['component']))->not->toBeNull()
                ->and(ComponentCatalogue::engineFields($link['to']['component']))->toHaveKey($link['to']['field'])
                ->and($link['to']['component'])->not->toBe($link['component'])
                ->and(trim($link['how']))->not->toBe('');
        }
    });

    it('declares Allowance’s “different for each” as exactly the dimensions the engine supports', function () {
        $declared = collect(ComponentCatalogue::builtInLinks())
            ->where('component', 'allowance')->where('field', 'items_per_year')
            ->map(fn (array $link): string => $link['to']['component'].'.'.$link['to']['field'])->sort()->values()->all();
        $engine = collect(ComponentCatalogue::engineFields('allowance')['items_per_year']['varies_by'])->sort()->values()->all();

        expect($declared)->toBe($engine)->and(array_keys(ComponentCatalogue::ALLOWANCE_DIMENSIONS))->toBe(ComponentCatalogue::engineFields('allowance')['items_per_year']['varies_by']);
    });

    it('points every list a link takes from at a built-in field that is a list or an address of Sites', function () {
        foreach (ComponentCatalogue::builtInLinks() as $link) {
            if ($link['field'] === 'items_per_year') {
                expect(ComponentCatalogue::isList($link['to']['component'], $link['to']['field']))->toBeTrue();
            }
        }

        expect(ComponentCatalogue::linkSentences('delivery', 'deliver_to'))->toBe(['uses the address of the person’s branch or site, from Sites › Address']);
    });

    it('shows on the field group entry of a ready-made field group', function () {
        $entry = app(ComponentLibrary::class)->find('delivery');

        expect(collect($entry['fields'])->firstWhere('label', 'Deliver to')['links'])->toHaveCount(1);
    });

    it('lists as read-only “Built in” relationships for a contract that holds the card, and never as something to change', function () {
        $draft = Contract::factory()->create(['status' => ContractStatus::Draft]);
        $admin = staffWith(['ViewAny:Contract', 'Update:Contract', 'Manage:BlockLibrary']);
        app(ContractContext::class)->set($draft);
        addComponent('delivery', $admin);

        $rows = collect(asStaff($admin, fn () => app(Relationships::class)->all()))->firstWhere('slug', $draft->slug)['relationships'];
        $built = collect($rows)->where('builtIn', true)->all();

        expect($built)->toHaveCount(1)->and(array_values($built)[0]['this'])->toBe('Delivery › Deliver to')->and(array_values($built)[0]['that'])->toBe('Sites › Address');

        signedIn($admin);
        $this->get('/admin/contract-settings/relationships')->assertOk()->assertSee('Built in')->assertSee('Set by the system. It cannot be changed here.');
    });
});
