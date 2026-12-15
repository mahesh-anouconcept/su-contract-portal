<?php

use App\Enums\ContractStatus;
use App\Exceptions\ContractMismatch;
use App\Lunar\Models\ContractProduct;
use App\Lunar\Models\ContractProductVariant;
use App\Lunar\Models\Media;
use App\Lunar\Models\Price;
use App\Lunar\Models\Product;
use App\Lunar\Models\ProductVariant;
use App\Lunar\Models\StockMovement;
use App\Lunar\Staff\Cents;
use App\Lunar\Staff\ContractCatalogueWrites;
use App\Lunar\Staff\ImageWrites;
use App\Lunar\Staff\ProductWrites;
use App\Lunar\Staff\StockWrites;
use App\Lunar\Staff\VariantWrites;
use App\Models\Audit;
use App\Models\Contract;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Lunar\Models\Collection;
use Lunar\Models\Currency;
use Lunar\Models\Language;
use Lunar\Models\ProductOption;
use Lunar\Models\ProductOptionValue;
use Lunar\Models\ProductType;
use Lunar\Models\TaxClass;

beforeEach(function () {
    Language::factory()->create(['code' => 'en', 'default' => true]);
    Currency::factory()->create(['code' => 'AUD', 'decimal_places' => 2, 'default' => true]);
    TaxClass::factory()->create(['default' => true]);
    $this->type = ProductType::factory()->create();
    $this->contracts = Contract::factory()->count(2)->create();
});

/** Staff holding exactly these permissions, signed in on the staff guard. */
function catalogueStaff(array $permissions): void
{
    signedIn(staffWith($permissions));
}

function productData(array $overrides = []): array
{
    return ['name' => 'Polo shirt', 'description' => 'Cotton polo', 'status' => 'draft', 'product_type_id' => test()->type->id, ...$overrides];
}

/** Audit rows of a media record that changed its display order (conversions also update media rows). */
function orderAudits(Media $media): Illuminate\Support\Collection
{
    return auditsOf($media, 'updated')->filter(fn ($audit) => str_contains($audit->old_values, 'order_column'))->values();
}

function auditsOf(Model $model, ?string $event = null): Illuminate\Support\Collection
{
    return DB::table('audits')->where('auditable_type', $model->getMorphClass())->where('auditable_id', $model->getKey())
        ->when($event, fn ($query) => $query->where('event', $event))->orderBy('id')->get();
}

it('turns dollars into integer cents without floats and refuses anything else', function () {
    expect(Cents::fromDollars('12.50'))->toBe(1250)->and(Cents::fromDollars('0.07'))->toBe(7)->and(Cents::fromDollars('19.9'))->toBe(1990)
        ->and(Cents::fromDollars('3'))->toBe(300)->and(Cents::format(1250))->toBe('$12.50')->and(Cents::format(7))->toBe('$0.07');

    foreach (['', 'abc', '-1', '1.234', '1,000', '12345678'] as $bad) {
        expect(fn () => Cents::fromDollars($bad))->toThrow(InvalidArgumentException::class);
    }
});

describe('products', function () {
    it('creates, edits and archives a product, each audited with before and after values and the staff actor', function () {
        catalogueStaff(['Create:Product', 'Update:Product', 'Delete:Product']);
        $collection = Collection::factory()->create();
        $writes = app(ProductWrites::class);

        $product = $writes->create(productData(['collection_ids' => [$collection->id]]));
        expect($product->translateAttribute('name'))->toBe('Polo shirt')
            ->and(DB::table('lunar_customer_group_product')->count())->toBe(0)
            ->and(auditsOf($product, 'created'))->toHaveCount(1)
            ->and(auditsOf($product, 'collections_changed')->sole()->new_values)->toBe(json_encode(['collection_ids' => [$collection->id]]));

        $writes->update($product, productData(['name' => 'Polo shirt v2', 'status' => 'published', 'collection_ids' => []]));
        $update = auditsOf($product, 'updated')->sole();
        $link = auditsOf($product, 'collections_changed')->last();
        expect($update->old_values)->toContain('draft')->and($update->new_values)->toContain('published')
            ->and($update->user_id)->toBe(Auth::guard('staff')->id())->and($update->contract_id)->toBeNull()
            ->and(json_decode($link->old_values, true))->toBe(['collection_ids' => [$collection->id]])
            ->and(json_decode($link->new_values, true))->toBe(['collection_ids' => []])
            ->and($product->fresh()->translateAttribute('name'))->toBe('Polo shirt v2');

        $writes->archive($product);
        expect(Product::query()->find($product->id))->toBeNull()
            ->and(Product::withTrashed()->find($product->id)->trashed())->toBeTrue()
            ->and(auditsOf($product, 'deleted'))->toHaveCount(1);
    });

    it('allows each product permission to its holder and refuses everyone else', function (string $permission, string $method) {
        $product = (function () {
            catalogueStaff(['Create:Product']);

            return app(ProductWrites::class)->create(productData());
        })();
        $call = fn () => match ($method) {
            'create' => app(ProductWrites::class)->create(productData(['name' => 'Another'])),
            'update' => app(ProductWrites::class)->update($product, productData(['name' => 'Renamed'])),
            'archive' => app(ProductWrites::class)->archive($product),
        };

        $others = array_values(array_diff(['Create:Product', 'Update:Product', 'Delete:Product', 'Update:ProductStock', 'ViewAny:Product'], [$permission]));
        catalogueStaff($others);
        expect($call)->toThrow(AuthorizationException::class);
        catalogueStaff([]);
        expect($call)->toThrow(AuthorizationException::class);
        Auth::guard('staff')->forgetUser();
        expect($call)->toThrow(AuthorizationException::class);

        $deactivated = staffWith([$permission], ['deactivated_at' => now()]);
        signedIn($deactivated);
        expect($call)->toThrow(AuthorizationException::class);

        $noMfa = staffWith([$permission], ['app_authentication_secret' => null]);
        signedIn($noMfa);
        expect($call)->toThrow(AuthorizationException::class)
            ->and(Product::query()->count())->toBe(1)->and($product->fresh()->translateAttribute('name'))->toBe('Polo shirt');

        catalogueStaff([$permission]);
        $call();
        expect(Product::withTrashed()->count())->toBe($method === 'create' ? 2 : 1);
    })->with([['Create:Product', 'create'], ['Update:Product', 'update'], ['Delete:Product', 'archive']]);

    it('refuses a client person and validates every input', function () {
        $world = clientWorld();
        $before = Product::query()->count(); // the world's first publish added one product (G2)
        actAs($world['owner']);
        expect(fn () => app(ProductWrites::class)->create(productData()))->toThrow(AuthorizationException::class);

        catalogueStaff(['Create:Product']);
        foreach ([['name' => ''], ['name' => str_repeat('x', 256)], ['status' => 'hidden'], ['product_type_id' => 999], ['collection_ids' => [999]], ['description' => str_repeat('x', 5001)]] as $bad) {
            expect(fn () => app(ProductWrites::class)->create(productData($bad)))->toThrow(ValidationException::class);
        }
        expect(Product::query()->count())->toBe($before);
    });

    it('changes nothing when the audit cannot be written', function () {
        catalogueStaff(['Create:Product', 'Update:Product', 'Delete:Product']);
        $collection = Collection::factory()->create();
        $product = app(ProductWrites::class)->create(productData());
        $audits = DB::table('audits')->count();

        Audit::creating(fn () => throw new RuntimeException('audit unavailable'));
        expect(fn () => app(ProductWrites::class)->create(productData(['name' => 'Second'])))->toThrow(RuntimeException::class)
            ->and(fn () => app(ProductWrites::class)->update($product, productData(['name' => 'Renamed', 'collection_ids' => [$collection->id]])))->toThrow(RuntimeException::class)
            ->and(fn () => app(ProductWrites::class)->archive($product))->toThrow(RuntimeException::class);

        expect(Product::query()->count())->toBe(1)->and($product->fresh()->translateAttribute('name'))->toBe('Polo shirt')
            ->and($product->collections()->count())->toBe(0)->and(DB::table('audits')->count())->toBe($audits);
    });
});

describe('variants', function () {
    beforeEach(function () {
        catalogueStaff(['Create:Product']);
        $this->product = app(ProductWrites::class)->create(productData());
        $option = ProductOption::factory()->create();
        $this->values = ProductOptionValue::factory()->count(2)->create(['product_option_id' => $option->id]);
    });

    it('creates, edits and archives a variant with its option values, all audited', function () {
        catalogueStaff(['Create:ProductVariant', 'Update:ProductVariant', 'Delete:ProductVariant']);
        $writes = app(VariantWrites::class);

        $variant = $writes->create($this->product, ['sku' => 'POLO-S', 'option_value_ids' => [$this->values[0]->id]]);
        expect($variant->product_id)->toBe($this->product->id)->and(auditsOf($variant, 'created'))->toHaveCount(1)
            ->and(json_decode(auditsOf($variant, 'option_values_changed')->sole()->new_values, true))->toBe(['option_value_ids' => [$this->values[0]->id]]);

        $writes->update($variant, ['sku' => 'POLO-M', 'option_value_ids' => [$this->values[1]->id]]);
        $changed = auditsOf($variant, 'option_values_changed')->last();
        expect($variant->fresh()->sku)->toBe('POLO-M')
            ->and(auditsOf($variant, 'updated')->sole()->old_values)->toContain('POLO-S')
            ->and(json_decode($changed->old_values, true))->toBe(['option_value_ids' => [$this->values[0]->id]])
            ->and(json_decode($changed->new_values, true))->toBe(['option_value_ids' => [$this->values[1]->id]]);

        $writes->archive($variant);
        expect(ProductVariant::query()->find($variant->id))->toBeNull()->and(auditsOf($variant, 'deleted'))->toHaveCount(1);
    });

    it('locks the variant FOR UPDATE when its SKU, a unique column, changes', function () {
        catalogueStaff(['Create:ProductVariant', 'Update:ProductVariant']);
        $variant = app(VariantWrites::class)->create($this->product, ['sku' => 'POLO-S']);
        $locks = [];
        DB::listen(function ($query) use (&$locks): void {
            if (preg_match('/for (no key )?update$/', $query->sql, $wording) === 1 && str_contains($query->sql, 'from "lunar_product_variants"')) {
                $locks[] = $wording[0];
            }
        });

        app(VariantWrites::class)->update($variant, ['sku' => 'POLO-M']);

        expect($locks[0])->toBe('for update');
    });

    it('allows each variant permission to its holder and refuses everyone else', function (string $permission, string $method) {
        catalogueStaff(['Create:ProductVariant']);
        $variant = app(VariantWrites::class)->create($this->product, ['sku' => 'POLO-S']);
        $call = fn () => match ($method) {
            'create' => app(VariantWrites::class)->create($this->product, ['sku' => 'POLO-NEW']),
            'update' => app(VariantWrites::class)->update($variant, ['sku' => 'POLO-EDIT']),
            'archive' => app(VariantWrites::class)->archive($variant),
        };

        catalogueStaff(array_values(array_diff(['Create:ProductVariant', 'Update:ProductVariant', 'Delete:ProductVariant', 'Update:Product', 'Update:ProductStock'], [$permission])));
        expect($call)->toThrow(AuthorizationException::class);
        Auth::guard('staff')->forgetUser();
        expect($call)->toThrow(AuthorizationException::class);
        actAs($world = clientWorld()['owner']);
        expect($call)->toThrow(AuthorizationException::class)->and($variant->fresh()->sku)->toBe('POLO-S');

        catalogueStaff([$permission]);
        $call();
    })->with([['Create:ProductVariant', 'create'], ['Update:ProductVariant', 'update'], ['Delete:ProductVariant', 'archive']]);

    it('refuses a duplicate or empty SKU and an unknown option value, and changes nothing if the audit fails', function () {
        catalogueStaff(['Create:ProductVariant', 'Update:ProductVariant']);
        $writes = app(VariantWrites::class);
        $variant = $writes->create($this->product, ['sku' => 'POLO-S', 'option_value_ids' => [$this->values[0]->id]]);

        expect(fn () => $writes->create($this->product, ['sku' => 'POLO-S']))->toThrow(ValidationException::class)
            ->and(fn () => $writes->create($this->product, ['sku' => '']))->toThrow(ValidationException::class)
            ->and(fn () => $writes->create($this->product, ['sku' => 'X', 'option_value_ids' => [999]]))->toThrow(ValidationException::class);

        Audit::creating(fn () => throw new RuntimeException('audit unavailable'));
        expect(fn () => $writes->update($variant, ['sku' => 'POLO-NEW', 'option_value_ids' => [$this->values[1]->id]]))->toThrow(RuntimeException::class)
            ->and(fn () => $writes->create($this->product, ['sku' => 'POLO-L']))->toThrow(RuntimeException::class);

        expect($variant->fresh()->sku)->toBe('POLO-S')->and($variant->values()->count())->toBe(1)
            ->and(ProductVariant::query()->count())->toBe(1);
    });
});

describe('stock', function () {
    beforeEach(function () {
        $this->variant = ProductVariant::factory()->create()->refresh();
    });

    it('sets the count with a movement row, and audits both', function () {
        catalogueStaff(['Update:ProductStock']);
        $movement = app(StockWrites::class)->set($this->variant, 40, 'Delivery received');

        expect($this->variant->fresh()->stock)->toBe(40)
            ->and($movement->previous_quantity)->toBe(0)->and($movement->new_quantity)->toBe(40)->and($movement->reason)->toBe('Delivery received')
            ->and($movement->staff_id)->toBe(Auth::guard('staff')->id())
            ->and(auditsOf($this->variant, 'updated')->sole()->new_values)->toContain('40')
            ->and(auditsOf($movement, 'created'))->toHaveCount(1);

        app(StockWrites::class)->set($this->variant->fresh(), 35, 'Damaged in store');
        expect(StockMovement::query()->orderBy('id')->get()->map(fn ($m) => [$m->previous_quantity, $m->new_quantity])->all())->toBe([[0, 40], [40, 35]]);
    });

    it('refuses everyone without the permission, a negative or silly count and a missing reason', function () {
        foreach ([['Update:ProductVariant', 'Update:Product'], []] as $permissions) {
            catalogueStaff($permissions);
            expect(fn () => app(StockWrites::class)->set($this->variant, 5, 'Because'))->toThrow(AuthorizationException::class);
        }
        actAs(clientWorld()['owner']);
        expect(fn () => app(StockWrites::class)->set($this->variant, 5, 'Because'))->toThrow(AuthorizationException::class);

        catalogueStaff(['Update:ProductStock']);
        foreach ([[-1, 'Because'], ['abc', 'Because'], [1_000_001, 'Because'], [5, ''], [5, 'ab'], [5, str_repeat('x', 201)]] as [$quantity, $reason]) {
            expect(fn () => app(StockWrites::class)->set($this->variant, $quantity, $reason))->toThrow(ValidationException::class);
        }
        expect($this->variant->fresh()->stock)->toBe(0)->and(StockMovement::query()->count())->toBe(0);
    });

    it('changes nothing when the movement or the audit cannot be written', function () {
        catalogueStaff(['Update:ProductStock']);
        Audit::creating(fn () => throw new RuntimeException('audit unavailable'));

        expect(fn () => app(StockWrites::class)->set($this->variant, 9, 'Recount'))->toThrow(RuntimeException::class)
            ->and($this->variant->fresh()->stock)->toBe(0)->and(StockMovement::query()->count())->toBe(0);
    });
});

describe('images', function () {
    beforeEach(function () {
        Storage::fake('local');
        catalogueStaff(['Create:Product']);
        $this->product = app(ProductWrites::class)->create(productData());
        $this->other = app(ProductWrites::class)->create(productData(['name' => 'Other']));
    });

    it('uploads to the private disk, reorders and deletes, each write audited', function () {
        catalogueStaff(['Create:ProductImage', 'Update:ProductImage', 'Delete:ProductImage']);
        $writes = app(ImageWrites::class);

        $a = $writes->upload($this->product, UploadedFile::fake()->image('front.png', 40, 40));
        $b = $writes->upload($this->product, UploadedFile::fake()->image('back.jpg', 40, 40));
        expect($a->disk)->toBe('local')->and(Storage::disk('local')->exists($a->getPathRelativeToRoot()))->toBeTrue()
            ->and($a->name)->toBe('front')->and(auditsOf($a, 'created'))->toHaveCount(1);

        $writes->reorder($this->product, [$b->id, $a->id]);
        expect($writes->images($this->product)->pluck('id')->all())->toBe([$b->id, $a->id])
            ->and(orderAudits($a))->toHaveCount(1)->and(orderAudits($b))->toHaveCount(1)
            ->and(json_decode(orderAudits($a)->sole()->old_values, true)['order_column'])->toBe(1);

        $writes->delete($this->product, $a->id);
        expect(Media::query()->find($a->id))->toBeNull()->and(auditsOf($a, 'deleted'))->toHaveCount(1)
            ->and(Storage::disk('local')->exists($a->getPathRelativeToRoot()))->toBeFalse();
    });

    it('allows each image permission to its holder and refuses everyone else', function (string $permission, string $method) {
        catalogueStaff(['Create:ProductImage']);
        $image = app(ImageWrites::class)->upload($this->product, UploadedFile::fake()->image('a.png'));
        $second = app(ImageWrites::class)->upload($this->product, UploadedFile::fake()->image('b.png'));
        $call = fn () => match ($method) {
            'create' => app(ImageWrites::class)->upload($this->product, UploadedFile::fake()->image('c.png')),
            'update' => app(ImageWrites::class)->reorder($this->product, [$second->id, $image->id]),
            'delete' => app(ImageWrites::class)->delete($this->product, $image->id),
        };

        catalogueStaff(array_values(array_diff(['Create:ProductImage', 'Update:ProductImage', 'Delete:ProductImage', 'Update:Product'], [$permission])));
        expect($call)->toThrow(AuthorizationException::class);
        actAs(clientWorld()['owner']);
        expect($call)->toThrow(AuthorizationException::class)
            ->and(Media::query()->count())->toBe(2)->and(orderAudits($image))->toHaveCount(0);

        catalogueStaff([$permission]);
        $call();
    })->with([['Create:ProductImage', 'create'], ['Update:ProductImage', 'update'], ['Delete:ProductImage', 'delete']]);

    it('refuses scripts, vector images, other types and oversized files', function () {
        catalogueStaff(['Create:ProductImage']);

        foreach ([
            UploadedFile::fake()->create('shell.php', 1, 'application/x-php'),
            UploadedFile::fake()->createWithContent('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'),
            UploadedFile::fake()->create('notes.txt', 1, 'text/plain'),
            UploadedFile::fake()->create('fake.png', 1, 'text/html'),
            UploadedFile::fake()->image('huge.png')->size(ImageWrites::MAX_KILOBYTES + 1),
        ] as $file) {
            expect(fn () => app(ImageWrites::class)->upload($this->product, $file))->toThrow(ValidationException::class);
        }

        expect(Media::query()->count())->toBe(0)->and(Storage::disk('local')->allFiles())->toBe([]);
    });

    it('never touches another product\'s image, and refuses a partial or foreign order', function () {
        catalogueStaff(['Create:ProductImage', 'Update:ProductImage', 'Delete:ProductImage']);
        $writes = app(ImageWrites::class);
        $mine = $writes->upload($this->product, UploadedFile::fake()->image('a.png'));
        $mine2 = $writes->upload($this->product, UploadedFile::fake()->image('b.png'));
        $theirs = $writes->upload($this->other, UploadedFile::fake()->image('c.png'));

        expect(fn () => $writes->delete($this->product, $theirs->id))->toThrow(ModelNotFoundException::class)
            ->and(fn () => $writes->reorder($this->product, [$mine->id, $theirs->id]))->toThrow(ValidationException::class)
            ->and(fn () => $writes->reorder($this->product, [$mine->id]))->toThrow(ValidationException::class)
            ->and(Media::query()->count())->toBe(3);
    });

    it('changes nothing when the audit cannot be written', function () {
        catalogueStaff(['Create:ProductImage', 'Update:ProductImage', 'Delete:ProductImage']);
        $writes = app(ImageWrites::class);
        $a = $writes->upload($this->product, UploadedFile::fake()->image('a.png'));
        $b = $writes->upload($this->product, UploadedFile::fake()->image('b.png'));

        Audit::creating(fn () => throw new RuntimeException('audit unavailable'));
        expect(fn () => $writes->reorder($this->product, [$b->id, $a->id]))->toThrow(RuntimeException::class)
            ->and(fn () => $writes->delete($this->product, $a->id))->toThrow(RuntimeException::class)
            ->and(fn () => $writes->upload($this->product, UploadedFile::fake()->image('c.png')))->toThrow(RuntimeException::class)
            ->and($writes->images($this->product)->pluck('id')->all())->toBe([$a->id, $b->id])
            ->and(Media::query()->count())->toBe(2);
    });
});

describe('contract products and prices', function () {
    beforeEach(function () {
        $this->products = Product::factory()->count(2)->create(['status' => 'published']);
        $this->variants = [
            ProductVariant::factory()->for($this->products[0], 'product')->create(['sku' => 'A-1'])->refresh(),
            ProductVariant::factory()->for($this->products[0], 'product')->create(['sku' => 'A-2'])->refresh(),
            ProductVariant::factory()->for($this->products[1], 'product')->create(['sku' => 'B-1'])->refresh(),
        ];
        [$this->a, $this->b] = [$this->contracts[0], $this->contracts[1]];
        $this->writes = fn (): ContractCatalogueWrites => app(ContractCatalogueWrites::class);
    });

    it('chooses products and variants, and sets a price with a reason, all audited and scoped to the contract', function () {
        catalogueStaff(['Update:ContractProduct', 'Update:ContractPrice', 'ViewAny:ContractCatalogue']);
        ($this->writes)()->setProducts($this->a, [$this->products[0]->id]);
        ($this->writes)()->setVariants($this->a, $this->products[0], [$this->variants[0]->id]);
        $first = ($this->writes)()->setPrice($this->a, $this->variants[0], 1250, 'Contract signed');
        $second = ($this->writes)()->setPrice($this->a, $this->variants[0], '1400', 'Annual review');

        expect($first->is($second))->toBeTrue()->and(($this->writes)()->currentPrice($this->a, $this->variants[0]))->toBe(1400)
            ->and(($this->writes)()->currentPrice($this->b, $this->variants[0]))->toBeNull();

        $audits = DB::table('audits')->where('auditable_type', $first->getMorphClass())->where('auditable_id', $first->id)->orderBy('id')->get();
        expect($audits->pluck('event')->all())->toBe(['created', 'updated'])
            ->and($audits->pluck('contract_id')->unique()->all())->toBe([$this->a->id])
            ->and($audits[1]->tags)->toBe('reason: Annual review')->and($audits[0]->tags)->toBe('reason: Contract signed')
            ->and(json_decode($audits[1]->old_values, true)['price'])->toBe(1250)->and(json_decode($audits[1]->new_values, true)['price'])->toBe(1400)
            ->and($audits[1]->user_id)->toBe(Auth::guard('staff')->id());

        $rows = DB::table('audits')->whereIn('auditable_type', [ContractProduct::class, ContractProductVariant::class])->pluck('contract_id')->unique()->all();
        expect($rows)->toBe([$this->a->id]);
        inContract($this->b, fn () => expect(ContractProduct::query()->count())->toBe(0)->and(Price::query()->count())->toBe(0));
    });

    it('removes a product with its variants and prices, each an audited delete', function () {
        catalogueStaff(['Update:ContractProduct', 'Update:ContractPrice']);
        ($this->writes)()->setProducts($this->a, [$this->products[0]->id, $this->products[1]->id]);
        ($this->writes)()->setVariants($this->a, $this->products[0], [$this->variants[0]->id, $this->variants[1]->id]);
        ($this->writes)()->setPrice($this->a, $this->variants[0], 1000, 'Initial');

        ($this->writes)()->setProducts($this->a, [$this->products[1]->id]);

        inContract($this->a, fn () => expect(ContractProduct::query()->pluck('product_id')->all())->toBe([$this->products[1]->id])
            ->and(ContractProductVariant::query()->count())->toBe(0)->and(Price::query()->count())->toBe(0));
        expect(DB::table('audits')->where('event', 'deleted')->whereIn('auditable_type', ['price', ContractProductVariant::class, ContractProduct::class])->count())->toBe(4);

        ($this->writes)()->setProducts($this->a, []);
        inContract($this->a, fn () => expect(ContractProduct::query()->count())->toBe(0));
    });

    it('allows each contract permission to its holder and refuses everyone else, in both directions', function (string $permission, string $method) {
        catalogueStaff(['Update:ContractProduct', 'Update:ContractPrice']);
        ($this->writes)()->setProducts($this->a, [$this->products[0]->id]);
        ($this->writes)()->setVariants($this->a, $this->products[0], [$this->variants[0]->id]);
        $call = fn () => match ($method) {
            'products' => ($this->writes)()->setProducts($this->a, [$this->products[0]->id, $this->products[1]->id]),
            'variants' => ($this->writes)()->setVariants($this->a, $this->products[0], [$this->variants[0]->id, $this->variants[1]->id]),
            'price' => ($this->writes)()->setPrice($this->a, $this->variants[0], 999, 'Because'),
            'read' => ($this->writes)()->currentPrice($this->a, $this->variants[0]),
        };

        catalogueStaff(array_values(array_diff(['Update:ContractProduct', 'Update:ContractPrice', 'ViewAny:ContractCatalogue', 'Update:Product', 'Update:ProductStock'], [$permission, ...($method === 'variants' ? ['Update:ContractProduct'] : [])])));
        expect($call)->toThrow(AuthorizationException::class);
        catalogueStaff([]);
        expect($call)->toThrow(AuthorizationException::class);
        actAs(clientWorld()['owner']);
        expect($call)->toThrow(AuthorizationException::class);
        Auth::guard('staff')->forgetUser();
        expect($call)->toThrow(AuthorizationException::class);

        inContract($this->a, fn () => expect(ContractProduct::query()->count())->toBe(1)->and(ContractProductVariant::query()->count())->toBe(1)->and(Price::query()->count())->toBe(0));

        catalogueStaff([$permission]);
        $call();
    })->with([
        ['Update:ContractProduct', 'products'], ['Update:ContractProduct', 'variants'],
        ['Update:ContractPrice', 'price'], ['ViewAny:ContractCatalogue', 'read'],
    ]);

    it('refuses to price or select across contracts, in both directions (two-client)', function (int $index) {
        $mine = $this->contracts[$index];
        $theirs = $this->contracts[1 - $index];
        catalogueStaff(['Update:ContractProduct', 'Update:ContractPrice', 'ViewAny:ContractCatalogue']);
        ($this->writes)()->setProducts($theirs, [$this->products[0]->id]);
        ($this->writes)()->setVariants($theirs, $this->products[0], [$this->variants[0]->id]);
        ($this->writes)()->setPrice($theirs, $this->variants[0], 1200, 'Theirs');
        ($this->writes)()->setProducts($mine, [$this->products[1]->id]);
        ($this->writes)()->setVariants($mine, $this->products[1], [$this->variants[2]->id]);

        // The contract's own context cannot price a variant, or select a variant of a product, that it does not sell.
        expect(fn () => ($this->writes)()->setPrice($mine, $this->variants[0], 1, 'Cross'))->toThrow(ContractMismatch::class)
            ->and(fn () => ($this->writes)()->setPrice($mine, $this->variants[1], 1, 'Cross'))->toThrow(ContractMismatch::class)
            ->and(fn () => ($this->writes)()->setVariants($mine, $this->products[0], [$this->variants[0]->id]))->toThrow(ContractMismatch::class)
            ->and(fn () => ($this->writes)()->setVariants($mine, $this->products[1], [$this->variants[0]->id]))->toThrow(ContractMismatch::class)
            ->and(($this->writes)()->currentPrice($mine, $this->variants[0]))->toBeNull()
            ->and(($this->writes)()->currentPrice($theirs, $this->variants[0]))->toBe(1200);

        // Another contract's rows cannot be loaded, changed or deleted from inside this one.
        $foreign = inContract($theirs, fn () => [ContractProduct::query()->sole(), ContractProductVariant::query()->sole(), Price::query()->sole()]);
        inContract($mine, function () use ($foreign) {
            foreach ($foreign as $row) {
                expect(fn () => $row->save())->toThrow(ContractMismatch::class)->and(fn () => $row->delete())->toThrow(ContractMismatch::class)
                    ->and($row::query()->find($row->id))->toBeNull();
            }
        });
        inContract($theirs, fn () => expect(Price::query()->sole()->getRawOriginal('price'))->toBe(1200)->and(ContractProduct::query()->count())->toBe(1));
    })->with([0, 1]);

    it('validates prices and ids, and refuses an archived contract', function () {
        catalogueStaff(['Update:ContractProduct', 'Update:ContractPrice']);
        ($this->writes)()->setProducts($this->a, [$this->products[0]->id]);
        ($this->writes)()->setVariants($this->a, $this->products[0], [$this->variants[0]->id]);

        foreach ([[0, 'Reason'], [-5, 'Reason'], ['12.50', 'Reason'], ['x', 'Reason'], [ContractCatalogueWrites::MAX_PRICE_CENTS + 1, 'Reason'], [100, ''], [100, 'no']] as [$cents, $reason]) {
            expect(fn () => ($this->writes)()->setPrice($this->a, $this->variants[0], $cents, $reason))->toThrow(ValidationException::class);
        }
        expect(fn () => ($this->writes)()->setProducts($this->a, [999]))->toThrow(ValidationException::class)
            ->and(fn () => ($this->writes)()->setVariants($this->a, $this->products[0], ['x']))->toThrow(ValidationException::class);

        $this->a->update(['status' => ContractStatus::Archived]);
        expect(fn () => ($this->writes)()->setProducts($this->a, []))->toThrow(ModelNotFoundException::class);
        inContract($this->a, fn () => expect(Price::query()->count())->toBe(0)->and(ContractProduct::query()->count())->toBe(1));
    });

    it('prices a draft product (before it is published) and keeps one price per variant', function () {
        $this->products[0]->update(['status' => 'draft']);
        catalogueStaff(['Update:ContractProduct', 'Update:ContractPrice']);
        ($this->writes)()->setProducts($this->a, [$this->products[0]->id]);
        ($this->writes)()->setVariants($this->a, $this->products[0], [$this->variants[0]->id]);
        ($this->writes)()->setPrice($this->a, $this->variants[0], 500, 'First');
        ($this->writes)()->setPrice($this->a, $this->variants[0], 600, 'Second');

        inContract($this->a, fn () => expect(Price::query()->count())->toBe(1));
    });

    it('changes nothing when an audit cannot be written', function () {
        catalogueStaff(['Update:ContractProduct', 'Update:ContractPrice']);
        ($this->writes)()->setProducts($this->a, [$this->products[0]->id]);
        ($this->writes)()->setVariants($this->a, $this->products[0], [$this->variants[0]->id]);
        ($this->writes)()->setPrice($this->a, $this->variants[0], 1000, 'Initial');

        Audit::creating(fn () => throw new RuntimeException('audit unavailable'));
        expect(fn () => ($this->writes)()->setPrice($this->a, $this->variants[0], 2000, 'Change'))->toThrow(RuntimeException::class)
            ->and(fn () => ($this->writes)()->setProducts($this->a, [$this->products[1]->id]))->toThrow(RuntimeException::class)
            ->and(fn () => ($this->writes)()->setVariants($this->a, $this->products[0], [$this->variants[0]->id, $this->variants[1]->id]))->toThrow(RuntimeException::class);

        inContract($this->a, fn () => expect(Price::query()->sole()->getRawOriginal('price'))->toBe(1000)
            ->and(ContractProduct::query()->pluck('product_id')->all())->toBe([$this->products[0]->id])
            ->and(ContractProductVariant::query()->count())->toBe(1));
    });
});

it('refuses writes to staff catalogue models made through the unaudited base classes', function () {
    foreach ([Lunar\Models\Product::class, Lunar\Models\ProductVariant::class, Spatie\MediaLibrary\MediaCollections\Models\Media::class] as $base) {
        expect(fn () => (new $base)->forceFill(['name' => 'x'])->save())->toThrow(LogicException::class);
    }
});

describe('review fixes', function () {
    beforeEach(function () {
        $this->products = Product::factory()->count(2)->create(['status' => 'published']);
        $this->variants = [
            ProductVariant::factory()->for($this->products[0], 'product')->create(['sku' => 'R-1'])->refresh(),
            ProductVariant::factory()->for($this->products[0], 'product')->create(['sku' => 'R-2'])->refresh(),
        ];
        $this->a = $this->contracts[0];
        $this->writes = fn (): ContractCatalogueWrites => app(ContractCatalogueWrites::class);
    });

    it('refuses a save from a stale list, so two staff editing at once never delete each other\'s work', function () {
        catalogueStaff(['Update:ContractProduct', 'ViewAny:ContractCatalogue']);
        ($this->writes)()->setProducts($this->a, [$this->products[0]->id]);
        $seenByBoth = [$this->products[0]->id];

        // The first person adds product 2 and saves.
        ($this->writes)()->setProducts($this->a, [$this->products[0]->id, $this->products[1]->id], $seenByBoth);

        // The second person, still on the old list, saves: refused, nothing removed.
        expect(fn () => ($this->writes)()->setProducts($this->a, [], $seenByBoth))
            ->toThrow(ValidationException::class, 'This list changed since you opened it. Reload');
        inContract($this->a, fn () => expect(ContractProduct::query()->count())->toBe(2));

        $loaded = [$this->variants[0]->id];
        ($this->writes)()->setVariants($this->a, $this->products[0], [$this->variants[0]->id]);
        ($this->writes)()->setVariants($this->a, $this->products[0], [$this->variants[0]->id, $this->variants[1]->id], $loaded);
        expect(fn () => ($this->writes)()->setVariants($this->a, $this->products[0], [], $loaded))->toThrow(ValidationException::class, 'Reload');
    });

    it('adds or removes one variant without touching the others', function () {
        catalogueStaff(['Update:ContractProduct']);
        ($this->writes)()->setProducts($this->a, [$this->products[0]->id]);
        ($this->writes)()->changeVariant($this->a, $this->variants[0], true);
        ($this->writes)()->changeVariant($this->a, $this->variants[1], true);
        ($this->writes)()->changeVariant($this->a, $this->variants[0], false);
        ($this->writes)()->changeVariant($this->a, $this->variants[0], false);

        inContract($this->a, fn () => expect(ContractProductVariant::query()->pluck('product_variant_id')->all())->toBe([$this->variants[1]->id]));
        catalogueStaff([]);
        expect(fn () => ($this->writes)()->changeVariant($this->a, $this->variants[1], false))->toThrow(AuthorizationException::class);
    });

    it('leaves archived products out of the overview and the wanted list, so they never block saving', function () {
        catalogueStaff(['Update:ContractProduct', 'ViewAny:ContractCatalogue', 'Delete:Product']);
        ($this->writes)()->setProducts($this->a, [$this->products[0]->id, $this->products[1]->id]);
        app(ProductWrites::class)->archive($this->products[1]);

        $overview = ($this->writes)()->overview($this->a);
        expect($overview['products'])->toBe([$this->products[0]->id]);

        ($this->writes)()->setProducts($this->a, [$this->products[0]->id, $this->products[1]->id], $overview['products']);
        ($this->writes)()->setProducts($this->a, [$this->products[0]->id], $overview['products']);
        inContract($this->a, fn () => expect(ContractProduct::query()->pluck('product_id')->sort()->values()->all())->toBe([$this->products[0]->id, $this->products[1]->id]));
        expect(fn () => ($this->writes)()->setProducts($this->a, [999], $overview['products']))->toThrow(ValidationException::class);
    });

    it('keeps stock movements as a permanent record, and records a movement for any stock change', function () {
        catalogueStaff(['Update:ProductStock']);
        $movement = app(StockWrites::class)->set($this->variants[0], 7, 'Count');

        $movement->reason = 'Edited';
        expect(fn () => $movement->save())->toThrow(LogicException::class)
            ->and(fn () => $movement->delete())->toThrow(LogicException::class)
            ->and(StockMovement::query()->sole()->reason)->toBe('Count');

        // A stock change made outside StockWrites still leaves a movement row.
        $variant = ProductVariant::query()->findOrFail($this->variants[1]->id);
        $variant->update(['stock' => 4]);
        $other = StockMovement::query()->where('product_variant_id', $variant->id)->sole();
        expect([$other->previous_quantity, $other->new_quantity])->toBe([0, 4])->and(StockMovement::query()->count())->toBe(2);
    });

    it('revokes update and delete on stock movements from the app database role', function () {
        $role = config('audit.app_role');
        if (! is_string($role) || $role === '') {
            $this->markTestSkipped('audit.app_role is not set.');
        }

        expect(DB::scalar('select has_table_privilege(?, ?, ?)', [$role, 'stock_movements', 'UPDATE']))->toBeFalse()
            ->and(DB::scalar('select has_table_privilege(?, ?, ?)', [$role, 'stock_movements', 'DELETE']))->toBeFalse();
    });
});

describe('re-adding removed contract products and variants', function () {
    beforeEach(function () {
        $this->products = Product::factory()->count(2)->create(['status' => 'published']);
        $this->variants = [
            ProductVariant::factory()->for($this->products[0], 'product')->create(['sku' => 'R-1'])->refresh(),
            ProductVariant::factory()->for($this->products[0], 'product')->create(['sku' => 'R-2'])->refresh(),
        ];
        [$this->a, $this->b] = [$this->contracts[0], $this->contracts[1]];
        $this->writes = fn (): ContractCatalogueWrites => app(ContractCatalogueWrites::class);
        catalogueStaff(['Update:ContractProduct', 'Update:ContractPrice', 'ViewAny:ContractCatalogue']);
    });

    it('restores a removed product instead of inserting a duplicate, and audits it', function () {
        ($this->writes)()->setProducts($this->a, [$this->products[0]->id]);
        ($this->writes)()->setProducts($this->a, []);
        ($this->writes)()->setProducts($this->a, [$this->products[0]->id]);

        $rows = inContract($this->a, fn () => ContractProduct::withTrashed()->get());
        expect($rows)->toHaveCount(1)->and($rows[0]->trashed())->toBeFalse()
            ->and(auditsOf($rows[0], 'restored'))->toHaveCount(1);
    });

    it('restores a removed variant and leaves it without a price until one is set', function () {
        ($this->writes)()->setProducts($this->a, [$this->products[0]->id]);
        ($this->writes)()->setVariants($this->a, $this->products[0], [$this->variants[0]->id]);
        ($this->writes)()->setPrice($this->a, $this->variants[0], 1250, 'Contract signed');
        ($this->writes)()->changeVariant($this->a, $this->variants[0], false);
        ($this->writes)()->changeVariant($this->a, $this->variants[0], true);

        $rows = inContract($this->a, fn () => ContractProductVariant::withTrashed()->get());
        expect($rows)->toHaveCount(1)->and($rows[0]->trashed())->toBeFalse()
            ->and(auditsOf($rows[0], 'restored'))->toHaveCount(1)
            ->and(($this->writes)()->currentPrice($this->a, $this->variants[0]))->toBeNull();

        ($this->writes)()->setPrice($this->a, $this->variants[0], 1500, 'Re-added');
        expect(($this->writes)()->currentPrice($this->a, $this->variants[0]))->toBe(1500);

        ($this->writes)()->setVariants($this->a, $this->products[0], []);
        ($this->writes)()->setVariants($this->a, $this->products[0], [$this->variants[0]->id]);
        inContract($this->a, fn () => expect(ContractProductVariant::withTrashed()->count())->toBe(1));
    });

    it('restores a product and its variants when the whole product is removed and re-added', function () {
        ($this->writes)()->setProducts($this->a, [$this->products[0]->id]);
        ($this->writes)()->setVariants($this->a, $this->products[0], [$this->variants[0]->id]);
        ($this->writes)()->setProducts($this->a, []);
        ($this->writes)()->setProducts($this->a, [$this->products[0]->id]);
        ($this->writes)()->setVariants($this->a, $this->products[0], [$this->variants[0]->id]);

        inContract($this->a, fn () => expect(ContractProduct::withTrashed()->count())->toBe(1)->and(ContractProductVariant::withTrashed()->count())->toBe(1)
            ->and(ContractProductVariant::query()->count())->toBe(1));
    });

    it('never touches another contract\'s removed rows, and the recycle bin restore still works', function () {
        foreach ([$this->b, $this->a] as $contract) {
            ($this->writes)()->setProducts($contract, [$this->products[0]->id]);
            ($this->writes)()->setVariants($contract, $this->products[0], [$this->variants[0]->id]);
        }
        ($this->writes)()->setProducts($this->b, []);
        ($this->writes)()->setProducts($this->a, []);
        ($this->writes)()->setProducts($this->a, [$this->products[0]->id]);
        ($this->writes)()->setVariants($this->a, $this->products[0], [$this->variants[0]->id]);

        inContract($this->a, fn () => expect(ContractProduct::withTrashed()->count())->toBe(1));
        inContract($this->b, function () {
            expect(ContractProduct::withTrashed()->sole()->trashed())->toBeTrue()
                ->and(ContractProductVariant::withTrashed()->sole()->trashed())->toBeTrue();

            ContractProduct::withTrashed()->sole()->restore();
            expect(ContractProduct::withTrashed()->count())->toBe(1)->and(ContractProduct::query()->count())->toBe(1);
        });
    });
});
