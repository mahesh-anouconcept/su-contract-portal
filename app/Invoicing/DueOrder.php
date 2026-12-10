<?php

namespace App\Invoicing;

use App\Models\ContractVersion;
use App\Models\OrderDetail;
use Carbon\CarbonImmutable;

/** A delivered order, with the day it was delivered (Sydney), its billing cycle and the version it was placed under. */
final readonly class DueOrder
{
    public function __construct(
        public OrderDetail $order,
        public ContractVersion $version,
        public CarbonImmutable $deliveredOn,
        public ?int $cycleDays,
    ) {}

    /** The first day this order may be billed, or null when the contract has no cycle for it. */
    public function billableFrom(): ?CarbonImmutable
    {
        return $this->cycleDays === null ? null : $this->deliveredOn->startOfDay()->addDays($this->cycleDays);
    }

    public function isDueOn(CarbonImmutable $today): bool
    {
        $from = $this->billableFrom();

        return $from !== null && $from->format('Y-m-d') <= $today->format('Y-m-d');
    }
}
