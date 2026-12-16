<?php

use App\Auth\StaffRoles;
use App\ContractEngine\Blocks\BlockRegistry;
use App\ContractEngine\ContractRulesRefused;
use App\Enums\ContractPartName;
use App\Enums\ContractStatus;
use App\Filament\Staff\Pages\ContractBuilder;
use App\Filament\Staff\Pages\ContractList;
use App\Filament\Staff\Pages\ContractVersionHistory;
use App\Models\Account;
use App\Models\Audit;
use App\Models\ClientRole;
use App\Models\Contract;
use App\Models\ContractPart;
use App\Models\ContractVersion;
use App\Support\ContractContext;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function () {
    app(StaffRoles::class)->seedRoles();
    Filament::setCurrentPanel(Filament::getPanel('lunar'));
    $this->a = Contract::factory()->create(['name' => 'Alpha', 'status' => ContractStatus::Draft]);
    $this->b = Contract::factory()->create(['name' => 'Bravo', 'status' => ContractStatus::Draft]);
});

function builderScreenPage(Contract $contract): Testable
{
    return Livewire::test(ContractBuilder::class, ['contract' => $contract->slug]);
}

it('renders every part tab for staff who can see contracts', function () {
    signedIn(staffWith(['ViewAny:Contract']));

    $page = builderScreenPage($this->a);

    foreach (ContractPartName::cases() as $part) {
        $page->assertSee($part->label());
    }

    $page->assertSee('Alpha')->assertSee('A contract can’t go live without a returns rule.');
});

/** The builder form's state for one part: blocks in order, a saved one carrying its key. */
function formBlocks(array $blocks): array
{
    return array_map(fn (array $block): array => ['type' => $block['type'], 'data' => isset($block['key']) ? [...$block['data'], 'block_key' => $block['key']] : $block['data']], $blocks);
}

describe('who can open the pages', function () {
    it('opens the contracts list and the builder only with "See contracts"', function (string $path) {
        signedIn(staffWith(['ViewAny:Contract']));
        $this->get(str_replace('{id}', $this->a->slug, $path))->assertOk();

        $this->flushSession();
        signedIn(staffWith(['ViewAny:Staff', 'ViewAny:ContractVersion', 'Update:Contract', 'Publish:Contract']));
        $this->get(str_replace('{id}', $this->a->slug, $path))->assertForbidden();

        $this->flushSession();
        signedIn(staffMember());
        $this->get(str_replace('{id}', $this->a->slug, $path))->assertForbidden();
    })->with(['list' => '/admin/contracts', 'hub' => '/admin/contracts/{id}']);

    it('closes the old builder address for everyone: it answers 404, the Blueprint is the one editor', function () {
        signedIn(staffWith(['ViewAny:Contract', 'Update:Contract', 'Publish:Contract']));
        $this->get("/admin/contracts/{$this->a->slug}/rules")->assertNotFound();
    });

    it('sends guests to sign in and staff without MFA to set it up', function (string $path) {
        $this->get($path)->assertRedirect('/admin');

        signedIn(staffMember(mfa: false, roles: ['super_admin']));
        $this->get($path)->assertRedirect('/admin/multi-factor-authentication/set-up');
    })->with(['/admin/contracts', '/admin/contracts/1']);

    it('answers 404 for a contract that does not exist', function (string $id) {
        signedIn(staffWith(['ViewAny:Contract']));
        $this->get("/admin/contracts/{$id}")->assertNotFound();
    })->with(['999999', 'abc', '0']);

    it('keeps client people out: the builder is on the staff panel only', function () {
        $world = clientWorld();
        actAs($world['owner']);

        $this->get("/admin/contracts/{$world['contract']->slug}/rules")->assertRedirect('/admin');
    });
});

describe('the contracts list', function () {
    it('shows name, template, status and last day of ordering, with an empty state when there are none', function () {
        signedIn(staffWith(['ViewAny:Contract']));

        Livewire::test(ContractList::class)->searchTable('no such contract at all')->assertSee('No contracts yet')->assertSee('Start the first one');

        $live = Contract::factory()->create(['name' => 'Harbour', 'status' => ContractStatus::Live]);
        DB::table('contracts')->where('id', $live->id)->update(['client_name' => 'Harbour Hotels Pty Ltd']);
        inContract($live, fn () => publishContractVersion([...orderRuleParts(), 'basic_info' => [['type' => 'client_details', 'data' => ['client_name' => 'Harbour Hotels Pty Ltd']], ['type' => 'contract_dates', 'data' => ['ends_on' => '2028-06-30']]]]));

        Livewire::test(ContractList::class)->assertSee('Harbour')->assertSee('Live')->assertSee('30/06/2028')->assertSee('Custom')->assertCanSeeTableRecords([$live]);
    });

    it('searches by name, and filters by status', function () {
        signedIn(staffWith(['ViewAny:Contract']));
        $live = Contract::factory()->create(['name' => 'Zq-Zeta', 'status' => ContractStatus::Live]);
        DB::table('contracts')->where('id', $live->id)->update(['client_name' => 'Zq-Zebra Foods']);

        Livewire::test(ContractList::class)
            ->searchTable('zq-zeta')->assertCanSeeTableRecords([$live])->assertCanNotSeeTableRecords([$this->a, $this->b])
            ->searchTable('')->filterTable('status', 'live')->assertCanSeeTableRecords([$live])->assertCanNotSeeTableRecords([$this->a, $this->b]);
    });

    it('pages through many contracts', function () {
        signedIn(staffWith(['ViewAny:Contract']));
        Contract::factory()->count(30)->create();

        $page = Livewire::test(ContractList::class)->set('tableRecordsPerPage', 10);

        expect($page->instance()->getTableRecords())->toHaveCount(10)->and($page->instance()->getTableRecords()->total())->toBe(32);
    });

    it('runs the same queries however many contracts there are', function () {
        signedIn(staffWith(['ViewAny:Contract']));
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            Livewire::test(ContractList::class)->assertSuccessful();

            return count(DB::getQueryLog());
        };

        $count();
        $few = $count();
        Contract::factory()->count(20)->create();

        expect($count())->toBe($few);
    });

    it('creates a draft contract only for staff who may', function () {
        signedIn(staffWith(['ViewAny:Contract', 'Create:Contract']));

        Livewire::test(ContractList::class)
            ->callAction('create', ['name' => "  Fresh\x00 contract "])
            ->assertHasNoActionErrors()
            ->assertRedirect();

        $fresh = Contract::query()->where('name', 'Fresh contract')->sole();
        expect($fresh->status)->toBe(ContractStatus::Draft)
            ->and(DB::table('audits')->where('auditable_type', $fresh->getMorphClass())->where('auditable_id', $fresh->id)->where('event', 'created')->exists())->toBeTrue();

        $this->flushSession();
        signedIn(staffWith(['ViewAny:Contract']));
        assertHeaderActionRefused(ContractList::class, 'create', ['name' => 'Sneaky']);
        expect(Contract::query()->where('name', 'Sneaky')->exists())->toBeFalse();
    });

    it('needs a name', function () {
        signedIn(staffWith(['ViewAny:Contract', 'Create:Contract']));

        Livewire::test(ContractList::class)->callAction('create', ['name' => ''])->assertHasActionErrors(['name' => 'required']);
    });
});

describe('saving a tab', function () {
    it('saves blocks from the form, with new keys, and refills the form from the saved part', function () {
        signedIn(builderStaff());

        $page = builderScreenPage($this->a)
            ->set('data.returns', formBlocks([['type' => 'returns', 'data' => ['return_days' => 21, 'reasons' => ['Faulty', 'Wrong size']]]]))
            ->call('savePart', 'returns')
            ->assertNotified('Returns saved');

        $saved = inContract($this->a, fn () => ContractPart::query()->where('part', 'returns')->sole());
        expect($saved->blocks[0]['data'])->toEqual(['return_days' => 21, 'reasons' => ['Faulty', 'Wrong size']])
            ->and($saved->blocks[0]['key'])->toHaveLength(26)
            ->and(array_column(array_column($page->get('data.returns'), 'data'), 'block_key'))->toBe([$saved->blocks[0]['key']]);
    });

    it('converts dollars to integer cents and repeater rows to lists', function () {
        signedIn(builderStaff());
        $page = builderScreenPage($this->a)
            ->set('data.delivery', formBlocks([
                ['type' => 'delivery', 'data' => ['destinations' => ['branch'], 'default_destination' => 'branch']],
                ['type' => 'freight', 'data' => ['mode' => 'employer', 'charge_basis' => 'weight_band', 'weight_bands' => ['row-b' => ['up_to_grams' => 5000, 'price_cents' => '15.50'], 'row-a' => ['up_to_grams' => 500, 'price_cents' => '8']], 'free_over_cents' => '200']],
            ]))
            ->call('savePart', 'delivery')
            ->assertNotified('Delivery saved');

        $freight = inContract($this->a, fn () => ContractPart::query()->where('part', 'delivery')->sole()->blocks[1]['data']);
        expect($freight['weight_bands'])->toEqual([['up_to_grams' => 500, 'price_cents' => 800], ['up_to_grams' => 5000, 'price_cents' => 1550]])
            ->and($freight['free_over_cents'])->toBe(20000);
    });

    it('refuses a save when someone else changed the tab after this screen loaded it', function () {
        $by = builderStaff();
        signedIn($by);
        $page = builderScreenPage($this->a);

        app(ContractContext::class)->set($this->a);
        saveBuilderPart('returns', [['type' => 'returns', 'data' => ['return_days' => 10, 'reasons' => ['Faulty']]]], $by);

        $page->set('data.returns', formBlocks([['type' => 'returns', 'data' => ['return_days' => 21, 'reasons' => ['Late']]]]))
            ->call('savePart', 'returns')
            ->assertNotified('Not changed');

        expect(inContract($this->a, fn () => ContractPart::query()->where('part', 'returns')->sole()->blocks[0]['data']['return_days']))->toBe(10);
    });

    it('tells the person why a save was refused and saves nothing', function () {
        signedIn(builderStaff());

        builderScreenPage($this->a)
            ->set('data.returns', formBlocks([['type' => 'returns', 'data' => ['return_days' => 9999, 'reasons' => ['Faulty']]]]))
            ->call('savePart', 'returns');

        expect(inContract($this->a, fn () => ContractPart::query()->count()))->toBe(0);
    });

    it('refuses a part name it does not know', function () {
        signedIn(builderStaff());

        builderScreenPage($this->a)->call('savePart', 'secrets')->assertNotFound();
    });

    it('refuses a view-only person, on the page and by a crafted call', function () {
        signedIn(staffWith(['ViewAny:Contract']));

        builderScreenPage($this->a)
            ->assertDontSee('Save Returns')
            ->set('data.returns', formBlocks([['type' => 'returns', 'data' => ['return_days' => 21, 'reasons' => ['Faulty']]]]))
            ->call('savePart', 'returns')
            ->assertForbidden();

        expect(inContract($this->a, fn () => ContractPart::query()->count()))->toBe(0);
    });

    it('audits a reorder through the page with the blocks before and after, keeping each block’s key', function () {
        signedIn(builderStaff());
        $page = builderScreenPage($this->a)
            ->set('data.ordering', formBlocks([
                ['type' => 'who_can_order', 'data' => ['who_orders' => 'both', 'order_edit_hours' => 24]],
                ['type' => 'approval', 'data' => ['mode' => 'su', 'expiry_days' => 14]],
            ]))
            ->call('savePart', 'ordering');

        $keys = inContract($this->a, fn () => array_column(ContractPart::query()->where('part', 'ordering')->sole()->blocks, 'key'));
        $page->set('data.ordering', array_reverse($page->get('data.ordering')))->call('savePart', 'ordering');

        $update = Audit::query()->where('auditable_type', (new ContractPart)->getMorphClass())->where('event', 'updated')->sole();
        expect(array_column(json_decode($update->old_values['blocks'], true), 'type'))->toBe(['who_can_order', 'approval'])
            ->and(array_column(json_decode($update->new_values['blocks'], true), 'type'))->toBe(['approval', 'who_can_order'])
            ->and(inContract($this->a, fn () => array_column(ContractPart::query()->where('part', 'ordering')->sole()->blocks, 'key')))->toBe(array_reverse($keys));
    });
});

describe('two contracts', function () {
    it('cannot switch contract by changing the page state', function () {
        signedIn(builderStaff());

        builderScreenPage($this->a)->set('contractId', $this->b->id);
    })->throws(CannotUpdateLockedPropertyException::class);

    it('refuses another contract’s block key in the payload, and changes neither contract', function () {
        $by = builderStaff();
        signedIn($by);
        inContract($this->b, fn () => saveBuilderPart('returns', [['type' => 'returns', 'data' => ['return_days' => 7, 'reasons' => ['Faulty']]]], $by));
        $bKey = inContract($this->b, fn () => ContractPart::query()->sole()->blocks[0]['key']);

        builderScreenPage($this->a)
            ->set('data.returns', formBlocks([['key' => $bKey, 'type' => 'returns', 'data' => ['return_days' => 60, 'reasons' => ['Faulty']]]]))
            ->call('savePart', 'returns')
            ->assertNotified('Not changed');

        expect(inContract($this->a, fn () => ContractPart::query()->count()))->toBe(0)
            ->and(inContract($this->b, fn () => ContractPart::query()->sole()->blocks[0]['data']['return_days']))->toBe(7);
    });

    it('does not show another contract’s blocks, and shows nothing without a stored part', function () {
        $by = builderStaff();
        signedIn($by);
        inContract($this->b, fn () => saveBuilderPart('invoices', [['type' => 'custom_fields', 'data' => ['fields' => [['label' => 'Bravo secret', 'type' => 'text', 'filled_by' => 'orderer']]]]], $by));

        builderScreenPage($this->a)->assertDontSee('Bravo secret');
        builderScreenPage($this->b)->assertSee('Bravo secret');
    });

    it('refuses a forged field key from another contract at the engine', function () {
        $by = builderStaff();
        inContract($this->b, fn () => saveBuilderPart('invoices', [['type' => 'custom_fields', 'data' => ['fields' => [['label' => 'B', 'type' => 'text', 'filled_by' => 'orderer']]]]], $by));
        $theirKey = inContract($this->b, fn () => ContractPart::query()->sole()->blocks[0]['data']['fields'][0]['key']);
        app(ContractContext::class)->set($this->a);

        expect(fn () => saveBuilderPart('invoices', [['type' => 'custom_fields', 'data' => ['fields' => [['key' => $theirKey, 'label' => 'A', 'type' => 'text', 'filled_by' => 'orderer']]]]], $by))
            ->toThrow(ContractRulesRefused::class);
    });
});

describe('plain text only', function () {
    beforeEach(function () {
        $this->by = builderStaff();
        signedIn($this->by);
        $this->evil = '<script>alert(1)</script>';
        app(ContractContext::class)->set($this->a);
        saveBuilderPart('invoices', [['type' => 'custom_fields', 'data' => ['fields' => [['label' => $this->evil, 'type' => 'text', 'filled_by' => 'orderer']]]]], $this->by);
    });

    it('shows a <script> label escaped in the block header', function () {
        $html = builderScreenPage($this->a)->assertSeeHtml('&lt;script&gt;alert(1)&lt;/script&gt;')->html();

        expect($html)->not->toContain('<script>alert(1)</script>');
    });

    it('shows it escaped in the publish modal', function () {
        completeContract($this->by, ['invoices' => [
            ['type' => 'invoice_schedule', 'data' => builderBlocks()['invoices'][0]['data']],
            ['type' => 'custom_fields', 'data' => ['fields' => [['label' => $this->evil, 'type' => 'text', 'filled_by' => 'orderer']]]],
        ]]);
        inContract($this->a, fn () => ensurePublishable());

        builderScreenPage($this->a)
            ->mountAction('publish')
            ->assertMountedActionModalSeeHtml('&lt;script&gt;alert(1)&lt;/script&gt;')
            ->assertMountedActionModalDontSeeHtml('<script>alert(1)</script>');
    });
});

describe('check and publish', function () {
    it('lists what is missing in plain words, each linking to its tab, and offers no publish button', function () {
        $by = builderStaff();
        signedIn($by);
        app(ContractContext::class)->set($this->a);
        completeContract($by);
        DB::table('contract_parts')->where('part', 'returns')->delete();

        $page = builderScreenPage($this->a)->mountAction('publish');

        $page->assertMountedActionModalSee('can’t go live yet')
            ->assertMountedActionModalSee('A contract can’t go live without a returns rule.')
            ->assertMountedActionModalSeeHtml('tab=returns')
            ->assertMountedActionModalDontSee('Starts on');
    });

    it('warns, with the start date, that publishing reopens an ended contract, and says nothing for a live one', function () {
        $by = builderStaff();
        signedIn($by);
        app(ContractContext::class)->set($this->a);
        completeContract($by);
        app(ContractContext::class)->set($this->a);
        clientMember(Account::factory()->create(['name' => 'Head office']), null, mainAdmin: true);
        contractProduct();
        $on = now('Australia/Sydney')->addDays(3);

        builderScreenPage($this->a)->mountAction('publish')->setActionData(['effective_on' => $on->toDateString(), 'allowance_mode' => 'next_reset'])
            ->assertMountedActionModalDontSee('This contract has ended');

        Contract::query()->findOrFail($this->a->id)->forceFill(['status' => ContractStatus::Ended, 'ended_at' => now()->subDay(), 'ended_reason' => 'date'])->save();

        builderScreenPage($this->a)->mountAction('publish')->setActionData(['effective_on' => $on->toDateString(), 'allowance_mode' => 'next_reset'])
            ->assertMountedActionModalSee('This contract has ended. Publishing reopens sign-in and ordering from '.$on->format('d/m/Y').'.');
    });

    it('publishes from the modal once every part is complete, and says who can sign in', function () {
        $by = builderStaff();
        signedIn($by);
        app(ContractContext::class)->set($this->a);
        completeContract($by);
        app(ContractContext::class)->set($this->a);
        $account = Account::factory()->create(['name' => 'Head office']);
        clientMember($account, null, mainAdmin: true);
        clientMember($account, ClientRole::factory()->create(['name' => 'User', 'level' => 10, 'permissions' => []]));
        contractProduct(); // the first publish needs a product (G2)

        builderScreenPage($this->a)
            ->mountAction('publish')
            ->assertMountedActionModalSee('Every part is complete.')
            ->assertMountedActionModalSee('2 people with an active account in this contract will be able to sign in.')
            ->assertMountedActionModalSee('The contract goes Live')
            ->setActionData(['effective_on' => now('Australia/Sydney')->toDateString(), 'allowance_mode' => 'next_reset'])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertNotified('Contract published');

        $version = inContract($this->a, fn () => ContractVersion::query()->sole());
        expect($version->number)->toBe(1)->and($this->a->fresh()->status)->toBe(ContractStatus::Live);
    });

    it('asks for a fresh code only when the draft moves the end date earlier, and refuses without it', function () {
        $by = builderStaff(['End:Contract']);
        signedIn($by);
        app(ContractContext::class)->set($this->a);
        completeContract($by);
        app(ContractContext::class)->set($this->a);
        $account = Account::factory()->create(['name' => 'Head office']);
        clientMember($account, null, mainAdmin: true);
        contractProduct();
        $publish = fn (array $data) => builderScreenPage($this->a)->mountAction('publish')->setActionData(['effective_on' => now('Australia/Sydney')->toDateString(), 'allowance_mode' => 'next_reset', ...$data])->callMountedAction();

        // The first publish ends on 31/12/2028 and needs no code.
        $publish([])->assertNotified('Contract published');

        // A draft with the same end date needs none either.
        builderScreenPage($this->a)->mountAction('publish')->assertFormFieldIsHidden('code');

        // An earlier end date does.
        saveBuilderPart('basic_info', [builderBlocks()['basic_info'][0], ['type' => 'contract_dates', 'data' => ['ends_on' => '2027-06-30']]], $by);
        builderScreenPage($this->a)->mountAction('publish')->assertFormFieldIsVisible('code');
        $publish([])->assertHasActionErrors(['code' => 'required']);
        $publish(['code' => '000000'])->assertNotified('Code not accepted');
        expect(inContract($this->a, fn () => ContractVersion::query()->max('number')))->toBe(1);

        $this->travel(30)->seconds();
        $publish(['code' => totp($by)])->assertNotified('Contract published');
        expect(inContract($this->a, fn () => ContractVersion::query()->max('number')))->toBe(2);
    });

    it('refuses to publish when a part changed after the modal opened', function () {
        $by = builderStaff();
        signedIn($by);
        app(ContractContext::class)->set($this->a);
        completeContract($by);
        ensurePublishable();

        $page = builderScreenPage($this->a)->mountAction('publish');

        app(ContractContext::class)->set($this->a);
        saveBuilderPart('returns', [['type' => 'returns', 'data' => ['return_days' => 7, 'reasons' => ['Faulty']]]], $by);

        $page->setActionData(['effective_on' => now('Australia/Sydney')->toDateString(), 'allowance_mode' => 'next_reset'])
            ->callMountedAction()
            ->assertNotified('Not changed');

        expect(inContract($this->a, fn () => ContractVersion::query()->count()))->toBe(0);
    });

    it('needs the publish permission, shown and enforced', function () {
        $by = builderStaff();
        app(ContractContext::class)->set($this->a);
        completeContract($by);

        signedIn(staffWith(['ViewAny:Contract', 'Update:Contract']));
        $page = builderScreenPage($this->a);
        $page->assertActionHidden('publish');

        $page->call('mountAction', 'publish');
        expect($page->instance()->mountedActions)->toBe([]);
        expect(inContract($this->a, fn () => ContractVersion::query()->count()))->toBe(0)
            ->and($this->a->fresh()->status)->toBe(ContractStatus::Draft);
    });

    it('offers publish on an ended contract (to extend it), but not on an archived one', function () {
        signedIn(builderStaff());

        $this->a->forceFill(['status' => ContractStatus::Ended])->save();
        builderScreenPage($this->a)->assertActionVisible('publish');

        $this->a->forceFill(['status' => ContractStatus::Archived])->save();
        builderScreenPage($this->a)->assertActionHidden('publish');
    });
});

describe('query budget', function () {
    it('runs the same number of queries whatever the number of blocks', function () {
        $by = builderStaff();
        signedIn($by);
        $measure = function (Contract $contract): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            builderScreenPage($contract)->assertSuccessful();

            return count(DB::getQueryLog());
        };

        inContract($this->b, fn () => saveBuilderPart('ordering', [['type' => 'who_can_order', 'data' => ['who_orders' => 'both', 'order_edit_hours' => 24]]], $by));
        $measure($this->b);
        $few = $measure($this->b);
        $measure($this->a);

        $fields = fn (int $i): array => ['type' => 'custom_fields', 'data' => ['fields' => [['label' => "Field {$i}", 'type' => 'choice', 'filled_by' => 'orderer', 'choices' => ['a', 'b']]]]];
        inContract($this->a, function () use ($by, $fields) {
            foreach (['ordering', 'payments', 'delivery', 'returns', 'invoices'] as $part) {
                saveBuilderPart($part, array_map($fields, range(1, 15)), $by);
            }
        });

        expect($measure($this->a))->toBe($few)->and($few)->toBeLessThan(40);
    });
});

describe('every block', function () {
    it('renders its form with saved data in the builder', function () {
        $by = builderStaff();
        signedIn($by);
        app(ContractContext::class)->set($this->a);
        $product = builderProduct('Chef jacket');
        completeContract($by, [
            'products_prices' => [
                ['type' => 'products', 'data' => ['price_display' => 'show']],
                ['type' => 'decoration', 'data' => ['decorations' => [['name' => 'Company logo', 'position' => 'back', 'method' => 'print']], 'applies' => [['product_id' => $product, 'decoration' => 'Company logo', 'mandatory' => true, 'price_cents' => 650]], 'lead_time_days' => 2, 'no_change_of_mind_returns' => true, 'employer_always_pays' => false]],
            ],
            'ordering' => [
                ['type' => 'who_can_order', 'data' => ['who_orders' => 'both', 'order_edit_hours' => 24]],
                ['type' => 'allowance', 'data' => ['period_months' => 12, 'reset_basis' => 'fixed_date', 'fixed_reset_date' => '2027-07-01', 'retroactive_policy' => 'cover', 'cover_days' => 60]],
                ['type' => 'approval', 'data' => ['mode' => 'su', 'expiry_days' => 14]],
                ['type' => 'custom_fields', 'data' => ['fields' => [['label' => 'PO number', 'type' => 'choice', 'filled_by' => 'orderer', 'choices' => ['A', 'B']]]]],
            ],
            'delivery' => [
                ['type' => 'delivery', 'data' => ['destinations' => ['branch', 'person'], 'default_destination' => 'branch']],
                ['type' => 'freight', 'data' => ['mode' => 'employee', 'charge_basis' => 'weight_band', 'weight_bands' => [['up_to_grams' => 500, 'price_cents' => 800]], 'free_over_cents' => 20000, 'price_includes_shipping' => [$product]]],
            ],
        ]);

        $page = builderScreenPage($this->a);

        foreach (['Client details', 'Contract dates', 'Staff details to collect', 'Branches', 'Access ceiling', 'Product selection and prices', 'Embroidery and decoration', 'Who can order', 'Yearly allowance per person', 'Approval', 'Add your own fields', 'PO number (List of choices)', 'Who pays', 'Delivery', 'Freight', 'Returns window and reasons', 'Invoice schedule and recipient'] as $label) {
            $page->assertSee($label);
        }

        // Saved data comes back into the form in dollars, and a saved block keeps its key in a hidden field.
        $delivery = array_values($page->get('data.delivery'));
        $products = array_values($page->get('data.products_prices'));

        expect(array_column(array_values($delivery[1]['data']['weight_bands']), 'price_cents'))->toBe(['8.00'])
            ->and(array_column(array_values($products[1]['data']['applies']), 'price_cents'))->toBe(['6.50'])
            ->and($delivery[0]['data']['block_key'])->toHaveLength(26);
    });

    it('has a class for every block in the table, with a plain description and a part', function () {
        $registry = app(BlockRegistry::class);
        $types = [];

        foreach (ContractPartName::cases() as $part) {
            foreach ($registry->forPart($part) as $type => $block) {
                $types[$type] = true;
                expect($block->description())->not->toBe('')->and($block->part())->toBe($part)->and($block->label())->not->toBe('');
            }
        }

        expect(array_keys($types))->toEqualCanonicalizing([
            'client_details', 'contract_dates', 'help_contact', 'staff_details', 'branches', 'structure_limits', 'access_ceiling', 'products', 'decoration', 'who_can_order',
            'allowance', 'approval', 'who_pays', 'delivery', 'freight', 'returns', 'invoice_schedule', 'custom_fields', 'blueprint_block',
        ]);
    });
});

it('keeps the contract versions page free of builder links, and of a publish form', function () {
    signedIn(builderStaff());

    Livewire::withQueryParams(['contract' => $this->a->slug])->test(ContractVersionHistory::class)
        ->assertActionDoesNotExist('openBuilder')
        ->assertActionDoesNotExist('publish');
});
