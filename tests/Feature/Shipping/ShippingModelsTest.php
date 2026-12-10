<?php

use App\Exceptions\ContractMismatch;
use App\Exceptions\MissingContractContext;
use App\Models\Shipment;
use App\Models\ShipmentLine;
use App\Models\ShipStationDispatch;
use App\Support\ContractContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/*
 * Task 16A: the shipping models belong to one contract, in the application and in the database.
 */

beforeEach(function () {
    fakeShipStation();
    [$this->wb, $this->orderB] = shippingOrder();
    [$this->wa, $this->orderA] = shippingOrder();
    [$this->fundedA, $this->cardA] = shippingLines($this->orderA);
    [$this->fundedB, $this->cardB] = shippingLines($this->orderB);
    $this->make = function (int $orderId, int $shipmentId = 1, array $extra = []): Shipment {
        $shipment = new Shipment;
        $shipment->forceFill(['order_id' => $orderId, 'shipstation_shipment_id' => $shipmentId, ...$extra])->save();

        return $shipment;
    };
});

it('creates records in the current contract only, and refuses another contract’s id', function () {
    $shipment = ($this->make)($this->orderA);
    $dispatch = (new ShipStationDispatch)->forceFill(['order_id' => $this->orderA, 'order_key' => "SU-{$this->orderA}-1"]);
    $dispatch->save();

    expect($shipment->contract_id)->toBe($this->wa['contract']->id)->and($dispatch->contract_id)->toBe($this->wa['contract']->id);

    expect(fn () => (new Shipment)->forceFill(['contract_id' => $this->wb['contract']->id, 'order_id' => $this->orderB, 'shipstation_shipment_id' => 2])->save())->toThrow(ContractMismatch::class)
        ->and(fn () => $shipment->forceFill(['contract_id' => $this->wb['contract']->id])->save())->toThrow(ContractMismatch::class);
});

it('is held by the database: no shipment, dispatch or shipment line for another contract’s order or line', function () {
    $shipment = ($this->make)($this->orderA, 10);
    $contractA = $this->wa['contract']->id;
    $now = ['created_at' => now(), 'updated_at' => now()];

    expect(dbRefuses(fn () => DB::table('shipments')->insert(['contract_id' => $contractA, 'order_id' => $this->orderB, 'shipstation_shipment_id' => 11, ...$now])))->toBeTrue()
        ->and(dbRefuses(fn () => DB::table('shipstation_dispatches')->insert(['contract_id' => $contractA, 'order_id' => $this->orderB, 'order_key' => 'x', ...$now])))->toBeTrue()
        // A line of the same contract but another order, and another contract's line.
        ->and(dbRefuses(fn () => DB::table('shipment_lines')->insert(['contract_id' => $contractA, 'order_id' => $this->orderA, 'shipment_id' => $shipment->id, 'order_line_id' => $this->fundedB, 'quantity' => 1, ...$now])))->toBeTrue()
        ->and(dbRefuses(fn () => DB::table('shipment_lines')->insert(['contract_id' => $contractA, 'order_id' => $this->orderA, 'shipment_id' => $shipment->id, 'order_line_id' => $this->fundedA, 'quantity' => 1, ...$now])))->toBeFalse();
});

it('keeps one row per ShipStation shipment, per shipment and line, and per order key', function () {
    $shipment = ($this->make)($this->orderA, 20);
    $line = fn () => (new ShipmentLine)->forceFill(['order_id' => $this->orderA, 'shipment_id' => $shipment->id, 'order_line_id' => $this->fundedA, 'quantity' => 1])->save();
    $line();

    expect(dbRefuses(fn () => ($this->make)($this->orderA, 20)))->toBeTrue()
        ->and(dbRefuses($line))->toBeTrue();

    (new ShipStationDispatch)->forceFill(['order_id' => $this->orderA, 'order_key' => 'SU-A-1'])->save();
    expect(dbRefuses(fn () => (new ShipStationDispatch)->forceFill(['order_id' => $this->orderA, 'order_key' => 'SU-A-2'])->save()))->toBeTrue(); // one dispatch per order and batch
});

it('refuses every read and write with no contract set', function () {
    app(ContractContext::class)->clear();

    expect(fn () => Shipment::query()->get())->toThrow(MissingContractContext::class)
        ->and(fn () => ShipmentLine::query()->get())->toThrow(MissingContractContext::class)
        ->and(fn () => ($this->make)($this->orderA, 30))->toThrow(MissingContractContext::class);
});

it('does not find another contract’s shipment by id', function () {
    $mine = ($this->make)($this->orderA, 40);
    app(ContractContext::class)->set($this->wb['contract']);

    expect(Shipment::query()->find($mine->id))->toBeNull()
        ->and(fn () => Shipment::query()->findOrFail($mine->id))->toThrow(ModelNotFoundException::class);
});
