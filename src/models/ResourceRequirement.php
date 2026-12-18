<?php

namespace anvildev\booked\models;

/**
 * One resource that a service requires (#147).
 *
 * `quantity` units per booking, or per seat when `perSeat` is true: a class
 * of 10 needs 1 room (per booking) but 10 mats (per seat).
 */
final class ResourceRequirement
{
    public function __construct(
        public readonly int $resourceId,
        public readonly int $quantity = 1,
        public readonly bool $perSeat = false,
    ) {
    }

    /** Units a booking for this party size needs. */
    public function unitsFor(int $partySize): int
    {
        return max(1, $this->quantity) * ($this->perSeat ? max(1, $partySize) : 1);
    }
}
