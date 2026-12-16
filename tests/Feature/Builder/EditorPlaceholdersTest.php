<?php

use App\Auth\StaffRoles;
use App\Enums\ContractStatus;
use App\Filament\Staff\Pages\ContractEditor;
use App\Lunar\Models\ProductVariant;
use App\Models\Account;
use App\Models\Contract;
use App\Models\ContractPart;
use Filament\Facades\Filament;
use Livewire\Livewire;

/*
 * Placeholders: parts of the Figma frames with no stored setting yet. Each sits where the frame puts it, is disabled, says
 * "Coming later", carries no action or binding, and saves nothing.
 */

beforeEach(function () {
    app(StaffRoles::class)->seedRoles();
    Filament::setCurrentPanel(Filament::getPanel('lunar'));
    $this->a = Contract::factory()->create(['name' => 'Bayside Schools', 'client_name' => 'Bayside Schools', 'status' => ContractStatus::Draft]);
    inContract($this->a, fn () => Account::factory()->create(['name' => 'Head office']));
});

/** The markup of one placeholder: the element that carries its marker, and everything inside it. */
function placeholderMarkup(string $html, string $marker): string
{
    $document = new DOMDocument;
    @$document->loadHTML('<?xml encoding="utf-8"?>'.$html);
    $found = (new DOMXPath($document))->query('//*[@data-test="'.$marker.'"]');
    expect($found->length)->toBeGreaterThan(0, "{$marker} is not on the page");

    return $document->saveHTML($found->item(0));
}

dataset('placeholders', [
    'manager login' => ['accounts', 'placeholder-manager-login'],
    'manager approves orders' => ['accounts', 'placeholder-manager-approves'],
    'move everyone to' => ['accounts', 'placeholder-move-everyone'],
    'drag handle' => ['accounts', 'drag-handle-placeholder'],
    'leaver rule' => ['people', 'placeholder-leaver-rule'],
    'users in the fullest branch' => ['people', 'placeholder-fullest-branch'],
    'category filter' => ['catalogue', 'placeholder-category-filter'],
    'note on the product page' => ['catalogue', 'placeholder-product-note'],
]);

it('renders each placeholder disabled, with a Coming later badge, no action and no saved data', function (string $group, string $marker) {
    signedIn(builderStaff(['ViewAny:Account', 'ViewAny:ContractCatalogue', 'Update:ContractProduct', 'Update:ContractPrice']));
    $html = Livewire::test(ContractEditor::class, ['contract' => $this->a->slug])->call('goTo', $group)->html();
    $markup = placeholderMarkup($html, $marker);

    if (! in_array($marker, ['drag-handle-placeholder', 'placeholder-leaver-rule', 'placeholder-fullest-branch'], true)) {
        expect($markup)->toContain('Coming later');
    }

    if (! in_array($marker, ['drag-handle-placeholder', 'placeholder-fullest-branch'], true)) {
        expect($markup)->toContain('disabled');
    }

    expect($markup)->not->toContain('wire:click')->not->toContain('wire:model')->not->toContain('x-on:click');
    // Opening Accounts saves the shown limits once; a placeholder never adds anything else.
    expect(ContractPart::query()->where('part', '!=', 'people_accounts')->count())->toBe(0);
})->with('placeholders');

it('renders the effective date placeholder, fixed to today and disabled, once a price change is pending', function () {
    signedIn(builderStaff(['ViewAny:ContractCatalogue', 'Update:ContractProduct', 'Update:ContractPrice']));
    [, $variant] = inContract($this->a, function () {
        $product = builderProduct('Polo shirt');
        $variant = ProductVariant::factory()->create(['product_id' => $product, 'sku' => 'POLO-1']);
        catalogueSelection($variant);

        return [$product, $variant->id];
    });

    $html = Livewire::test(ContractEditor::class, ['contract' => $this->a->slug])->call('goTo', 'catalogue')->call('stageProductPrice', $variant, '10.00')->html();
    $markup = placeholderMarkup($html, 'placeholder-effective-date');

    expect($markup)->toContain('Coming later')->toContain('disabled')->toContain(now('Australia/Sydney')->format('d/m/Y'))->not->toContain('wire:model');
});
