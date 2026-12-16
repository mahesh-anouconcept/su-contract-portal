<?php

use App\Auth\StaffRoles;
use App\ContractEngine\AccountsRefused;
use App\ContractEngine\AccountTree;
use App\ContractEngine\StructureLimits;
use App\Enums\ContractStatus;
use App\Filament\Staff\Pages\ContractEditor;
use App\Models\Account;
use App\Models\Contract;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Livewire\Livewire;

/* Levels are a server rule: a move or an add that would make a level the contract does not allow is refused, in the service. */

beforeEach(function () {
    app(StaffRoles::class)->seedRoles();
    Filament::setCurrentPanel(Filament::getPanel('lunar'));
    $this->a = Contract::factory()->create(['name' => 'Alpha', 'status' => ContractStatus::Draft]);
    $this->b = Contract::factory()->create(['name' => 'Bravo', 'status' => ContractStatus::Draft]);
    $this->by = signedIn(builderStaff(['Create:Account', 'Update:Account', 'ViewAny:Account']));
    inContract($this->a, function () {
        setLimits(['levels' => 2]);
        $this->headA = Account::factory()->create(['name' => 'Head office']);
        $this->eastA = Account::factory()->create(['name' => 'East', 'parent_id' => $this->headA->id]);
        $this->westA = Account::factory()->create(['name' => 'West', 'parent_id' => $this->headA->id]);
    });
    inContract($this->b, function () {
        setLimits(['levels' => 5]);
        $this->headB = Account::factory()->create(['name' => 'Head office']);
        $this->eastB = Account::factory()->create(['name' => 'East', 'parent_id' => $this->headB->id]);
        $this->westB = Account::factory()->create(['name' => 'West', 'parent_id' => $this->headB->id]);
    });
});

it('refuses, in the service, a move or an add that makes a level the contract does not allow', function () {
    inContract($this->a, function () {
        $tree = app(AccountTree::class);
        expect(fn () => $tree->move($this->westA->id, $this->eastA->id, $this->by))->toThrow(AccountsRefused::class)
            ->and(fn () => $tree->addBranch($this->eastA->id, 'Store', $this->by))->toThrow(AccountsRefused::class)
            ->and($this->westA->fresh()->parent_id)->toBe($this->headA->id);
    });
});

it('lists only valid targets for a move, and refuses the move from the editor', function () {
    inContract($this->a, function () {
        expect(app(AccountTree::class)->moveTargets($this->westA->id))->not->toHaveKey($this->eastA->id)->and(app(AccountTree::class)->moveTargets($this->westA->id))->toHaveKey($this->headA->id);
    });

    Livewire::test(ContractEditor::class, ['contract' => $this->a->slug])->call('goTo', 'accounts')->call('moveAccountInline', $this->westA->id, $this->eastA->id)
        ->assertNotified(Notification::make()->danger()->title('Not changed')->body('This contract allows 2 levels of accounts, so nothing can go below level 2.'.StructureLimits::ASK));
    expect(Account::query()->withoutGlobalScopes()->find($this->westA->id)->parent_id)->toBe($this->headA->id);
});

it('lets a contract with more levels do the same move, and never reaches the other contract', function () {
    inContract($this->b, function () {
        app(AccountTree::class)->move($this->westB->id, $this->eastB->id, $this->by);
        expect($this->westB->fresh()->parent_id)->toBe($this->eastB->id);
    });

    inContract($this->a, function () {
        expect(fn () => app(AccountTree::class)->move($this->westA->id, $this->eastB->id, $this->by))->toThrow(Exception::class);
    });
});

it('lists only parents a new account may go under, and refuses an add past the last level from the editor', function () {
    inContract($this->a, function () {
        expect(app(AccountTree::class)->addTargets())->toHaveKey($this->headA->id)->not->toHaveKey($this->eastA->id);
    });

    Livewire::test(ContractEditor::class, ['contract' => $this->a->slug])->call('goTo', 'accounts')->set('newAccountName', 'Store')->set('newAccountParent', $this->eastA->id)->call('addAccountInline');
    expect(Account::query()->withoutGlobalScopes()->where('contract_id', $this->a->id)->where('name', 'Store')->exists())->toBeFalse();
});

it('shows the contract’s own level names in the tree, and the ceiling in Client roles', function () {
    $page = Livewire::test(ContractEditor::class, ['contract' => $this->a->slug])->call('goTo', 'accounts')
        ->set('data.structure_limits.level_names', ['Campus group', 'School'])->call('$refresh');

    $page->assertSee('Campus group')->assertSee('School')->assertDontSee('Branch ·');

});

it('shows the ceiling in Client roles and the limits in People at once', function () {
    $page = Livewire::test(ContractEditor::class, ['contract' => $this->a->slug])->call('goTo', 'accounts')->set('data.structure_limits.max_users', 7)->call('$refresh');
    $page->call('goTo', 'people')->assertSee('of 7');
});

it('enforces the default 2 levels on a live contract whose live version has no levels value, and its picker hides those targets', function () {
    $live = Contract::factory()->create(['name' => 'Live one', 'status' => ContractStatus::Draft]);
    inContract($live, function () {
        publishContractVersion(contractParts());
        $head = Account::query()->whereNull('parent_id')->first() ?? Account::factory()->create(['name' => 'Head office']);
        $this->liveEast = Account::factory()->create(['name' => 'East', 'parent_id' => $head->id]);
        $this->liveWest = Account::factory()->create(['name' => 'West', 'parent_id' => $head->id]);
        $this->liveHead = $head;

        $tree = app(AccountTree::class);
        expect(app(StructureLimits::class)->settings()['levels'])->toBe(2)
            ->and(fn () => $tree->move($this->liveWest->id, $this->liveEast->id, $this->by))->toThrow(AccountsRefused::class)
            ->and(fn () => $tree->addBranch($this->liveEast->id, 'Store', $this->by))->toThrow(AccountsRefused::class)
            ->and($tree->moveTargets($this->liveWest->id))->not->toHaveKey($this->liveEast->id)
            ->and($tree->addTargets())->not->toHaveKey($this->liveEast->id);
    });

    inContract($this->b, fn () => expect(app(StructureLimits::class)->settings()['levels'])->toBe(5));
});

it('keeps a tree that is already too deep, refuses anything deeper, and refuses lowering the levels below the tree', function () {
    inContract($this->b, function () {
        app(AccountTree::class)->move($this->westB->id, $this->eastB->id, $this->by);
    });

    $page = Livewire::test(ContractEditor::class, ['contract' => $this->b->slug])->call('goTo', 'accounts')->set('data.structure_limits.levels', 2)
        ->assertHasErrors(['data.structure_limits.levels'])->assertSee('already 3 levels deep');
    inContract($this->b, fn () => expect(app(StructureLimits::class)->settings()['levels'])->toBe(5)->and($this->westB->fresh()->parent_id)->toBe($this->eastB->id));

    $page->set('data.structure_limits.levels', 3)->assertHasNoErrors()->assertSet('status.structure_limits.state', 'saved');
});
