<?php

use App\Enums\ContractStatus;
use App\Exceptions\ContractMismatch;
use App\Exceptions\MissingContractContext;
use App\Lunar\Catalogue;
use App\Lunar\Models\ContractProduct;
use App\Lunar\Models\ContractProductVariant;
use App\Lunar\Models\CustomerGroup;
use App\Lunar\Models\Price;
use App\Models\Audit;
use App\Models\Contract;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Lunar\Admin\Models\Staff;
use Lunar\Models\Currency;
use Lunar\Models\Language;
use Lunar\Models\Product;
use Lunar\Models\ProductVariant;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

function cataloguePrice(int $variant, int $group, int $currency, int $cents): Price
{
    $price = new Price(['price' => $cents]);
    $price->forceFill([
        'priceable_type' => ProductVariant::morphName(),
        'priceable_id' => $variant,
        'customer_group_id' => $group,
        'currency_id' => $currency,
    ])->save();

    return $price;
}

function catalogueSelection(ProductVariant $variant): ContractProductVariant
{
    $product = ContractProduct::query()->where('product_id', $variant->product_id)->first();
    if ($product === null) {
        $product = new ContractProduct;
        $product->product_id = $variant->product_id;
        $product->save();
    }

    $selection = new ContractProductVariant;
    $selection->forceFill(['product_id' => $product->product_id, 'product_variant_id' => $variant->id])->save();

    return $selection;
}

beforeEach(function () {
    Language::factory()->create(['code' => 'en', 'default' => true]);
    $this->catalogue = app(Catalogue::class);
    $this->contracts = Contract::factory()->count(2)->create();
    $this->aud = Currency::factory()->create(['code' => 'AUD', 'decimal_places' => 2]);
    $this->shared = Product::factory()->create(['status' => 'published']);
    $this->variants = ProductVariant::factory()->count(3)->for($this->shared, 'product')->sequence(
        ['sku' => 'SHARED-ONE'], ['sku' => 'SHARED-A'], ['sku' => 'SHARED-B'],
    )->create();
    $this->exclusive = ProductVariant::factory()->count(2)->sequence(['sku' => 'PRIVATE-A'], ['sku' => 'PRIVATE-B'])->create();
    $this->media = [];
    $this->groups = [];
    $this->prices = [];
    $this->selections = [];
    $this->contractProducts = [];

    foreach ($this->contracts as $index => $contract) {
        $product = $this->exclusive[$index]->product;
        $product->update(['status' => 'published']);
        $this->media[] = Media::query()->forceCreate([
            'model_type' => Product::morphName(), 'model_id' => $product->id,
            'collection_name' => config('lunar.media.collection'), 'name' => 'Uniform',
            'file_name' => "uniform-{$index}.jpg", 'mime_type' => 'image/jpeg',
            'disk' => 'local', 'size' => 100, 'manipulations' => [], 'custom_properties' => [],
            'generated_conversions' => [], 'responsive_images' => [],
        ]);

        inContract($contract, function () use ($index) {
            $group = CustomerGroup::query()->sole();
            $this->groups[] = $group;
            catalogueSelection($this->variants[0]);
            catalogueSelection($this->variants[$index + 1]);
            $this->selections[] = catalogueSelection($this->exclusive[$index]);
            $this->contractProducts[] = ContractProduct::query()->where('product_id', $this->exclusive[$index]->product_id)->sole();
            $this->prices[] = cataloguePrice($this->variants[0]->id, $group->id, $this->aud->id, 1200 + $index * 700);
        });
    }
});

it('isolates lists, search, details, media, groups and prices in each direction', function (int $index) {
    $other = 1 - $index;
    inContract($this->contracts[$index], function () use ($index, $other) {
        $visible = $this->exclusive[$index];
        $foreign = $this->exclusive[$other];

        expect(array_column($this->catalogue->products(), 'id'))->toEqualCanonicalizing([$this->shared->id, $visible->product_id])
            ->and(array_column($this->catalogue->products('PRIVATE'), 'id'))->toBe([$visible->product_id])
            ->and($this->catalogue->product($visible->product_id)['id'])->toBe($visible->product_id)
            ->and(array_column($this->catalogue->variants($this->shared->id), 'id'))->toEqualCanonicalizing([$this->variants[0]->id, $this->variants[$index + 1]->id])
            ->and($this->catalogue->media($visible->product_id, $this->media[$index]->id)['id'])->toBe($this->media[$index]->id)
            ->and($this->catalogue->unitPrice($this->variants[0]->id))->toBe(1200 + $index * 700)
            ->and($this->catalogue->unitPrice($visible->id))->toBeNull()
            ->and(CustomerGroup::find($this->groups[$other]->id))->toBeNull()
            ->and(Price::find($this->prices[$other]->id))->toBeNull()
            ->and(Lunar\Models\Price::query()->find($this->prices[$other]->id))->toBeNull()
            ->and(Lunar\Models\CustomerGroup::query()->find($this->groups[$other]->id))->toBeNull()
            ->and($this->prices[$index]->customerGroup()->firstOrFail()->id)->toBe($this->groups[$index]->id)
            ->and(ContractProductVariant::find($this->selections[$other]->id))->toBeNull()
            ->and(ContractProduct::find($this->contractProducts[$other]->id))->toBeNull()
            ->and(fn () => $this->catalogue->product($foreign->product_id))->toThrow(ModelNotFoundException::class)
            ->and(fn () => $this->catalogue->variant($this->variants[$other + 1]->id))->toThrow(ModelNotFoundException::class)
            ->and(fn () => $this->catalogue->unitPrice($foreign->id))->toThrow(ModelNotFoundException::class)
            ->and(fn () => $this->catalogue->media($visible->product_id, $this->media[$other]->id))->toThrow(ModelNotFoundException::class);
    });
})->with([0, 1]);

it('refuses foreign edits, deletes and price or variant attaches in each direction', function (int $index) {
    $other = 1 - $index;
    inContract($this->contracts[$index], function () use ($index, $other) {
        foreach ([$this->groups[$other], $this->prices[$other], $this->selections[$other], $this->contractProducts[$other]] as $foreign) {
            expect(fn () => $foreign->save())->toThrow(ContractMismatch::class)
                ->and(fn () => $foreign->delete())->toThrow(ContractMismatch::class);
        }

        expect(fn () => cataloguePrice($this->variants[0]->id, $this->groups[$other]->id, $this->aud->id, 1))->toThrow(ContractMismatch::class)
            ->and(fn () => cataloguePrice($this->variants[$other + 1]->id, $this->groups[$index]->id, $this->aud->id, 1))->toThrow(ContractMismatch::class)
            ->and(fn () => (new ContractProductVariant)->forceFill([
                'product_id' => $this->shared->id, 'product_variant_id' => $this->exclusive[$other]->id,
            ])->save())->toThrow(ContractMismatch::class)
            ->and(fn () => (new ContractProduct)->forceFill([
                'contract_id' => $this->contracts[$other]->id, 'product_id' => $this->shared->id,
            ])->save())->toThrow(ContractMismatch::class);
    });

    inContract($this->contracts[$other], fn () => expect($this->catalogue->unitPrice($this->variants[0]->id))->toBe(1200 + $other * 700));
})->with([0, 1]);

it('requires current context and ignores a linked product after it is unpublished', function () {
    expect(fn () => $this->catalogue->products())->toThrow(MissingContractContext::class);

    $this->shared->update(['status' => 'draft']);
    inContract($this->contracts[0], function () {
        expect(fn () => $this->catalogue->unitPrice($this->variants[0]->id))->toThrow(ModelNotFoundException::class)
            ->and($this->catalogue->products('SHARED'))->toBe([]);
    });

    $staleContext = $this->contracts[0];
    Contract::query()->findOrFail($staleContext->id)->update(['status' => ContractStatus::Archived]);
    inContract($staleContext, fn () => expect(fn () => $this->catalogue->products())->toThrow(ModelNotFoundException::class));
});

it('enforces same-contract foreign keys, the variant selection and one price per currency', function () {
    $price = $this->prices[0]->id;
    $table = DB::table('lunar_prices');
    foreach ([
        ['customer_group_id' => $this->groups[1]->id],
        ['customer_group_id' => null],
        ['currency_id' => null],
        ['priceable_id' => $this->variants[2]->id],
        ['priceable_type' => Product::morphName()],
        ['min_quantity' => 2],
    ] as $change) {
        expect(fn () => DB::transaction(fn () => (clone $table)->where('id', $price)->update($change)))->toThrow(QueryException::class);
    }

    expect(fn () => inContract($this->contracts[0], fn () => cataloguePrice(
        $this->variants[0]->id, $this->groups[0]->id, $this->aud->id, 9,
    )))->toThrow(QueryException::class);

    expect(fn () => DB::transaction(fn () => DB::table('contract_product_variants')->where('id', $this->selections[0]->id)
        ->update(['product_variant_id' => $this->variants[0]->id])))->toThrow(QueryException::class);
});

it('audits price changes with the staff actor, rolls back failed audit writes and verifies the chain', function () {
    $this->actingAs(User::factory()->create(), 'web');
    $staff = Staff::factory()->create();
    $this->actingAs($staff, 'staff');
    $price = $this->prices[0];

    inContract($this->contracts[0], function () use ($price, $staff) {
        $price->update(['price' => 1505]);
        $audit = Audit::query()->where('auditable_id', $price->id)->where('event', 'updated')->latest('id')->firstOrFail();
        expect($audit->old_values)->toBe(['price' => 1200])
            ->and($audit->new_values)->toBe(['price' => 1505])
            ->and($audit->user_id)->toBe($staff->id)
            ->and($audit->user_type)->toBe($staff->getMorphClass());

        Audit::creating(fn () => throw new RuntimeException('audit unavailable'));
        expect(fn () => $price->update(['price' => 999]))->toThrow(RuntimeException::class, 'audit unavailable')
            ->and($this->catalogue->unitPrice($this->variants[0]->id))->toBe(1505);
    });

    inContract($this->contracts[1], fn () => expect(Audit::query()->where('event', 'updated')->exists())->toBeFalse());
    expect(Artisan::call('audit:verify'))->toBe(0);
});

it('never falls back to a base price, a quantity tier, another currency or another group', function () {
    // A transaction-local shadow table models Lunar's permissive price schema with ownership metadata.
    Schema::create('lunar_prices', function (Blueprint $table) {
        $table->temporary();
        $table->id();
        $table->unsignedBigInteger('contract_id')->nullable();
        $table->unsignedBigInteger('customer_group_id')->nullable();
        $table->unsignedBigInteger('currency_id')->nullable();
        $table->morphs('priceable');
        $table->integer('min_quantity');
        $table->integer('price');
    });
    $usd = Currency::factory()->create(['code' => 'USD', 'default' => false]);
    $base = [
        'contract_id' => $this->contracts[0]->id, 'currency_id' => $this->aud->id,
        'priceable_type' => ProductVariant::morphName(), 'priceable_id' => $this->variants[0]->id,
        'min_quantity' => 1, 'price' => 9999,
    ];

    DB::table('lunar_prices')->insert([
        array_replace($base, ['customer_group_id' => null]),
        array_replace($base, ['customer_group_id' => $this->groups[0]->id, 'min_quantity' => 2]),
        array_replace($base, ['customer_group_id' => $this->groups[0]->id, 'currency_id' => $usd->id]),
        array_replace($base, ['customer_group_id' => $this->groups[1]->id]),
        array_replace($base, ['contract_id' => $this->contracts[1]->id, 'customer_group_id' => $this->groups[1]->id, 'price' => 1900]),
        array_replace($base, ['customer_group_id' => $this->groups[0]->id, 'priceable_type' => Product::morphName()]),
    ]);

    inContract($this->contracts[0], fn () => expect($this->catalogue->unitPrice($this->variants[0]->id))->toBeNull());
    inContract($this->contracts[1], fn () => expect($this->catalogue->unitPrice($this->variants[0]->id))->toBe(1900));
});

it('blocks bulk and quiet catalogue writes', function () {
    inContract($this->contracts[0], function () {
        expect(fn () => Price::query()->update(['price' => 1]))->toThrow(LogicException::class)
            ->and(fn () => Price::query()->increment('price'))->toThrow(LogicException::class)
            ->and(fn () => CustomerGroup::query()->insert(['name' => 'Silent']))->toThrow(LogicException::class)
            ->and(fn () => ContractProductVariant::query()->delete())->toThrow(LogicException::class)
            ->and(fn () => $this->prices[0]->updateQuietly(['price' => 1]))->toThrow(LogicException::class)
            ->and($this->catalogue->unitPrice($this->variants[0]->id))->toBe(1200);
    });
});

it('refuses writes through Lunar base Price and CustomerGroup classes, even in the owning contract', function (int $index) {
    $other = 1 - $index;
    $audits = Audit::withoutGlobalScopes()->count();

    inContract($this->contracts[$index], function () use ($index, $other) {
        $foreignPrice = (new Lunar\Models\Price)->forceFill([
            'contract_id' => $this->contracts[$other]->id, 'customer_group_id' => $this->groups[$other]->id,
            'priceable_type' => ProductVariant::morphName(), 'priceable_id' => $this->variants[0]->id,
            'currency_id' => $this->aud->id, 'price' => 1, 'min_quantity' => 1,
        ]);
        $basePrice = (new Lunar\Models\Price)->newFromBuilder($this->prices[$index]->getAttributes());
        $baseGroup = (new Lunar\Models\CustomerGroup)->newFromBuilder($this->groups[$index]->getAttributes());

        expect(fn () => $foreignPrice->save())->toThrow(LogicException::class)
            ->and(fn () => $basePrice->forceFill(['price' => 1])->save())->toThrow(LogicException::class)
            ->and(fn () => $basePrice->delete())->toThrow(LogicException::class)
            ->and(fn () => $baseGroup->forceFill(['name' => 'Renamed'])->save())->toThrow(LogicException::class)
            ->and(fn () => (new Lunar\Models\CustomerGroup)->forceFill(['name' => 'Extra', 'handle' => 'extra'])->save())->toThrow(LogicException::class)
            // Lunar's own lookups hand back our guarded subclasses.
            ->and(Lunar\Models\Price::query()->findOrFail($this->prices[$index]->id))->toBeInstanceOf(Price::class)
            ->and(Lunar\Models\CustomerGroup::query()->findOrFail($this->groups[$index]->id))->toBeInstanceOf(CustomerGroup::class);
    });

    inContract($this->contracts[$other], fn () => expect(Price::query()->count())->toBe(1));
    inContract($this->contracts[$index], fn () => expect($this->catalogue->unitPrice($this->variants[0]->id))->toBe(1200 + $index * 700));
    expect(Audit::withoutGlobalScopes()->count())->toBe($audits);
})->with([0, 1]);

it('shows media assigned to a shared product only where the assigned variant is selected', function () {
    $image = $this->media[0];
    $image->model_id = $this->shared->id;
    $image->save();
    $this->variants[1]->images()->attach($image->id);

    inContract($this->contracts[0], fn () => expect($this->catalogue->media($this->shared->id, $image->id)['id'])->toBe($image->id));
    inContract($this->contracts[1], fn () => expect(fn () => $this->catalogue->media($this->shared->id, $image->id))
        ->toThrow(ModelNotFoundException::class));
});
