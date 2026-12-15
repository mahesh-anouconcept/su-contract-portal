<?php

use App\Filament\Staff\Pages\ProductOptionsPage;
use App\Filament\Staff\Resources\Products\Pages\EditProduct;
use App\Filament\Staff\Resources\Products\RelationManagers\VariantsRelationManager;
use App\Lunar\Models\Product;
use App\Lunar\Models\ProductVariant;
use App\Lunar\Staff\OptionWrites;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Lunar\Admin\Filament\Resources\ProductOptionResource;
use Lunar\Models\Currency;
use Lunar\Models\Language;
use Lunar\Models\ProductOption;
use Lunar\Models\ProductOptionValue;
use Lunar\Models\TaxClass;

const OPTION_VALUES = 'Manage:ProductOptionValues';
const OPTION_CREATE = 'Create:ProductOption';

beforeEach(function () {
    Language::factory()->create(['code' => 'en', 'default' => true]);
    Currency::factory()->create(['code' => 'AUD', 'decimal_places' => 2, 'default' => true]);
    TaxClass::factory()->create(['default' => true]);
    Filament::setCurrentPanel(Filament::getPanel('lunar'));
    $this->size = ProductOption::factory()->create(['handle' => 'size', 'name' => ['en' => 'Size']]);
    $this->small = ProductOptionValue::factory()->create(['product_option_id' => $this->size->id, 'name' => ['en' => 'S'], 'position' => 1]);
});

function optionAudits(string $event): Collection
{
    return DB::table('audits')->whereIn('auditable_type', [(new ProductOption)->getMorphClass(), (new ProductOptionValue)->getMorphClass()])->where('event', $event)->get();
}

it('adds an option and a value, and renames a value, each audited with the person', function () {
    $staff = signedIn(staffWith([OPTION_VALUES, OPTION_CREATE]));
    $writes = app(OptionWrites::class);

    $colour = $writes->addOption(' Colour ', 'Colour');
    $xl = $writes->addValue($this->size->id, ' XL ');
    $writes->renameValue($this->small->id, 'Small');

    expect($colour->translate('name'))->toBe('Colour')->and($colour->handle)->toBe('colour')->and($colour->shared)->toBeTrue()
        ->and($xl->translate('name'))->toBe('XL')->and($xl->position)->toBe(2)
        ->and($this->small->fresh()->translate('name'))->toBe('Small');

    expect(optionAudits('created'))->toHaveCount(2)->and(optionAudits('updated'))->toHaveCount(1);
    $audit = optionAudits('updated')->sole();
    expect($audit->user_id)->toBe($staff->id)->and(json_decode($audit->old_values, true)['name'])->toContain('S');
    expect(Artisan::call('audit:verify'))->toBe(0);
});

it('refuses a duplicate value, a duplicate or badly formed option, and bad names', function () {
    signedIn(staffWith([OPTION_VALUES, OPTION_CREATE]));
    $writes = app(OptionWrites::class);
    $writes->addValue($this->size->id, 'M');

    expect(fn () => $writes->addValue($this->size->id, ' m '))->toThrow(ValidationException::class)
        ->and(fn () => $writes->renameValue($this->small->id, 'M'))->toThrow(ValidationException::class)
        ->and(fn () => $writes->addValue($this->size->id, ''))->toThrow(ValidationException::class)
        ->and(fn () => $writes->addValue($this->size->id, str_repeat('x', 61)))->toThrow(ValidationException::class)
        ->and(fn () => $writes->addOption('Size again', 'size'))->toThrow(ValidationException::class)
        ->and(fn () => $writes->addOption('Fit', 'Not A Handle!'))->toThrow(ValidationException::class);

    expect(ProductOptionValue::query()->count())->toBe(2)->and(ProductOption::query()->count())->toBe(1);
});

it('is refused without the permission, without MFA, when deactivated, and for a client user', function () {
    $try = function ($by) {
        signedIn($by);
        app(OptionWrites::class)->addValue($this->size->id, 'XL');
    };

    expect(fn () => $try(staffWith(['ViewAny:Product', OPTION_CREATE])))->toThrow(AuthorizationException::class)
        ->and(fn () => $try(staffWith([OPTION_VALUES], ['app_authentication_secret' => null])))->toThrow(AuthorizationException::class)
        ->and(fn () => $try(staffWith([OPTION_VALUES], ['deactivated_at' => now()])))->toThrow(AuthorizationException::class)
        ->and(fn () => $try(staffMember()))->toThrow(AuthorizationException::class);

    $this->actingAs(User::factory()->create(), 'web');
    expect(fn () => app(OptionWrites::class)->addValue($this->size->id, 'XL'))->toThrow(AuthorizationException::class);

    // Adding an option needs both permissions: the new one alone, or the gate's one alone, is not enough.
    signedIn(staffWith([OPTION_VALUES]));
    expect(fn () => app(OptionWrites::class)->addOption('Colour', 'colour'))->toThrow(AuthorizationException::class);
    signedIn(staffWith([OPTION_CREATE]));
    expect(fn () => app(OptionWrites::class)->addOption('Colour', 'colour'))->toThrow(AuthorizationException::class);

    expect(ProductOptionValue::query()->count())->toBe(1)->and(ProductOption::query()->count())->toBe(1);
});

it('opens the page only with the option values permission', function () {
    signedIn(staffWith([OPTION_VALUES]));
    $this->get('/admin/products/sizes-and-options')->assertOk()->assertSee('Sizes and options');

    $this->flushSession();
    signedIn(staffWith(['ViewAny:Product', 'ViewAny:Staff', OPTION_CREATE]));
    $this->get('/admin/products/sizes-and-options')->assertForbidden();

    $this->flushSession();
    signedIn(staffMember());
    $this->get('/admin/products/sizes-and-options')->assertForbidden();
});

it('sends guests to sign in', function () {
    $this->get('/admin/products/sizes-and-options')->assertRedirect('/admin');
});

it('sends staff without MFA to set it up', function () {
    signedIn(staffMember(mfa: false, roles: ['super_admin']));
    $this->get('/admin/products/sizes-and-options')->assertRedirect('/admin/multi-factor-authentication/set-up');
});

it('refuses a signed-in client user the page', function () {
    $this->actingAs(User::factory()->create(), 'web');
    $this->get('/admin/products/sizes-and-options')->assertRedirect('/admin');
});

it('adds and renames through the buttons, and hides Add an option without its permission', function () {
    signedIn(staffWith([OPTION_VALUES]));
    assertHeaderActionRefused(ProductOptionsPage::class, 'addOption', ['name' => 'Colour', 'handle' => 'colour']);
    expect(ProductOption::query()->count())->toBe(1);

    Livewire::test(ProductOptionsPage::class)
        ->assertActionHidden('addOption')
        ->callAction('addValue', ['option_id' => $this->size->id, 'name' => 'L'])->assertNotified('Value added')
        ->callTableAction('rename', $this->small, ['name' => 'Small'])->assertNotified('Value renamed')
        ->callAction('addValue', ['option_id' => $this->size->id, 'name' => 'l'])->assertNotified('Not changed');

    signedIn(staffWith([OPTION_VALUES, OPTION_CREATE]));
    Livewire::test(ProductOptionsPage::class)->callAction('addOption', ['name' => 'Colour', 'handle' => 'colour'])->assertNotified('Option added');
    expect(ProductOption::query()->count())->toBe(2);
});

it('shows a new value on the variant form straight away', function () {
    $product = Product::factory()->create();
    signedIn(staffWith([OPTION_VALUES, 'ViewAny:Product', 'Update:Product', 'ViewAny:ProductVariant', 'Create:ProductVariant']));

    $xl = app(OptionWrites::class)->addValue($this->size->id, 'XXL');

    Livewire::test(VariantsRelationManager::class, ['ownerRecord' => $product, 'pageClass' => EditProduct::class])
        ->callAction(TestAction::make('create')->table(), ['sku' => 'SHIRT-XXL', 'option_value_ids' => [$xl->id]])
        ->assertHasNoFormErrors();

    expect(ProductVariant::query()->where('sku', 'SHIRT-XXL')->sole()->values->pluck('id')->all())->toBe([$xl->id]);
});

it('keeps Lunar’s own settings screens refused, even for staff who hold every option permission', function () {
    $staff = staffWith([OPTION_VALUES, OPTION_CREATE, 'ViewAny:Product', 'Create:Product', 'Update:Product']);

    foreach (['settings', 'settings:core', 'settings:manage-attributes', 'catalog:manage-products', 'write-lunar-catalogue-x'] as $ability) {
        expect(Gate::forUser($staff)->allows($ability))->toBeFalse();
    }

    expect(Gate::forUser(superAdmin())->allows('settings'))->toBeFalse();

    signedIn($staff);
    expect(ProductOptionResource::canAccess())->toBeFalse();
    $this->get('/admin/product-options')->assertForbidden();
    $this->get('/admin/product-options/create')->assertForbidden();
});

it('redirects the old sizes and options address with a 302 and shows the Products tabs on both pages', function () {
    signedIn(superAdmin());

    $this->get('/admin/sizes-and-options')->assertStatus(302)->assertRedirect('/admin/products/sizes-and-options');
    $this->get('/admin/products/sizes-and-options')->assertOk()->assertSeeHtml('data-test="products-tabs"')->assertSee('Sizes and options');
    $this->get('/admin/catalogue-products')->assertOk()->assertSeeHtml('data-test="products-tabs"')->assertSee('Sizes and options');

    $this->flushSession();
    signedIn(staffMember());
    $this->get('/admin/sizes-and-options')->assertForbidden();
});
