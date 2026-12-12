<?php

use App\Comments\OrderComments;
use App\Enums\CommentAudience;
use App\Filament\Staff\Pages\OrderDeskRecord;
use App\Filament\Staff\Pages\OrderPackingSlip;
use App\Models\OrderComment;
use Livewire\Livewire;

beforeEach(function () {
    usePanel('lunar');
    $this->w = commentWorld();
    $this->staff = commentStaff();
});

it('shows the staff order page with items, who paid, comments and the timeline', function () {
    postEveryAudience($this->w, $this->staff);

    Livewire::withQueryParams(['order' => $this->w['orderId']])->test(OrderDeskRecord::class)
        ->assertSuccessful()
        ->assertSee('Order #'.$this->w['orderId'])
        ->assertSee('Who paid')
        ->assertSee('Body for internal')
        ->assertSee('Body for client_admins')
        ->assertSee('Internal (Southern Uniforms only)')
        ->assertSee('Timeline');
});

it('posts a comment from the page with the chosen audience, and refuses an audience the staff member lacks', function () {
    Livewire::withQueryParams(['order' => $this->w['orderId']])->test(OrderDeskRecord::class)
        ->set('commentAudience', 'client_admins')->set('commentBody', 'Admins, please note')
        ->call('postComment')
        ->assertSet('commentBody', '');

    expect(OrderComment::query()->where('body', 'Admins, please note')->sole()->visibility)->toBe(CommentAudience::ClientAdmins);

    $limited = signedIn(staffWith(['ViewAny:OrderDetail', 'Comment:Order']));
    Livewire::withQueryParams(['order' => $this->w['orderId']])->test(OrderDeskRecord::class)
        ->set('commentAudience', 'internal')->set('commentBody', 'Sneaky')
        ->call('postComment');

    expect(OrderComment::query()->where('body', 'Sneaky')->exists())->toBeFalse();
});

it('refuses an over-long comment from the page', function () {
    Livewire::withQueryParams(['order' => $this->w['orderId']])->test(OrderDeskRecord::class)
        ->set('commentBody', str_repeat('a', 2001))->call('postComment')->assertHasErrors('commentBody');
});

it('escapes comment text and never renders markup', function () {
    app(OrderComments::class)->postAsStaff($this->w['order'], $this->staff, CommentAudience::Internal, '<script>alert(1)</script> **bold**');

    $html = Livewire::withQueryParams(['order' => $this->w['orderId']])->test(OrderDeskRecord::class)->html();

    expect($html)->not->toContain('<script>alert(1)')->toContain('&lt;script&gt;alert(1)&lt;/script&gt;')->toContain('**bold**');
});

it('edits and deletes only own comments from the page', function () {
    $mine = app(OrderComments::class)->postAsStaff($this->w['order'], $this->staff, CommentAudience::Internal, 'Mine');
    $other = commentStaff();
    $theirs = app(OrderComments::class)->postAsStaff($this->w['order'], $other, CommentAudience::Internal, 'Theirs');
    signedIn($this->staff);

    $page = Livewire::withQueryParams(['order' => $this->w['orderId']])->test(OrderDeskRecord::class);
    $page->call('startEditingComment', $theirs->id)->assertSet('editingCommentId', null);
    $page->call('startEditingComment', $mine->id)->assertSet('editingCommentId', $mine->id)->set('editBody', 'Mine, better')->call('saveEditedComment');
    $page->call('deleteComment', $theirs->id);

    expect(OrderComment::query()->find($mine->id)->body)->toBe('Mine, better')
        ->and(OrderComment::query()->find($theirs->id)->body)->toBe('Theirs');
});

it('refuses the order page and the packing slip for staff of another contract or without the permission', function () {
    $b = commentWorld();
    $outsider = commentStaff(contracts: [$b['contract']]);

    Livewire::withQueryParams(['order' => $this->w['orderId']])->test(OrderDeskRecord::class)->assertStatus(404);
    Livewire::withQueryParams(['order' => $this->w['orderId']])->test(OrderPackingSlip::class)->assertStatus(404);

    signedIn(staffWith([]));
    Livewire::withQueryParams(['order' => $this->w['orderId']])->test(OrderPackingSlip::class)->assertForbidden();
});

it('shows the packing slip with no prices', function () {
    $html = Livewire::withQueryParams(['order' => $this->w['orderId']])->test(OrderPackingSlip::class)
        ->assertSuccessful()->assertSee('Packing slip')->assertSee('Polo shirt')->html();

    expect($html)->not->toContain('$');
});

it('draws the packing slip PDF for staff who may see the order', function () {
    $component = Livewire::withQueryParams(['order' => $this->w['orderId']])->test(OrderPackingSlip::class)->callAction('pdf');
    $component->assertFileDownloaded('packing-slip-'.$this->w['orderId'].'.pdf');
});
