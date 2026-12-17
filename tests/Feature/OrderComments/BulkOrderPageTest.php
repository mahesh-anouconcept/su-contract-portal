<?php

use App\Allowances\Allowances;
use App\Auth\ClientPermissions as P;
use App\Comments\OrderComments;
use App\Enums\CommentAudience;
use App\Enums\OrderState;
use App\Filament\Staff\Pages\OrderBatchRecord;
use App\Filament\Staff\Pages\OrderPackingSlip;
use App\Models\OrderComment;
use App\Models\OrderDetail;
use App\Orders\BulkOrders;
use App\Orders\OrderApprovals;
use Illuminate\Support\Str;
use Livewire\Livewire;

/** One bulk order of two people (the east admin places it for themselves and a colleague) in a fresh world. @return array<string, mixed> */
function bulkWorld(string $mode = 'su'): array
{
    $w = shopWorld(approvals: ['mode' => $mode], legacy: true);
    giveAddress($w['east'], subAgent: true);
    giveAddress($w['west'], subAgent: true);
    grantClientPermissions($w['branchAdminRole'], [P::ORDER_FOR_OTHERS, P::VIEW_ORDERS]);
    usePanel('lunar');
    $two = clientMember($w['east'], $w['userRole']);
    app(Allowances::class)->start($two);
    actAs($w['eastAdmin']);
    $rows = array_map(fn ($wearer): array => ['wearer_id' => $wearer->id, 'items' => [['variant_id' => $w['tops']->id, 'quantity' => 1]]], [$w['eastUser'], $two]);
    $results = app(BulkOrders::class)->place($rows, [], (string) Str::uuid());
    $w['orders'] = OrderDetail::query()->whereIn('order_id', array_column($results, 'order_id'))->orderBy('order_id')->get();
    $w['batchId'] = $w['orders']->first()->order_batch_id;

    return $w;
}

it('shows the bulk order to staff with the people, totals, approval and the shared thread only', function () {
    $w = bulkWorld();
    $staff = commentStaff();
    app(OrderComments::class)->postAsStaff($w['orders']->first(), $staff, CommentAudience::Internal, 'Whole batch note', onBatch: true);
    app(OrderComments::class)->postAsStaff($w['orders']->first(), $staff, CommentAudience::Internal, 'One order only note');

    Livewire::withQueryParams(['batch' => $w['batchId']])->test(OrderBatchRecord::class)
        ->assertSuccessful()
        ->assertSee('Bulk order #'.$w['batchId'])
        ->assertSee('People in this order · 2')
        ->assertSee($w['eastUser']->user->name)
        ->assertSee('Order total')
        ->assertSee('Whole batch note')
        ->assertDontSee('One order only note');
});

it('posts to the whole bulk order from the page, whatever the browser sends', function () {
    $w = bulkWorld();
    commentStaff();

    Livewire::withQueryParams(['batch' => $w['batchId']])->test(OrderBatchRecord::class)
        ->set('commentOnBatch', false)->set('commentAudience', 'person_and_admins')->set('commentBody', 'Hello everyone')
        ->call('postComment');

    $comment = OrderComment::query()->where('body', 'Hello everyone')->sole();
    expect($comment->order_id)->toBeNull()->and($comment->order_batch_id)->toBe($w['batchId']);
});

it('approves every order waiting in the bulk order, each through the approval service', function () {
    $w = bulkWorld();
    commentStaff([OrderApprovals::APPROVE_PERMISSION]);
    expect($w['orders']->every(fn ($order) => $order->fresh()->state === OrderState::AwaitingApproval))->toBeTrue();

    Livewire::withQueryParams(['batch' => $w['batchId']])->test(OrderBatchRecord::class)
        ->assertSee('Awaiting Southern Uniforms approval')
        ->callAction('approveAll');

    expect($w['orders']->every(fn ($order) => $order->fresh()->state !== OrderState::AwaitingApproval))->toBeTrue();
});

it('refuses staff without the orders desk permission, and offers no approve without the approve permission', function () {
    $w = bulkWorld();
    signedIn(staffWith(['Comment:Order']));

    Livewire::withQueryParams(['batch' => $w['batchId']])->test(OrderBatchRecord::class)->assertStatus(403);

    commentStaff();
    Livewire::withQueryParams(['batch' => $w['batchId']])->test(OrderBatchRecord::class)->assertActionHidden('approveAll');
});

it('gives a 404 for another contract\'s bulk order by id, on the page, its comments and its packing slips', function () {
    $a = bulkWorld();
    $b = bulkWorld();
    commentStaff(contracts: [$b['contract']]);

    foreach ([OrderBatchRecord::class, OrderPackingSlip::class] as $page) {
        Livewire::withQueryParams(['batch' => $a['batchId']])->test($page)->assertStatus(404);
    }

    Livewire::withQueryParams(['batch' => $b['batchId']])->test(OrderBatchRecord::class)->assertSuccessful();
    expect(OrderComment::query()->where('order_batch_id', $a['batchId'])->exists())->toBeFalse();
});

it('prints one packing slip for each order of the bulk order', function () {
    $w = bulkWorld();
    commentStaff();

    Livewire::withQueryParams(['batch' => $w['batchId']])->test(OrderPackingSlip::class)->assertSuccessful()
        ->assertSee('Order #'.$w['orders'][0]->order_id)->assertSee('Order #'.$w['orders'][1]->order_id);
});
