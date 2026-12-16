<?php

use App\Auth\StaffRoles;
use App\Enums\ContractStatus;
use App\Filament\Staff\Pages\ContractEditor;
use App\Models\Contract;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Livewire\Livewire;

/*
 * CB1 C7: the Branding tab. Live data: nothing is saved until Apply branding; Discard puts the saved branding back.
 */

beforeEach(function () {
    app(StaffRoles::class)->seedRoles();
    Filament::setCurrentPanel(Filament::getPanel('lunar'));
    $this->a = Contract::factory()->create(['name' => 'Bayside 2027', 'client_name' => 'Bayside Schools', 'status' => ContractStatus::Draft]);
    $this->by = signedIn(staffWith(['ViewAny:Contract', 'ViewAny:ContractBranding', 'Update:ContractBranding']));
});

function brandingTab(Contract $contract)
{
    return Livewire::withQueryParams(['group' => 'client', 'tab' => 'branding'])->test(ContractEditor::class, ['contract' => $contract->slug]);
}

it('shows the tab, the held note before the first publish and the before and after preview', function () {
    brandingTab($this->a)->assertSet('tab', 'branding')->assertSee('Held until first publish')->assertSeeHtml('data-test="preview-before"')->assertSeeHtml('data-test="preview-after"')->assertSee('Applies now');
});

it('hides the tab and refuses Apply for staff without branding permissions, and is read-only with view only', function () {
    signedIn(staffWith(['ViewAny:Contract']));
    brandingTab($this->a)->assertSet('tab', 'details')->assertDontSee('Branding')->call('applyBranding')->assertForbidden();

    signedIn(staffWith(['ViewAny:Contract', 'ViewAny:ContractBranding']));
    brandingTab($this->a)->assertSet('tab', 'branding')->assertDontSeeHtml('data-test="apply-branding"')->call('applyBranding')->assertForbidden();
    expect($this->a->fresh()->brand_primary)->toBeNull();
});

it('saves nothing until Apply, then writes and audits it, and Discard reverts', function () {
    $page = brandingTab($this->a)->set('data.brand.primary', '#1B3A6B')->set('data.brand.welcome_heading', 'Welcome, Bayside team');
    expect($this->a->fresh()->brand_primary)->toBeNull()->and($this->a->fresh()->brand_welcome_heading)->toBeNull();

    $page->call('discardBranding')->assertSet('data.brand.primary', null);

    $page->set('data.brand.primary', '#1B3A6B')->set('data.brand.welcome_heading', 'Welcome, Bayside team')->set('data.brand.welcome_message', 'Order your uniform here.')->call('applyBranding')->assertNotified('Branding applied');

    $fresh = $this->a->fresh();
    expect($fresh->brand_primary)->toBe('#1B3A6B')->and($fresh->brand_welcome_heading)->toBe('Welcome, Bayside team')->and($fresh->brand_welcome_message)->toBe('Order your uniform here.');
    expect(DB::table('audits')->where('auditable_type', $fresh->getMorphClass())->where('auditable_id', $fresh->id)->where('event', 'updated')->count())->toBeGreaterThanOrEqual(1);
});

it('refuses a colour that fails the contrast check and says so while editing', function () {
    $page = brandingTab($this->a)->set('data.brand.primary', '#FFFF00')->assertSee('Too low')->call('applyBranding');

    $page->assertSee('White text is hard to read');
    expect($this->a->fresh()->brand_primary)->toBeNull();
});

it('refuses an SVG logo: the upload is not held for Apply and nothing is saved', function () {
    $page = brandingTab($this->a)->set('logo', UploadedFile::fake()->createWithContent('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"></svg>'));

    expect($page->get('logo'))->toBeNull();

    $page->call('applyBranding');
    expect($this->a->fresh()->brand_logo_path)->toBeNull();
});

it('accepts a PNG logo only on Apply', function () {
    $page = brandingTab($this->a)->set('logo', UploadedFile::fake()->image('logo.png', 400, 200));
    expect($this->a->fresh()->brand_logo_path)->toBeNull();

    $page->call('applyBranding');
    expect($this->a->fresh()->brand_logo_path)->not->toBeNull();
});

it('escapes the welcome text', function () {
    brandingTab($this->a)->set('data.brand.welcome_heading', '<script>alert(1)</script>')->assertDontSeeHtml('<script>alert(1)</script>')->assertSee('&lt;script&gt;', false);
});

it('refuses an archived contract', function () {
    $page = brandingTab($this->a);
    $this->a->forceFill(['status' => ContractStatus::Archived])->save();

    $page->set('data.brand.primary', '#1B3A6B')->call('applyBranding')->assertSee('archived');
    expect($this->a->fresh()->brand_primary)->toBeNull();
});

it('never shows or saves another contract\'s branding', function () {
    $b = Contract::factory()->create(['name' => 'Harbour 2027', 'brand_primary' => '#123456', 'status' => ContractStatus::Draft]);
    $b->forceFill(['brand_primary' => '#123456'])->save();

    brandingTab($this->a)->assertSet('data.brand.primary', null)->set('data.brand.primary', '#1B3A6B')->call('applyBranding');
    expect($b->fresh()->brand_primary)->toBe('#123456');
});

it('enables Apply and updates the AFTER preview live when the heading or colour is typed', function () {
    $button = fn (string $html): string => preg_match('/<button[^>]*apply-branding[^>]*>/s', $html, $m) === 1 ? $m[0] : 'none';
    $page = brandingTab($this->a);
    expect($button($page->html()))->toContain('disabled="disabled"');

    $page->set('data.brand.welcome_heading', 'Hello team')->call('$refresh');
    expect($page->html())->toContain('Hello team')->and($button($page->html()))->not->toContain('disabled="disabled"')->not->toBe('none');

    $page->call('discardBranding')->call('$refresh');
    expect($button($page->html()))->toContain('disabled="disabled"');

    $page->set('data.brand.primary', '#112233')->call('$refresh')->assertSee('#112233');
});
