<?php

use App\Allowances\StaffActor;
use App\Filament\Staff\Pages\AllowanceRequestsPage;
use App\Filament\Staff\Pages\AllowanceSetup;
use App\Filament\Staff\Pages\InvoicesPage;
use App\Filament\Staff\Pages\OrderApprovalsPage;
use App\Filament\Staff\Pages\PeopleAllowances;
use Livewire\Livewire;
use Livewire\Mechanisms\ComponentRegistry;

/*
 * Staff table pages that show no table until a contract is chosen must still render the "Choose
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
    'approvals' => [OrderApprovalsPage::class, '/admin/order-approvals'],
    'invoices' => [InvoicesPage::class, '/admin/invoices'],
    'allowance set-up' => [AllowanceSetup::class, '/admin/allowances/setup'],
    'allowance people' => [PeopleAllowances::class, '/admin/allowances/people'],
    'allowance requests' => [AllowanceRequestsPage::class, '/admin/allowances/requests'],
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
        ->setActionData(['contract' => $this->a->id])
        ->callMountedAction()
        ->assertRedirect($page::getUrl(['contract' => $this->a->id]));
})->with('pickerPages');

it('serves the page with the modal container inside the page component itself', function (string $page, string $url) {
    $html = $this->get($url)->assertOk()->getContent();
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
