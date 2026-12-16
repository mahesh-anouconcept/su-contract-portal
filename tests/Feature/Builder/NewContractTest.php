<?php

use App\Auth\StaffRoles;
use App\Enums\ContractStatus;
use App\Filament\Staff\Pages\ContractEditor;
use App\Filament\Staff\Pages\NewContract;
use App\Lunar\Models\ContractProduct;
use App\Lunar\Models\CustomerGroup;
use App\Lunar\Models\Price;
use App\Lunar\Models\ProductVariant;
use App\Models\Account;
use App\Models\AllowanceGroup;
use App\Models\Audit;
use App\Models\ClientRole;
use App\Models\Contract;
use App\Models\ContractPart;
use App\Models\Membership;
use App\Models\OrderDetail;
use App\Support\ContractContext;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Lunar\Models\Currency;

/*
 * Step A (Figma B-19): New contract is a page. It starts from the defaults or copies a contract the person may see,
 * never copies people, accounts or orders, and refuses a source outside the person's grants.
 */

beforeEach(function () {
    app(StaffRoles::class)->seedRoles();
    Filament::setCurrentPanel(Filament::getPanel('lunar'));
    $this->a = Contract::factory()->create(['name' => 'Northside Aged Care', 'status' => ContractStatus::Draft]);
    $this->b = Contract::factory()->create(['name' => 'Harbour City Council', 'status' => ContractStatus::Draft]);
});

/** A source contract with set-up, products, a price, an allowance group, a role, people and an account. */
function sourceWorld(Contract $contract): void
{
    app(ContractContext::class)->set($contract);
    $a = Account::factory()->create(['name' => 'Head office']);
    $role = ClientRole::factory()->create(['name' => 'Branch manager', 'level' => 50, 'permissions' => []]);
    clientMember($a, $role, mainAdmin: true);
    $productId = contractProduct();
    $variant = ProductVariant::factory()->create(['product_id' => $productId]);
    catalogueSelection($variant);
    $aud = Currency::query()->where('code', 'AUD')->firstOr(fn () => Currency::factory()->create(['code' => 'AUD', 'decimal_places' => 2]));
    cataloguePrice($variant->id, CustomerGroup::query()->sole()->id, $aud->id, 4500);
    allowanceGroup('Tops', [$productId]);
}

describe('the page', function () {
    it('opens for staff who may create contracts, and is refused to everyone else', function () {
        signedIn(staffWith(['ViewAny:Contract', 'Create:Contract']));
        $this->get('/admin/contracts/new')->assertOk()->assertSee('New contract')->assertSee('How do you want to start?')->assertSee('Never copied');

        $this->flushSession();
        signedIn(staffWith(['ViewAny:Contract']));
        $this->get('/admin/contracts/new')->assertForbidden();
    });

    it('checks the label as the person types, and creates nothing for a taken one', function () {
        signedIn(staffWith(['ViewAny:Contract', 'Create:Contract']));
        $count = Contract::query()->count();

        Livewire::test(NewContract::class)->set('label', ' northside  aged care ')->assertSet('labelError', 'Another contract already uses this label. Choose a different one.')
            ->set('clientName', 'X')->call('create')->assertSet('errors', ['label' => 'Another contract already uses this label. Choose a different one.']);

        expect(Contract::query()->count())->toBe($count);
    });
});

describe('start with defaults', function () {
    it('seeds the defaults, leaves the client details to fill in, and opens the editor at the Client group', function () {
        signedIn(staffWith(['ViewAny:Contract', 'Create:Contract']));

        newContract('Bayside 2027', 'Bayside Schools Ltd')->assertRedirect(ContractEditor::getUrl(['contract' => 'bayside-2027', 'group' => 'client']));

        $made = Contract::query()->where('name', 'Bayside 2027')->firstOrFail();
        app(ContractContext::class)->set($made);

        expect($made->status)->toBe(ContractStatus::Draft)->and(ContractPart::query()->count())->toBe(2)->and(ContractProduct::query()->count())->toBe(0);
    });
});

describe('copy from a contract', function () {
    it('copies the rules, products, prices, allowance groups and role templates, and never people, accounts or orders', function () {
        sourceWorld($this->a);
        saveBuilderBlock('basic_info', null, 'client_details', clientDetails('Northside'), builderStaff());
        signedIn(staffWith(['ViewAny:Contract', 'Create:Contract']));

        newContract('Northside 2027', 'Northside Aged Care Ltd', 'copy', $this->a->id)->assertSet('errors', [])->assertRedirect();

        $made = Contract::query()->where('name', 'Northside 2027')->firstOrFail();
        app(ContractContext::class)->set($made);

        expect(ContractProduct::query()->count())->toBe(1)
            ->and(Price::query()->count())->toBe(1)
            ->and(AllowanceGroup::query()->pluck('name')->all())->toBe(['Tops'])
            ->and(ClientRole::query()->pluck('name')->all())->toContain('Branch manager')
            ->and(Membership::query()->count())->toBe(0)
            ->and(Account::query()->pluck('name')->all())->toBe(['Head office'])
            ->and(OrderDetail::query()->count())->toBe(0);

        $client = collect(ContractPart::query()->where('part', 'basic_info')->firstOrFail()->blocks)->firstWhere('type', 'client_details');
        expect($client['data']['client_name'])->toBe('Northside Aged Care Ltd')->and($client['data'])->not->toHaveKey('contact_email');
        expect(Audit::query()->where('auditable_type', $made->getMorphClass())->where('event', 'copied_from')->count())->toBe(1);
    });

    it('refuses a source contract outside the person’s grants, and copies nothing', function () {
        sourceWorld($this->b);
        $staff = limitedStaff(['ViewAny:Contract', 'Create:Contract'], [$this->a]);
        signedIn($staff);
        $count = Contract::query()->count();

        newContract('Sneaky copy', 'Sneaky', 'copy', $this->b->id)->assertSet('errors', ['sourceId' => 'You can’t copy from that contract. You don’t have access to it.']);

        expect(Contract::query()->count())->toBe($count)->and(Contract::query()->where('name', 'Sneaky copy')->exists())->toBeFalse();
        expect(Livewire::test(NewContract::class)->instance()->sources())->toBe([$this->a->id => 'Northside Aged Care']);

        $ok = newContract('Allowed copy', 'Allowed', 'copy', $this->a->id)->assertSet('errors', []);
        expect(Contract::query()->where('name', 'Allowed copy')->exists())->toBeTrue();
    });
});
