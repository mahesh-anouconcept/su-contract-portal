<?php

use App\Auth\StaffRoles;
use App\Enums\ContractStatus;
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
    $this->url = "/admin/contract-builder/{$this->a->slug}";
    app(ContractContext::class)->set($this->a);
});

describe('the contract area has one editor: every link goes to the Blueprint', function () {
    it('redirects an old numeric contract address to the Blueprint, for good', function () {
        signedIn(staffWith(['ViewAny:Contract']));

        $this->get("/admin/contracts/{$this->a->id}")->assertStatus(301)->assertRedirect($this->url);
        $this->get("/admin/contracts/{$this->a->id}?x=1")->assertStatus(301)->assertRedirect($this->url.'?x=1');
    });

    it('keeps the Blueprint out of the running-contract area: no hub tab, no Edit rules action, no rules link on the overview', function () {
        signedIn(staffWith(['ViewAny:Contract']));

        expect(array_keys(Livewire::test(ContractHub::class, ['contract' => $this->a->slug])->instance()->tabs()))->not->toContain('blueprint');
        Livewire::test(ContractHub::class, ['contract' => $this->a->slug])->assertActionDoesNotExist('editRules');
        $this->get("/admin/contracts/{$this->a->slug}")->assertOk()->assertDontSee($this->url, false);
    });

    it('has no Blueprint action on the version history', function () {
        signedIn(staffWith(['ViewAny:Contract', 'ViewAny:ContractVersion']));

        Livewire::test(ContractVersionHistory::class, ['contract' => $this->a->slug])->assertActionDoesNotExist('openBuilder');
    });

    it('points the guided set-up’s rules step at the Blueprint', function () {
        signedIn(staffWith(['ViewAny:Contract']));
        $this->b->forceFill(['status' => ContractStatus::Draft])->save();

        $this->get("/admin/contracts/{$this->b->slug}/setup?step=rules")->assertOk()->assertSee("/admin/contract-builder/{$this->b->slug}", false)->assertSee('Open the blueprint');
    });

    it('points a part’s fix link at the Blueprint with that part in focus, and gives no link to someone who cannot open it', function () {
        $fix = fn (): ?string => (function (string $part): ?string {
            $page = new ContractSetup;

            return (fn () => $this->partFixUrl($part))->call($page);
        })('delivery');

        signedIn(staffWith(['ViewAny:Contract']));
        expect($fix())->toBe(url("/admin/contract-builder/{$this->a->slug}?focus=delivery"));

        $this->flushSession();
        signedIn(staffWith(['Update:Contract']));
        expect($fix())->toBeNull();
    });

    it('opens the contract page for a part’s fix link (the page lists every component, so a focus changes nothing)', function () {
        signedIn(staffWith(['ViewAny:Contract']));

        $this->get($this->url.'?focus=delivery&tab=structure')->assertOk()->assertSee('Create new field group');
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

describe('"End on a later date" keeps working on the hub', function () {
    it('saves the end date to the contract rules for staff with End and See contracts, and for no one else', function () {
        $editor = staffWith(['ViewAny:Contract', 'End:Contract', 'Update:Contract']);
        signedIn($editor);
        completeContract($editor);

        Livewire::test(ContractHub::class, ['contract' => $this->a->slug])
            ->assertActionVisible('endContractLater')->callAction('endContractLater', ['ends_on' => '2027-06-30'])->assertHasNoActionErrors()->assertNotified('End date saved. It takes effect when you publish.');

        $dates = collect(ContractPart::query()->where('part', 'basic_info')->sole()->blocks)->firstWhere('type', 'contract_dates');
        expect($dates['data']['ends_on'])->toBe('2027-06-30');
    });

    it('is hidden without End, and without See contracts', function (array $permissions) {
        signedIn(staffWith($permissions));

        Livewire::test(ContractHub::class, ['contract' => $this->a->slug])->assertActionHidden('endContractLater');
    })->with([
        'no End permission' => [['ViewAny:Contract', 'Update:Contract']],
    ]);

    it('refuses to save the date without Update:Contract, and saves nothing', function () {
        completeContract(builderStaff());
        $before = collect(ContractPart::query()->where('part', 'basic_info')->sole()->blocks)->firstWhere('type', 'contract_dates')['data']['ends_on'] ?? null;
        signedIn(staffWith(['ViewAny:Contract', 'End:Contract']));

        Livewire::test(ContractHub::class, ['contract' => $this->a->slug])->callAction('endContractLater', ['ends_on' => '2027-06-30'])->assertNotified('Not changed');
        expect(collect(ContractPart::query()->where('part', 'basic_info')->sole()->blocks)->firstWhere('type', 'contract_dates')['data']['ends_on'] ?? null)->toBe($before);
    });

    it('is not reachable by staff who may not see contracts', function () {
        signedIn(staffWith(['End:Contract', 'Update:Contract']));

        $this->get("/admin/contracts/{$this->a->slug}")->assertForbidden();
    });
});
