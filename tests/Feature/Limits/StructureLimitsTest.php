<?php

use App\Auth\ClientAccess;
use App\Auth\ClientAccessRefused;
use App\Auth\ClientInvitations;
use App\Auth\PeopleCsvImport;
use App\ContractEngine\AccountsRefused;
use App\ContractEngine\AccountTree;
use App\ContractEngine\Blocks\BlockRegistry;
use App\ContractEngine\ContractVersions;
use App\ContractEngine\StructureLimits;
use App\Enums\ContractPartName;
use App\Enums\ContractStatus;
use App\Models\Account;
use App\Models\Contract;
use App\Models\Membership;
use App\Support\ContractContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

const LIMIT_STAFF = ['ViewAny:Contract', 'Update:Contract', 'Publish:Contract', 'ViewAny:ContractVersion', 'Create:Membership', 'ViewAny:Membership', 'ViewAny:Account', 'Update:Account', 'Create:Account'];

beforeEach(function () {
    Notification::fake();
    fakeBreachCheck();
    $this->contract = Contract::factory()->create(['name' => 'Alpha', 'status' => ContractStatus::Draft]);
    app(ContractContext::class)->set($this->contract);
    $this->head = Account::factory()->create(['name' => 'Head office']);
    $this->east = Account::factory()->create(['name' => 'East', 'parent_id' => $this->head->id]);
    $this->west = Account::factory()->create(['name' => 'West', 'parent_id' => $this->head->id]);
    $this->role = limitRole();
    $this->staff = signedIn(staffWith(LIMIT_STAFF));
    $this->invites = app(ClientInvitations::class);
});

function invitePerson(string $email, ?Account $account = null): Membership
{
    return test()->invites->inviteNewByStaff(test()->contract, 'Pat', $email, ($account ?? test()->east)->id, test()->role->id, test()->staff, true);
}

describe('the block', function () {
    it('is a one-only block in People and accounts, with plain defaults', function () {
        $block = app(BlockRegistry::class)->find(ContractPartName::PeopleAccounts, 'structure_limits');
        $data = $block->validate(['levels' => '3', 'level_names' => ['', 'Area'], 'clients_add_branches' => '1', 'max_branches' => '', 'max_users' => '50', 'max_users_per_branch' => '']);

        expect($block->singleton())->toBeTrue()
            ->and($data)->toEqual(['levels' => 3, 'level_names' => ['Head office', 'Area', 'Branch'], 'clients_add_branches' => true, 'max_branches' => null, 'max_users' => 50, 'max_users_per_branch' => null]);
    });

    it('refuses bad numbers on save', function (array $bad) {
        $block = app(BlockRegistry::class)->find(ContractPartName::PeopleAccounts, 'structure_limits');

        expect(fn () => $block->validate(limitsBlock($bad)))->toThrow(ValidationException::class);
    })->with([
        'no levels' => [['levels' => 0]], 'six levels' => [['levels' => 6]], 'zero branches' => [['max_branches' => 0]],
        'zero users' => [['max_users' => 0]], 'negative per branch' => [['max_users_per_branch' => -1]],
        'per branch above the contract' => [['max_users' => 10, 'max_users_per_branch' => 11]],
        'long level name' => [['level_names' => [str_repeat('x', 31)]]],
    ]);

    it('is saved in the draft and carried by the published snapshot', function () {
        setLimits(['max_users' => 7, 'levels' => 3]);
        expect(app(StructureLimits::class)->settings()['max_users'])->toBe(7);

        setLimits(['max_users' => 9, 'levels' => 3, 'level_names' => ['A', 'B', 'C']], publish: true);
        $version = app(ContractVersions::class)->live();
        $blocks = $version->snapshot['parts']['people_accounts'];

        expect(collect($blocks)->firstWhere('type', 'structure_limits')['data']['max_users'])->toBe(9)
            ->and(app(StructureLimits::class)->settings())->toMatchArray(['max_users' => 9, 'levels' => 3, 'level_names' => ['A', 'B', 'C']]);
    });

    it('reads the live version once there is one, not a later draft', function () {
        setLimits(['max_users' => 9], publish: true);
        setLimits(['max_users' => 2]);

        expect(app(StructureLimits::class)->settings()['max_users'])->toBe(9);
    });

    it('means no user or branch limits, and the default 2 levels, when the contract has no such block', function () {
        saveBuilderPart('people_accounts', builderBlocks()['people_accounts'], builderStaff());
        $settings = app(StructureLimits::class)->settings();

        expect($settings['levels'])->toBe(2)->and($settings['max_users'])->toBeNull()->and($settings['max_branches'])->toBeNull();

        foreach (range(1, 6) as $i) {
            seat($this->east);
        }

        expect(invitePerson('free@example.test'))->toBeInstanceOf(Membership::class);
    });

    it('refuses a saving that would change the block without the update permission', function () {
        $viewer = staffWith(['ViewAny:Contract']);

        expect(fn () => saveBuilderPart('people_accounts', [['type' => 'structure_limits', 'data' => limitsBlock()]], $viewer))->toThrow(AuthorizationException::class);
        expect(saveBuilderPart('people_accounts', [['type' => 'structure_limits', 'data' => limitsBlock()]], builderStaff())->blocks)->toHaveCount(1);
    });
});

describe('account levels', function () {
    it('refuses a branch deeper than the last level and allows one at it', function () {
        setLimits(['levels' => 3]);
        $tree = app(AccountTree::class);

        $level3 = $tree->addBranch($this->east->id, 'Store 1', $this->staff);
        expect($level3->parent_id)->toBe($this->east->id)
            ->and(fn () => $tree->addBranch($level3->id, 'Too deep', $this->staff))->toThrow(AccountsRefused::class, 'allows 3 levels');
    });

    it('refuses a move that pushes a subtree past the last level', function () {
        setLimits(['levels' => 5]);
        $tree = app(AccountTree::class);
        $store = $tree->addBranch($this->east->id, 'Store', $this->staff);
        $tree->addBranch($store->id, 'Till', $this->staff);
        setLimits(['levels' => 3]);

        // West (level 2) under Store (level 3) would be level 4; East with its subtree (height 3) can't go under West.
        expect(fn () => $tree->move($this->west->id, $store->id, $this->staff))->toThrow(AccountsRefused::class)
            ->and(fn () => $tree->move($this->east->id, $this->west->id, $this->staff))->toThrow(AccountsRefused::class);
    });

    it('allows a move that keeps every account within the levels', function () {
        setLimits(['levels' => 3]);
        $tree = app(AccountTree::class);
        $store = $tree->addBranch($this->east->id, 'Store', $this->staff);

        expect($tree->move($store->id, $this->west->id, $this->staff)->parent_id)->toBe($this->west->id);
    });

    it('lowering the levels removes no account', function () {
        setLimits(['levels' => 5]);
        $tree = app(AccountTree::class);
        $store = $tree->addBranch($this->east->id, 'Store', $this->staff);
        setLimits(['levels' => 1]);

        expect(Account::query()->whereKey($store->id)->exists())->toBeTrue()
            ->and(fn () => $tree->addBranch($this->head->id, 'New', $this->staff))->toThrow(AccountsRefused::class);
    });
});

describe('branch count', function () {
    it('refuses the branch past the maximum and allows below it', function () {
        setLimits(['max_branches' => 3]); // East and West exist: 2 of 3
        $tree = app(AccountTree::class);

        $tree->addBranch($this->head->id, 'South', $this->staff);

        expect(fn () => $tree->addBranch($this->head->id, 'North', $this->staff))->toThrow(AccountsRefused::class, 'allows 3 branches. Ask Southern Uniforms to raise the limit.')
            ->and(Account::query()->count())->toBe(4); // head office + 3 branches
    });

    it('counts only this contract’s branches', function () {
        $other = Contract::factory()->create(['status' => ContractStatus::Draft]);
        inContract($other, function () {
            $head = Account::factory()->create(['name' => 'Head office']);
            Account::factory()->count(5)->create(['parent_id' => $head->id]);
        });
        setLimits(['max_branches' => 3]);

        expect(app(AccountTree::class)->addBranch($this->head->id, 'South', $this->staff)->name)->toBe('South');
    });
});

describe('user limits on every path that makes a person', function () {
    it('refuses an invite at the contract limit, allows one below it', function () {
        setLimits(['max_users' => 2]);
        seat($this->east);

        $second = invitePerson('two@example.test');
        expect($second)->toBeInstanceOf(Membership::class)
            ->and(fn () => invitePerson('three@example.test'))->toThrow(ClientAccessRefused::class, 'This contract allows 2 users. Ask Southern Uniforms to raise the limit.')
            ->and(DB::table('users')->where('email', 'three@example.test')->exists())->toBeFalse();
    });

    it('refuses the main admin at the limit', function () {
        setLimits(['max_users' => 1]);
        seat($this->east);

        expect(fn () => $this->invites->inviteMainAdmin($this->contract, 'Ada', 'ada@example.test', $this->head->id, $this->staff))->toThrow(ClientAccessRefused::class, 'allows 1 users');
    });

    it('refuses a client admin adding a person at the limit', function () {
        $world = clientWorld();
        setLimits(['max_users' => 5], publish: true); // five people already

        actAs($world['eastAdmin']);

        expect(fn () => app(ClientInvitations::class)->inviteNew('Pat', 'pat2@example.test', $world['east']->id, $world['userRole']->id, $world['eastAdmin']))->toThrow(ClientAccessRefused::class)
            ->and(Membership::query()->count())->toBe(5);
    });

    it('does not count recipients, people who left or deactivated people', function () {
        setLimits(['max_users' => 1]);
        seat($this->east, ['is_recipient' => true]);
        seat($this->east, ['left_on' => now()->subDay()->toDateString(), 'left_by_type' => 'staff', 'deactivated_at' => now()]);
        seat($this->east, ['deactivated_at' => now()]);

        expect(invitePerson('only@example.test'))->toBeInstanceOf(Membership::class)
            ->and(fn () => invitePerson('next@example.test'))->toThrow(ClientAccessRefused::class);
    });

    it('stops a partial CSV import at the limit with an error for each later row', function () {
        setLimits(['max_users' => 3]);
        seat($this->east);
        $csv = "name,email,account\nAnn,a@example.test,East\nBen,b@example.test,East\nCat,c@example.test,East\nDan,d@example.test,West\n";

        $report = app(PeopleCsvImport::class)->import($this->contract, $csv, false, $this->staff);

        expect($report['created'])->toBe(2)
            ->and($report['errors'])->toHaveCount(2)
            ->and($report['errors'][0])->toMatchArray(['row' => 4])
            ->and($report['errors'][0]['message'])->toContain('allows 3 users')
            ->and($report['errors'][1]['row'])->toBe(5)
            ->and(Membership::query()->count())->toBe(3);
    });

    it('enforces the per-branch limit on that account only', function () {
        setLimits(['max_users' => 10, 'max_users_per_branch' => 2]);
        seat($this->east);
        invitePerson('e2@example.test');

        expect(fn () => invitePerson('e3@example.test'))->toThrow(ClientAccessRefused::class, 'This account allows 2 users')
            ->and(invitePerson('w1@example.test', $this->west))->toBeInstanceOf(Membership::class);
    });

    it('lowering a limit keeps everyone and only refuses new people', function () {
        setLimits(['max_users' => 10]);
        foreach (range(1, 4) as $i) {
            seat($this->east);
        }
        setLimits(['max_users' => 2]);

        expect(Membership::query()->count())->toBe(4)
            ->and(fn () => invitePerson('late@example.test'))->toThrow(ClientAccessRefused::class)
            ->and(Membership::query()->whereNull('deactivated_at')->count())->toBe(4);
    });

    it('refuses reactivating a person into a full contract and moving one into a full branch', function () {
        $world = clientWorld();
        DB::table('contract_user')->where('id', $world['eastUser']->id)->update(['deactivated_at' => now()]);
        setLimits(['max_users' => 4, 'max_users_per_branch' => 2], publish: true); // four active people

        actAs($world['owner']);

        expect(fn () => app(ClientAccess::class)->setActive($world['eastUser'], true, $world['owner']))->toThrow(ClientAccessRefused::class);

        setLimits(['max_users' => 10, 'max_users_per_branch' => 1], publish: true); // East holds its admin already
        expect(fn () => app(ClientAccess::class)->moveAccount($world['westUser'], $world['east']->id, $world['owner']))->toThrow(ClientAccessRefused::class);
    });
});

describe('two clients', function () {
    it('never counts another contract’s people against this contract’s limit', function () {
        $other = Contract::factory()->create(['status' => ContractStatus::Draft]);
        inContract($other, function () {
            $head = Account::factory()->create(['name' => 'Head office']);
            foreach (range(1, 5) as $i) {
                seat($head);
            }
        });
        setLimits(['max_users' => 2]);

        expect(invitePerson('mine@example.test'))->toBeInstanceOf(Membership::class)
            ->and(app(StructureLimits::class)->usage()['users'])->toBe(1);
    });

    it('applies contract B’s own limit, not A’s', function () {
        setLimits(['max_users' => 1]);
        seat($this->east);
        $other = Contract::factory()->create(['status' => ContractStatus::Draft]);

        inContract($other, function () use ($other) {
            $head = Account::factory()->create(['name' => 'Head office']);
            $east = Account::factory()->create(['name' => 'East', 'parent_id' => $head->id]);
            seat($east);
            seat($east);

            expect(app(StructureLimits::class)->settings()['max_users'])->toBeNull()
                ->and(app(ClientInvitations::class)->inviteNewByStaff($other, 'Zed', 'zed@example.test', $east->id, limitRole()->id, signedIn(staffWith(LIMIT_STAFF)), false))->toBeInstanceOf(Membership::class);
        });
    });
});

describe('counting under the contract lock', function () {
    it('takes the contract row lock before it counts', function () {
        setLimits(['max_users' => 5]);
        $locked = false;
        DB::listen(function ($query) use (&$locked) {
            $locked = $locked || (str_contains(strtolower($query->sql), 'for no key update') && str_contains($query->sql, '"contracts"'));
        });
        DB::beginTransaction();
        app(StructureLimits::class)->assertCanAddUser($this->east->id);
        DB::rollBack();

        expect($locked)->toBeTrue();
    });

    it('lets two invitations in a row take only the last place', function () {
        setLimits(['max_users' => 2]);
        seat($this->east);

        $results = [];
        foreach (['a@example.test', 'b@example.test'] as $email) {
            try {
                invitePerson($email);
                $results[] = 'ok';
            } catch (ClientAccessRefused) {
                $results[] = 'refused';
            }
        }

        expect($results)->toBe(['ok', 'refused'])->and(Membership::query()->count())->toBe(2);
    });
});

it('counts a held invite before the first publish, so the next invite is refused', function () {
    setLimits(['max_users' => 1]); // draft only: no live version yet, so invitations are held

    expect(invitePerson('first@example.test'))->toBeInstanceOf(Membership::class)
        ->and(fn () => invitePerson('second@example.test'))->toThrow(ClientAccessRefused::class, 'allows 1 users');
});
