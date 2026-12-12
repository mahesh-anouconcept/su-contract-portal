<?php

use App\Allowances\Allowances;
use App\Comments\OrderComments;
use App\Enums\CommentAudience;
use App\Filament\Client\Pages\OrderConfirmationPage;
use App\Models\OrderComment;
use App\Notifications\OrderCommentPosted;
use App\Support\ContractContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

beforeEach(function () {
    $this->w = commentWorld();
    $this->staff = commentStaff();
    postEveryAudience($this->w, $this->staff);
    usePanel('portal');
    $this->open = function ($who) {
        app(ContractContext::class)->set($this->w['contract']);
        actAs($this->w[$who]);

        return Livewire::test(OrderConfirmationPage::class, ['orderId' => $this->w['orderId']]);
    };
});

it('shows each client role only the comments meant for them on the order page', function (string $who, array $sees, array $hidden) {
    $page = ($this->open)($who)->assertSuccessful();

    foreach ($sees as $text) {
        $page->assertSee($text);
    }
    foreach ($hidden as $text) {
        $page->assertDontSee($text);
    }
})->with([
    'the person' => ['eastUser', ['Body for person_and_admins'], ['Body for client_admins', 'Body for internal', 'Internal (Southern Uniforms only)']],
    'their branch admin' => ['eastAdmin', ['Body for person_and_admins', 'Body for client_admins'], ['Body for internal']],
    'the main admin' => ['owner', ['Body for person_and_admins', 'Body for client_admins'], ['Body for internal']],
]);

it('gives other branches a 404 for the order, so no comment can be read or posted', function (string $who) {
    ($this->open)($who)->assertStatus(404);
})->with(['westAdmin', 'westUser']);

it('lets the person post, and their admin is emailed but they are not', function () {
    Notification::fake();
    ($this->open)('eastUser')->set('commentBody', 'Please change my size')->call('postComment')->assertSet('commentBody', '');

    $comment = OrderComment::query()->where('body', 'Please change my size')->sole();
    expect($comment->visibility)->toBe(CommentAudience::PersonAndAdmins)->and($comment->author_type)->toBe('client');
    Notification::assertSentTo($this->w['eastAdmin']->user, OrderCommentPosted::class);
    Notification::assertNotSentTo($this->w['eastUser']->user, OrderCommentPosted::class);
    Notification::assertNotSentTo($this->w['westAdmin']->user, OrderCommentPosted::class);
});

it('ignores a tampered audience from a client browser', function () {
    ($this->open)('eastUser')->set('commentAudience', 'internal')->set('commentBody', 'Try internal')->call('postComment');

    expect(OrderComment::query()->where('body', 'Try internal')->sole()->visibility)->toBe(CommentAudience::PersonAndAdmins);
});

it('never puts internal text in the page HTML, the Livewire payload or an email', function () {
    Notification::fake();
    $html = ($this->open)('eastUser')->html();

    expect($html)->not->toContain('Body for internal')->not->toContain('Body for client_admins');

    app(OrderComments::class)->postAsStaff($this->w['order'], signedIn($this->staff), CommentAudience::Internal, 'Never email this');
    Notification::assertNotSentTo($this->w['eastUser']->user, OrderCommentPosted::class);
    Notification::assertNothingSentTo($this->w['eastAdmin']->user);
});

it('gives a same-branch colleague without view-team a 404 on another person\'s order, and refuses their comment', function () {
    $colleague = clientMember($this->w['east'], $this->w['userRole']);
    app(Allowances::class)->start($colleague);
    app(ContractContext::class)->set($this->w['contract']);
    actAs($colleague);

    expect(app(OrderComments::class)->mayOpen($colleague, $this->w['order']))->toBeFalse()
        ->and(app(OrderComments::class)->forClient($this->w['order'], $colleague)->all())->toBe([]);

    Livewire::test(OrderConfirmationPage::class, ['orderId' => $this->w['orderId']])->assertStatus(404);

    expect(fn () => app(OrderComments::class)->postAsClient($this->w['order'], $colleague, 'Let me in'))
        ->toThrow(AuthorizationException::class)
        ->and(OrderComment::query()->where('body', 'Let me in')->exists())->toBeFalse();
});
