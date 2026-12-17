<?php

use App\Enums\Payer;
use App\Orders\OrderActor;
use App\Orders\OrderApprovals;
use Illuminate\Support\Facades\DB;
use Tests\Support\StubOrderLines;

/*
 * B4a decision 8: when an approved order is sent back for approval (an edit changed it), a line
 * whose every unit was cancelled no longer counts as past the allowance.
 */

beforeEach(function () {
    $this->w = orderWorld(approvals: ['mode' => 'over_allocation_only'], allowance: 5, legacy: true);
    $this->id = submitOrder($this->w['eastUser'], $this->w['eastUser'], [plannedLine($this->w['product'], 1, Payer::Employer, $this->w['tops']->id)]);
    $this->addCardLine = fn (int $cancelled) => tap(StubOrderLines::line($this->w['contract']->id, $this->w['eastUser']->id, $this->w['product'], 2, ['paid_by_card' => true, 'employer_funded' => false], $this->id),
        fn (int $line) => DB::table('lunar_order_lines')->where('id', $line)->update(['cancelled' => $cancelled]));
    $this->restart = fn () => app(OrderApprovals::class)->restart($this->id, OrderActor::system('Test'), 'Edited');
});

it('starts approval again when a card line is still open', function () {
    expect(stateOf($this->id))->toBe('approved');
    ($this->addCardLine)(1); // one of its two units is cancelled: the line still counts

    ($this->restart)();

    expect(stateOf($this->id))->toBe('awaiting_approval');
});

it('does not start approval again when the only card line was fully cancelled', function () {
    ($this->addCardLine)(2);

    ($this->restart)();

    expect(stateOf($this->id))->toBe('approved');
});
