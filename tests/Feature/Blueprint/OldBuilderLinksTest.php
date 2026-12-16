<?php

use App\Auth\StaffRoles;
use App\ContractEngine\ContractParts;
use App\Enums\ContractPartName;
use App\Enums\ContractStatus;
use App\Filament\Staff\Pages\ContractBlueprint;
use App\Filament\Staff\Pages\ContractHub;
use App\Filament\Staff\Pages\ContractSetup;
use App\Filament\Staff\Pages\ContractVersionHistory;
use App\Models\Contract;
use App\Models\ContractPart;
use App\Support\ContractContext;
use Filament\Facades\Filament;
use Livewire\Livewire;

beforeEach(function () {
    app(StaffRoles::class)->seedRoles();
    Filament::setCurrentPanel(Filament::getPanel('lunar'));
    $this->a = Contract::factory()->create(['name' => 'Alpha', 'status' => ContractStatus::Live]);
    $this->b = Contract::factory()->create(['name' => 'Bravo', 'status' => ContractStatus::Draft]);
    $this->url = "/admin/contracts/{$this->a->slug}/blueprint";
    app(ContractContext::class)->set($this->a);
});

describe('the contract area has one editor: every link goes to the Blueprint', function () {
    it('redirects an old numeric contract address to the Blueprint, for good', function () {
        signedIn(staffWith(['ViewAny:Contract']));

        $this->get("/admin/contracts/{$this->a->id}")->assertStatus(301)->assertRedirect($this->url);
        $this->get("/admin/contracts/{$this->a->id}?x=1")->assertStatus(301)->assertRedirect($this->url.'?x=1');
    });

    it('points the hub’s Edit rules action at the Blueprint, for the people who can open it only', function () {
        signedIn(staffWith(['ViewAny:Contract']));

        Livewire::test(ContractHub::class, ['contract' => $this->a->slug])->assertActionVisible('editRules')->assertActionHasUrl('editRules', url($this->url));
    });

    it('points the hub overview’s rules link at the Blueprint', function () {
        signedIn(staffWith(['ViewAny:Contract']));

        $this->get("/admin/contracts/{$this->a->slug}")->assertOk()->assertSee($this->url, false)->assertDontSee("/{$this->a->slug}/rules", false);
    });

    it('points the version history’s header action at the Blueprint', function () {
        signedIn(staffWith(['ViewAny:Contract', 'ViewAny:ContractVersion']));

        Livewire::test(ContractVersionHistory::class, ['contract' => $this->a->slug])->assertActionVisible('openBuilder')->assertActionHasUrl('openBuilder', url($this->url));
    });

    it('points the guided set-up’s rules step at the Blueprint', function () {
        signedIn(staffWith(['ViewAny:Contract']));
        $this->b->forceFill(['status' => ContractStatus::Draft])->save();

        $this->get("/admin/contracts/{$this->b->slug}/setup?step=rules")->assertOk()->assertSee("/admin/contracts/{$this->b->slug}/blueprint", false)->assertSee('Open the blueprint');
    });

    it('points a part’s fix link at the Blueprint with that part in focus, and gives no link to someone who cannot open it', function () {
        $fix = fn (): ?string => (function (string $part): ?string {
            $page = new ContractSetup;

            return (fn () => $this->partFixUrl($part))->call($page);
        })('delivery');

        signedIn(staffWith(['ViewAny:Contract']));
        expect($fix())->toBe(url("/admin/contracts/{$this->a->slug}/blueprint?focus=delivery"));

        $this->flushSession();
        signedIn(staffWith(['Update:Contract']));
        expect($fix())->toBeNull();
    });

    it('opens the card of the part in focus', function () {
        signedIn(staffWith(['ViewAny:Contract']));

        $this->get($this->url.'?focus=delivery')->assertOk()->assertSee("'delivery', 'Someone else changed", false);
    });

    it('does not link to the old contract builder from any screen of the app', function () {
        $allowed = ['app/Filament/Staff/Pages/ContractBuilder.php', 'app/Features/contracts.php', 'app/Filament/Staff/Navigation/StaffNavigation.php'];
        $found = [];

        foreach (['app', 'resources'] as $folder) {
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path($folder), FilesystemIterator::SKIP_DOTS)) as $file) {
                $path = str_replace(base_path().'/', '', $file->getPathname());

                if ($file->isFile() && ! in_array($path, $allowed, true) && preg_match('/ContractBuilder::|pages\.contract-builder|contracts\/[^"\']*\/rules/', (string) file_get_contents($file->getPathname())) === 1) {
                    $found[] = $path;
                }
            }
        }

        expect($found)->toBe([]);
    });
});

describe('"End on a later date" works for the same people as before', function () {
    it('is allowed with the End permission and access to the Blueprint, and sends them to Contract basics', function () {
        signedIn(staffWith(['ViewAny:Contract', 'End:Contract']));

        expect(ContractBlueprint::canEditBasics())->toBeTrue();
        Livewire::test(ContractHub::class, ['contract' => $this->a->slug])
            ->assertActionVisible('endContractLater')->callAction('endContractLater')->assertRedirect(url($this->url.'?basics=dates'));
        expect(ContractPart::query()->count())->toBe(0);
    });

    it('is refused without the End permission, and without access to the Blueprint', function (array $permissions) {
        signedIn(staffWith($permissions));

        Livewire::test(ContractHub::class, ['contract' => $this->a->slug])->assertActionHidden('endContractLater');
    })->with([
        'no End permission' => [['ViewAny:Contract', 'Update:Contract']],
    ]);

    it('is not reachable by staff who may not see contracts: neither the hub nor the Blueprint opens', function () {
        signedIn(staffWith(['End:Contract', 'Update:Contract']));

        expect(ContractBlueprint::canEditBasics())->toBeFalse();
        $this->get("/admin/contracts/{$this->a->slug}")->assertForbidden();
        $this->get($this->url)->assertForbidden();
    });
});

describe('Contract basics and a card’s Settings: every setting the old builder edited stays editable', function () {
    beforeEach(function () {
        $this->editor = builderStaff();
        $this->viewer = staffWith(['ViewAny:Contract']);
    });

    it('saves the contract dates and the client name through the Blueprint, and refuses staff who cannot change contracts', function () {
        signedIn($this->editor);
        $page = Livewire::test(ContractBlueprint::class, ['contract' => $this->a->slug]);
        $page->mountAction('contractBasics')->fillForm(['client_details' => ['client_name' => 'Alpha Pty'], 'contract_dates' => ['ends_on' => '2027-06-30']])->callMountedAction()->assertHasNoFormErrors();

        $blocks = collect(ContractPart::query()->where('part', 'basic_info')->sole()->blocks);
        expect($blocks->firstWhere('type', 'contract_dates')['data']['ends_on'])->toBe('2027-06-30')
            ->and($blocks->firstWhere('type', 'client_details')['data']['client_name'])->toBe('Alpha Pty')
            ->and($blocks->pluck('type')->all())->not->toContain('access_ceiling')->not->toContain('help_contact')
            ->and($this->a->fresh()->client_name)->toBe('Alpha Pty');

        $this->flushSession();
        signedIn($this->viewer);
        Livewire::test(ContractBlueprint::class, ['contract' => $this->a->slug])->mountAction('contractBasics')->assertActionNotMounted();
    });

    it('opens Contract basics straight away for the End action’s link, for editors only', function () {
        signedIn($this->editor);
        $this->get($this->url.'?basics=dates')->assertOk()->assertSee(', true)"', false);

        $this->flushSession();
        signedIn($this->viewer);
        $this->get($this->url.'?basics=dates')->assertOk()->assertSee(', false)"', false);
    });

    it('changes the settings of a ready-made card (Returns) through the block’s own rules', function () {
        signedIn($this->editor);
        $page = Livewire::test(ContractBlueprint::class, ['contract' => $this->a->slug]);
        $page->call('addComponent', 'returns', 40, 40);
        $page->mountAction('cardSettings', ['component' => 'returns'])->fillForm(['returns' => ['return_days' => 14]])->callMountedAction()->assertHasNoFormErrors();

        expect(collect(ContractPart::query()->where('part', 'returns')->sole()->blocks)->firstWhere('type', 'returns')['data']['return_days'])->toBe(14);

        $page->mountAction('cardSettings', ['component' => 'returns'])->fillForm(['returns' => ['return_days' => 9999]])->callMountedAction();
        expect(collect(ContractPart::query()->where('part', 'returns')->sole()->blocks)->firstWhere('type', 'returns')['data']['return_days'])->toBe(14);
    });

    it('refuses a card’s Settings for staff who cannot change contracts', function () {
        signedIn($this->editor);
        Livewire::test(ContractBlueprint::class, ['contract' => $this->a->slug])->call('addComponent', 'returns', 40, 40);

        $this->flushSession();
        signedIn($this->viewer);
        Livewire::test(ContractBlueprint::class, ['contract' => $this->a->slug])->mountAction('cardSettings', ['component' => 'returns'])->assertActionNotMounted();
    });

    it('lists what the contract still needs in the “Before it can go live” panel', function () {
        signedIn($this->viewer);

        Livewire::test(ContractBlueprint::class, ['contract' => $this->a->slug])->mountAction('liveCheck')->assertMountedActionModalSee('Before it can go live')->assertMountedActionModalSee('Basic info');
    });

    it('keeps the stale-token rule: Settings saved from an old screen are refused', function () {
        signedIn($this->editor);
        $page = Livewire::test(ContractBlueprint::class, ['contract' => $this->a->slug]);
        saveBuilderPart('basic_info', [['type' => 'client_details', 'data' => ['client_name' => 'Changed elsewhere']]], $this->editor);
        $page->mountAction('contractBasics')->fillForm(['contract_dates' => ['ends_on' => '2027-06-30']])->callMountedAction();

        expect(collect(ContractPart::query()->where('part', 'basic_info')->sole()->blocks)->pluck('type')->all())->toBe(['client_details'])
            ->and(app(ContractParts::class)->token(ContractPartName::BasicInfo))->not->toBe('');
    });
});
