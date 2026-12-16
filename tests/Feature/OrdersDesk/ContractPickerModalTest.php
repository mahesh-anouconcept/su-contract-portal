<?php

use App\Allowances\StaffActor;
use App\Enums\ContractStatus;
use App\Filament\Staff\Pages\AllowanceSetup;
use App\Filament\Staff\Pages\PeopleAllowances;
use Livewire\Livewire;
use Livewire\Mechanisms\ComponentRegistry;

/*
 * Staff table pages that work in one contract and show no table until a contract is chosen must still render the "Choose
 * contract" modal: Filament leaves action modals to the table on table pages, so with no table
 * the button did nothing.
 */

beforeEach(function () {
    $this->w = deskWorlds();
    $this->a = $this->w['a']['contract'];
    usePanel('lunar');
    signedIn(limitedStaff(['Approve:Order', 'ViewAny:Invoice', StaffActor::ADJUST, StaffActor::SET_UP], [$this->a]));
});

dataset('pickerPages', [
    'allowance set-up' => [AllowanceSetup::class, '/admin/contracts/{slug}/allowances'],
    'allowance people' => [PeopleAllowances::class, '/admin/contracts/{slug}/allowances/people'],
]);

it('renders the action modal markup when no contract is chosen', function (string $page, string $url) {
    $html = Livewire::test($page)->html();

    expect($html)->toContain('wire:partial="action-modals"');
})->with('pickerPages');

it('mounts the choose-contract action and selects the contract on submit', function (string $page, string $url) {
    Livewire::test($page)
        ->assertSee('Choose a contract to start.')
        ->mountAction('chooseContract')
        ->assertActionMounted('chooseContract')
        ->setActionData(['contract' => $this->a->slug])
        ->callMountedAction()
        ->assertRedirect($page::getUrl(['contract' => $this->a->slug]));
})->with('pickerPages');

it('serves the page with the modal container inside the page component itself', function (string $page, string $url) {
    // An archived contract is refused by these pages, so the page opens in its no-contract state with the picker modal.
    $this->a->forceFill(['status' => ContractStatus::Archived])->save();
    $html = $this->get(str_replace('{slug}', $this->a->slug, $url))->assertOk()->getContent();
    $name = app(ComponentRegistry::class)->getName($page);

    $dom = new DOMDocument;
    @$dom->loadHTML($html, LIBXML_NOERROR);
    $xpath = new DOMXPath($dom);

    $root = null;
    foreach ($xpath->query("//*[@*[name()='wire:snapshot']]") as $node) {
        $snapshot = json_decode($node->getAttribute('wire:snapshot'), true);
        if (($snapshot['memo']['name'] ?? null) === $name) {
            $root = $node;
            break;
        }
    }

    expect($root)->not->toBeNull()
        ->and($xpath->query(".//*[@*[name()='wire:partial'][.='action-modals']]", $root)->length)->toBe(1);
})->with('pickerPages');
