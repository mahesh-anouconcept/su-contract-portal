<?php

use App\Enums\CommentAudience;
use App\Enums\Payer;
use App\Models\OrderComment;
use App\Models\OrderDetail;
use App\Comments\OrderComments;
use App\Support\ContractContext;
use Illuminate\Support\Facades\Notification;
use Lunar\Admin\Models\Staff;

/** Staff who may see the orders desk and post to every audience. */
function commentStaff(array $extra = [], array $contracts = []): Staff
{
    $permissions = ['ViewAny:OrderDetail', OrderComments::COMMENT_PERMISSION, OrderComments::CLIENT_ADMINS_PERMISSION, OrderComments::INTERNAL_PERMISSION, ...$extra];

    return $contracts === [] ? signedIn(staffWith($permissions)) : signedIn(limitedStaff($permissions, $contracts));
}

/**
 * One order world with one order (east user buys for themselves), the east user's branch admin, the
 * main admin and the other branch, ready for the audience matrix. Clears no context: the world's
 * contract is the current one.
 *
 * @return array<string, mixed>
 */
function commentWorld(): array
{
    $w = orderWorld(approvals: ['mode' => 'none']);
    $w['orderId'] = submitOrder($w['eastUser'], $w['eastUser'], [plannedLine($w['product'], 1, group: $w['tops']->id)]);
    $w['order'] = OrderDetail::query()->where('order_id', $w['orderId'])->firstOrFail();
    Notification::fake();

    return $w;
}

/** Posts one comment per audience as staff, in the current contract. @return array<string, OrderComment> */
function postEveryAudience(array $w, ?Staff $staff = null): array
{
    $staff ??= commentStaff();
    $out = [];

    foreach (CommentAudience::cases() as $audience) {
        $out[$audience->value] = app(OrderComments::class)->postAsStaff($w['order'], $staff, $audience, "Body for {$audience->value}");
    }

    return $out;
}

/** The comment bodies a client person reads on the order. @return list<string> */
function clientReads(array $w, $membership): array
{
    app(ContractContext::class)->set($w['contract']);
    actAs($membership);

    return app(OrderComments::class)->forClient($w['order'], $membership)->pluck('body')->all();
}
