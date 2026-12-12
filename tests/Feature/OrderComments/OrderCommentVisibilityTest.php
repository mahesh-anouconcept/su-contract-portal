<?php

use App\Enums\CommentAudience;
use App\Models\OrderComment;
use App\Comments\OrderComments;
use App\Support\ContractContext;
use Illuminate\Auth\Access\AuthorizationException;

beforeEach(function () {
    $this->w = commentWorld();
    $this->staff = commentStaff();
    postEveryAudience($this->w, $this->staff);
});

it('shows each audience to exactly the right people', function (string $who, array $expected) {
    $reads = clientReads($this->w, $this->w[$who]);

    expect($reads)->toBe($expected);
})->with([
    'the person' => ['eastUser', ['Body for person_and_admins']],
    'their branch admin' => ['eastAdmin', ['Body for person_and_admins', 'Body for client_admins']],
    'the main admin' => ['owner', ['Body for person_and_admins', 'Body for client_admins']],
    'a branch admin of another branch' => ['westAdmin', []],
    'another person' => ['westUser', []],
]);

it('shows staff every audience', function () {
    $bodies = app(OrderComments::class)->forStaff($this->w['order'], $this->staff)->pluck('body')->all();

    expect($bodies)->toBe(['Body for person_and_admins', 'Body for client_admins', 'Body for internal']);
});

it('never loads an internal comment into a client read, whoever asks', function () {
    foreach (['eastUser', 'eastAdmin', 'owner', 'westAdmin', 'westUser'] as $who) {
        expect(clientReads($this->w, $this->w[$who]))->not->toContain('Body for internal');
    }
});

it('refuses staff who lack the permission for an audience, and staff without any comment right', function (string $audience, string $permission) {
    $others = array_values(array_diff([OrderComments::COMMENT_PERMISSION, OrderComments::CLIENT_ADMINS_PERMISSION, OrderComments::INTERNAL_PERMISSION], [$permission]));
    $limited = signedIn(staffWith(['ViewAny:OrderDetail', ...$others]));

    expect(fn () => app(OrderComments::class)->postAsStaff($this->w['order'], $limited, CommentAudience::from($audience), 'No.'))->toThrow(AuthorizationException::class);
})->with([
    'person and admins' => ['person_and_admins', OrderComments::COMMENT_PERMISSION],
    'client admins' => ['client_admins', OrderComments::CLIENT_ADMINS_PERMISSION],
    'internal' => ['internal', OrderComments::INTERNAL_PERMISSION],
]);

it('refuses staff who may not see the order\'s contract', function () {
    $b = commentWorld();
    $a = $this->w;
    $staffOfB = commentStaff(contracts: [$b['contract']]);
    app(ContractContext::class)->set($a['contract']);

    expect(fn () => app(OrderComments::class)->postAsStaff($a['order'], $staffOfB, CommentAudience::Internal, 'No.'))->toThrow(AuthorizationException::class)
        ->and(fn () => app(OrderComments::class)->forStaff($a['order'], $staffOfB))->toThrow(AuthorizationException::class);
});

it('makes a client person\'s own comment "Person and their admins" and lets their admin read it', function () {
    app(ContractContext::class)->set($this->w['contract']);
    actAs($this->w['eastUser']);
    $comment = app(OrderComments::class)->postAsClient($this->w['order'], $this->w['eastUser'], 'Can I swap the size?');

    expect($comment->visibility)->toBe(CommentAudience::PersonAndAdmins)
        ->and(clientReads($this->w, $this->w['eastAdmin']))->toContain('Can I swap the size?')
        ->and(clientReads($this->w, $this->w['westUser']))->toBe([]);
});

it('refuses a client person who cannot open the order', function () {
    app(ContractContext::class)->set($this->w['contract']);
    actAs($this->w['westUser']);

    expect(fn () => app(OrderComments::class)->postAsClient($this->w['order'], $this->w['westUser'], 'Hello'))->toThrow(AuthorizationException::class);
    actAs($this->w['westAdmin']);
    expect(fn () => app(OrderComments::class)->postAsClient($this->w['order'], $this->w['westAdmin'], 'Hello'))->toThrow(AuthorizationException::class)
        ->and(OrderComment::query()->where('body', 'Hello')->count())->toBe(0);
});

it('never shows "Client admins only" to the order\'s own person, even a branch manager, but shows it to the admin above', function () {
    $w = $this->w;
    app(ContractContext::class)->set($w['contract']);
    $orderId = submitOrder($w['eastAdmin'], $w['eastAdmin'], [plannedLine($w['product'], 1, group: $w['tops']->id)]);
    $order = \App\Models\OrderDetail::query()->where('order_id', $orderId)->firstOrFail();
    \Illuminate\Support\Facades\Notification::fake();
    app(OrderComments::class)->postAsStaff($order, $this->staff, CommentAudience::ClientAdmins, 'Admins above only');
    app(OrderComments::class)->postAsStaff($order, $this->staff, CommentAudience::PersonAndAdmins, 'For the manager');

    $read = function ($who) use ($w, $order): array {
        actAs($w[$who]);

        return app(OrderComments::class)->forClient($order, $w[$who])->pluck('body')->all();
    };

    expect($read('eastAdmin'))->toBe(['For the manager'])
        ->and($read('owner'))->toBe(['Admins above only', 'For the manager']);

    \Illuminate\Support\Facades\Notification::assertNotSentTo($w['eastAdmin']->user, \App\Notifications\OrderCommentPosted::class, fn ($n) => str_contains(serialize($n), 'Admins above only'));
    \Illuminate\Support\Facades\Notification::assertSentTo($w['owner']->user, \App\Notifications\OrderCommentPosted::class);
});
