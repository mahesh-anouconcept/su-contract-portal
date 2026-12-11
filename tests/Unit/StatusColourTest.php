<?php

use App\Enums\ContractStatus;
use App\Enums\OrderState;
use App\Enums\RefundStatus;
use App\Models\OrderReturn;

const BADGE_COLOURS = ['gray', 'primary', 'info', 'success', 'warning', 'danger'];

it('gives every order state a Filament colour', function () {
    foreach (OrderState::cases() as $state) {
        expect(BADGE_COLOURS)->toContain($state->color());
    }
});

it('maps the order lifecycle to the agreed colours', function (OrderState $state, string $colour) {
    expect($state->color())->toBe($colour);
})->with([
    [OrderState::Draft, 'gray'],
    [OrderState::AwaitingApproval, 'warning'],
    [OrderState::Approved, 'info'],
    [OrderState::Shipped, 'primary'],
    [OrderState::Delivered, 'success'],
    [OrderState::Rejected, 'danger'],
    [OrderState::Cancelled, 'gray'],
]);

it('gives every contract and refund status a colour and a label', function () {
    foreach ([...ContractStatus::cases(), ...RefundStatus::cases()] as $status) {
        expect(BADGE_COLOURS)->toContain($status->color())->and($status->label())->not->toBe('');
    }
});

it('gives every return status a colour', function (string $status, string $colour) {
    expect((new OrderReturn)->forceFill(['status' => $status])->statusColor())->toBe($colour);
})->with([
    [OrderReturn::REQUESTED, 'warning'],
    [OrderReturn::APPROVED, 'info'],
    [OrderReturn::RECEIVED, 'info'],
    [OrderReturn::COMPLETED, 'success'],
    [OrderReturn::REJECTED, 'danger'],
]);
