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
use Lunar\Models\ProductOption;

it('requires an explicitly authorized staff actor', function (string $identity) {
    if ($identity === 'client') {
        $this->actingAs(User::factory()->create(), 'web');
    }
    if ($identity === 'staff') {
        $this->actingAs(staffWith(['ViewAny:Product', 'Create:ProductOption']), 'staff');
    }

    expect(fn () => app(GlobalCatalogueWriter::class)->save(new ProductOption))->toThrow(AuthorizationException::class)
        ->and(ProductOption::count())->toBe(0);
})->with(['guest', 'client', 'staff']);

it('audits global product option creation and updates atomically', function () {
    $staff = Staff::factory()->create();
    $this->actingAs($staff, 'staff');
    Gate::define('write-lunar-catalogue', fn (Staff $actor, ProductOption $record): bool => $actor->is($staff));
    Language::factory()->create(['code' => 'en', 'default' => true]);
    Contract::factory()->create();

    $product = ProductOption::factory()->make(['handle' => 'draft']);
    $writer = app(GlobalCatalogueWriter::class);
    $writer->save($product);
    $product->handle = 'published';
    $writer->save($product);

    $audit = DB::table('audits')->where('auditable_type', $product->getMorphClass())
        ->where('auditable_id', $product->id)->where('event', 'updated')->sole();
    expect($audit->contract_id)->toBeNull()
        ->and($audit->user_id)->toBe($staff->id)
        ->and($audit->user_type)->toBe($staff->getMorphClass())
        ->and(json_decode($audit->old_values, true)['handle'])->toBe('draft')
        ->and(json_decode($audit->new_values, true)['handle'])->toBe('published');

    Audit::creating(fn () => throw new RuntimeException('audit unavailable'));
    $product->handle = 'draft';
    expect(fn () => $writer->save($product))->toThrow(RuntimeException::class, 'audit unavailable')
        ->and(ProductOption::findOrFail($product->id)->handle)->toBe('published')
        ->and(Artisan::call('audit:verify'))->toBe(0);
});
