<?php

use App\Lunar\GlobalCatalogueWriter;
use App\Models\Audit;
use App\Models\Contract;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Lunar\Admin\Models\Staff;
use Lunar\Models\Language;
use Lunar\Models\Product;

it('requires an explicitly authorized staff actor', function (string $identity) {
    if ($identity === 'client') {
        $this->actingAs(User::factory()->create(), 'web');
    }
    if ($identity === 'staff') {
        $this->actingAs(Staff::factory()->create(['admin' => true]), 'staff');
    }

    expect(fn () => app(GlobalCatalogueWriter::class)->save(new Product))->toThrow(AuthorizationException::class)
        ->and(Product::count())->toBe(0);
})->with(['guest', 'client', 'staff']);

it('audits global product creation and updates atomically without syncing customer-group pivots', function () {
    $staff = Staff::factory()->create();
    $this->actingAs($staff, 'staff');
    Gate::define('write-lunar-catalogue', fn (Staff $actor, Product $record): bool => $actor->is($staff));
    Language::factory()->create(['code' => 'en', 'default' => true]);
    Contract::factory()->create();

    $product = Product::factory()->make(['status' => 'draft']);
    $writer = app(GlobalCatalogueWriter::class);
    $writer->save($product);
    $product->status = 'published';
    $writer->save($product);

    $audit = DB::table('audits')->where('auditable_type', $product->getMorphClass())
        ->where('auditable_id', $product->id)->where('event', 'updated')->sole();
    expect($audit->contract_id)->toBeNull()
        ->and($audit->user_id)->toBe($staff->id)
        ->and($audit->user_type)->toBe($staff->getMorphClass())
        ->and(json_decode($audit->old_values, true)['status'])->toBe('draft')
        ->and(json_decode($audit->new_values, true)['status'])->toBe('published')
        ->and(DB::table('lunar_customer_group_product')->count())->toBe(0);

    Audit::creating(fn () => throw new RuntimeException('audit unavailable'));
    $product->status = 'draft';
    expect(fn () => $writer->save($product))->toThrow(RuntimeException::class, 'audit unavailable')
        ->and(Product::findOrFail($product->id)->status)->toBe('published')
        ->and(Artisan::call('audit:verify'))->toBe(0);
});
