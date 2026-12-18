<?php

use App\ContractEngine\Components\ComponentCatalogue;
use App\ContractEngine\Components\GoLiveChecklist;
use App\ContractEngine\Components\RequiredFieldGroups;
use App\ContractEngine\ContractPublisher;
use App\Enums\ContractStatus;
use App\Filament\Staff\Pages\ContractBlueprint;
use App\Models\Contract;
use App\Support\ContractContext;
use Livewire\Livewire;
use OwenIt\Auditing\Models\Audit;

describe('required field groups', function () {
    it('are exactly the ones the owner named', function () {
        $labels = array_map(fn (string $key): string => ComponentCatalogue::find($key)['label'], RequiredFieldGroups::keys());

        // People and places (with its Sites) is a built-in section since piece 2 (plan 1b, owner OK 17/12/2026).
        expect($labels)->toEqualCanonicalizing(['Client details', 'Contract period', 'Main admin', 'People and places', 'Sites', 'Who pays', 'Delivery', 'Returns', 'Invoices', 'Approval', 'Who can order', 'Staff details']);
    });

    it('start every new Custom contract', function () {
        signedIn(staffWith(['ViewAny:Contract', 'Create:Contract', 'Update:Contract']));

        newStartedContract('Starter Co');
        $contract = Contract::query()->where('name', 'Starter Co')->firstOrFail();
        $page = Livewire::test(ContractBlueprint::class, ['contract' => $contract->slug]);
        $names = collect($page->instance()->board()['cards'])->pluck('name')->all();

        expect($names)->toContain('Who pays', 'Delivery', 'Returns', 'Approval', 'Who can order')->toContain('Client details', 'Contract period', 'Main admin', 'Invoices');
    });

    it('cannot be removed, in the page or on the server', function () {
        $admin = staffWith(['ViewAny:Contract', 'Create:Contract', 'Update:Contract']);
        signedIn($admin);
        newStartedContract('Keep Co');
        $contract = Contract::query()->where('name', 'Keep Co')->firstOrFail();
        $page = Livewire::test(ContractBlueprint::class, ['contract' => $contract->slug]);
        $card = collect($page->instance()->board()['cards'])->firstWhere('name', 'Delivery');

        expect($card['locked'])->toBeTrue();
        $result = $page->instance()->removeCard($card['id']);

        expect($result['ok'])->toBeFalse()->and($result['message'])->toContain('can’t be removed');
    });

    it('are never offered by Add a field group', function () {
        signedIn(staffWith(['ViewAny:Contract', 'Create:Contract', 'Update:Contract']));
        newStartedContract('Offer Co');
        $contract = Contract::query()->where('name', 'Offer Co')->firstOrFail();
        $library = Livewire::test(ContractBlueprint::class, ['contract' => $contract->slug])->instance()->board()['library'];
        $offered = collect($library)->where('used', false)->where('required', false)->pluck('name')->all();

        expect($offered)->not->toContain('Delivery', 'Returns', 'Client details')->and(collect($library)->firstWhere('name', 'Delivery')['required'])->toBeTrue();
    });

    it('are added to a contract that lacks them, once, and a second run changes nothing', function () {
        $admin = staffWith(['ViewAny:Contract', 'Update:Contract']);
        signedIn($admin);
        $draft = Contract::factory()->create(['status' => ContractStatus::Draft]);
        $run = fn (): array => app(ContractContext::class)->run($draft, fn () => app(RequiredFieldGroups::class)->ensure($admin));

        $first = $run();
        expect($first)->not->toBeEmpty();
        expect($run())->toBe([]);
    });

    it('are added to an older contract whose engine blocks have no cards yet (cards derived in other parts), audited, and a second run adds nothing', function () {
        $admin = builderStaff();
        signedIn($admin);
        $draft = Contract::factory()->create(['status' => ContractStatus::Draft]);

        app(ContractContext::class)->run($draft, function () use ($admin, &$first, &$second, &$audits) {
            completeContract($admin);
            $before = Audit::query()->count();
            $first = app(RequiredFieldGroups::class)->ensure($admin);
            $audits = Audit::query()->count() - $before;
            $second = app(RequiredFieldGroups::class)->ensure($admin);
        });

        expect($first)->not->toBeEmpty()->and($audits)->toBeGreaterThan(0)->and($second)->toBe([]);
    });

    it('show as structure on a new contract, and Go live lists the values they still lack', function () {
        signedIn(staffWith(['ViewAny:Contract', 'Create:Contract', 'Update:Contract', 'Publish:Contract']));
        newStartedContract('Gap Co');
        $contract = Contract::query()->where('name', 'Gap Co')->firstOrFail();
        $page = Livewire::test(ContractBlueprint::class, ['contract' => $contract->slug]);

        expect(collect($page->instance()->board()['cards'])->pluck('name')->all())->toContain('Client details', 'Contract period', 'Main admin', 'Invoices');

        $page->call('goLive')->assertSet('requiredOpen', true)->assertSee('Client details');
    });

    it('say what is missing in field group words, with no engine words, for every reason the publisher gives', function () {
        $admin = staffWith(['ViewAny:Contract', 'Create:Contract', 'Update:Contract', 'Publish:Contract']);
        signedIn($admin);
        newStartedContract('Words Co');
        $contract = Contract::query()->where('name', 'Words Co')->firstOrFail();

        $items = inContract($contract, fn () => app(GoLiveChecklist::class)->items());
        $publisher = inContract($contract, fn () => [...array_keys(app(ContractPublisher::class)->missing()), ...app(ContractPublisher::class)->blockers()]);
        $text = collect($items)->map(fn ($item) => $item['group'].': '.$item['text'])->implode("\n");

        expect($publisher)->not->toBeEmpty()->and($items)->not->toBeEmpty()
            ->and($text)->toContain('Client details: enter the client name')->toContain('Products: add at least one product')->toContain('Main admin: choose who it is')->toContain('Invoices: choose how often, and who gets them')
            ->and(strtolower($text))->not->toContain('block')->not->toContain('ceiling')->not->toContain('people and accounts')
            ->and(collect($items)->firstWhere('group', 'Client details')['where'])->toBe('details')
            ->and(collect($items)->firstWhere('group', 'Products')['where'])->toBe('catalogue');
    });

    it('says "add this field group" only when the field group is truly absent', function () {
        $admin = staffWith(['ViewAny:Contract', 'Update:Contract']);
        signedIn($admin);
        $draft = Contract::factory()->create(['status' => ContractStatus::Draft]);

        $items = inContract($draft, fn () => app(GoLiveChecklist::class)->items());
        expect(collect($items)->where('where', 'structure')->isNotEmpty())->toBeTrue();

        inContract($draft, fn () => app(RequiredFieldGroups::class)->ensure($admin));
        $after = inContract($draft, fn () => app(GoLiveChecklist::class)->items());

        expect(collect($after)->where('where', 'structure'))->toBeEmpty()
            ->and(inContract($draft, fn () => app(GoLiveChecklist::class)->structureComplete()))->toBeTrue();
    });
});

describe('go live reasons', function () {
    it('write a field group once, with its reasons in one line', function () {
        $lines = GoLiveChecklist::grouped([
            ['group' => 'Main admin', 'text' => 'choose who it is', 'where' => 'people'],
            ['group' => 'Products', 'text' => 'add at least one product', 'where' => 'catalogue'],
            ['group' => 'Main admin', 'text' => 'choose what they can do', 'where' => 'details'],
        ]);

        expect(array_column($lines, 'text'))->toBe(['choose who it is and what they can do', 'add at least one product'])
            ->and(array_column($lines, 'group'))->toBe(['Main admin', 'Products']);
    });
});
