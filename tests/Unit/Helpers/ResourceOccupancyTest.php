<?php

namespace anvildev\booked\tests\Unit\Helpers;

use anvildev\booked\helpers\ResourceOccupancy;
use anvildev\booked\models\ResourceRequirement;
use anvildev\booked\tests\Support\TestCase;

/**
 * The pure occupancy maths behind resource availability (#147, #161).
 * Times are minutes since midnight: 600 = 10:00.
 */
class ResourceOccupancyTest extends TestCase
{
    private static function booking(int $start, int $end, int $units = 1): array
    {
        return ['start' => $start, 'end' => $end, 'units' => $units];
    }

    public function testAnEmptyPoolIsFullyFree(): void
    {
        $this->assertSame(3, ResourceOccupancy::freeUnits([], 3, 600, 660));
        $this->assertSame([], ResourceOccupancy::blockedRanges([], 3, 1));
    }

    public function testOverlappingBookingsAddUp(): void
    {
        $bookings = [self::booking(600, 660), self::booking(630, 690)];

        $this->assertSame(2, ResourceOccupancy::peakUsage($bookings, 600, 700));
        $this->assertSame(1, ResourceOccupancy::freeUnits($bookings, 3, 640, 650));
        $this->assertSame(2, ResourceOccupancy::freeUnits($bookings, 3, 600, 630), 'Only the first booking is there before 10:30');
    }

    public function testPartialOverlapIsDetectedNotOnlyEqualStarts(): void
    {
        // 10:00–11:00 against 10:30–11:30 in a single room: the reason the
        // resource must not go into activeSlotKey.
        $this->assertSame(0, ResourceOccupancy::freeUnits([self::booking(600, 660)], 1, 630, 690));
    }

    public function testAdjacentBookingsDoNotOverlap(): void
    {
        $bookings = [self::booking(600, 660)];

        $this->assertSame(1, ResourceOccupancy::freeUnits($bookings, 1, 660, 720));
        $this->assertSame(1, ResourceOccupancy::freeUnits($bookings, 1, 540, 600));
    }

    public function testPoolQuantityAllowsThatManyParallelBookings(): void
    {
        $bookings = [self::booking(600, 660), self::booking(600, 660)];

        $this->assertSame(1, ResourceOccupancy::freeUnits($bookings, 3, 600, 660));
        $bookings[] = self::booking(600, 660);
        $this->assertSame(0, ResourceOccupancy::freeUnits($bookings, 3, 600, 660));
    }

    public function testMultiUnitBookingsCountTheirUnits(): void
    {
        $this->assertSame(1, ResourceOccupancy::freeUnits([self::booking(600, 660, 4)], 5, 600, 660));
    }

    public function testFreeUnitsNeverGoNegative(): void
    {
        $this->assertSame(0, ResourceOccupancy::freeUnits([self::booking(600, 660, 9)], 2, 600, 660));
    }

    public function testBlockedRangesMergeTouchingSegments(): void
    {
        $bookings = [self::booking(600, 660), self::booking(660, 720)];

        $this->assertSame([[600, 720]], ResourceOccupancy::blockedRanges($bookings, 1, 1));
    }

    public function testBlockedRangesDependOnTheUnitsRequired(): void
    {
        $bookings = [self::booking(600, 660)];

        $this->assertSame([], ResourceOccupancy::blockedRanges($bookings, 3, 2), 'Two of three units are still free');
        $this->assertSame([[600, 660]], ResourceOccupancy::blockedRanges($bookings, 3, 3));
    }

    public function testARequirementLargerThanThePoolBlocksTheWholeDay(): void
    {
        $this->assertSame([[0, 1440]], ResourceOccupancy::blockedRanges([], 2, 3));
    }

    public function testWholeDayIntervalBlocksEverySlot(): void
    {
        $bookings = [self::booking(0, 1440)];

        $this->assertSame(0, ResourceOccupancy::freeUnits($bookings, 1, 480, 540));
        $this->assertSame(0, ResourceOccupancy::freeUnits($bookings, 1, 1380, 1440));
    }

    public function testBufferWidenedIntervalsAreClampedToTheDay(): void
    {
        $this->assertSame(1, ResourceOccupancy::peakUsage([self::booking(-30, 60)], 0, 10));
        $this->assertSame(0, ResourceOccupancy::peakUsage([self::booking(-30, 0)], 0, 10), 'Nothing is left once clamped');
    }

    public function testPerBookingRequirementIgnoresThePartySize(): void
    {
        $this->assertSame(1, (new ResourceRequirement(7, 1, false))->unitsFor(10));
        $this->assertSame(2, (new ResourceRequirement(7, 2, false))->unitsFor(10));
    }

    public function testPerSeatRequirementMultipliesByThePartySize(): void
    {
        $this->assertSame(10, (new ResourceRequirement(7, 1, true))->unitsFor(10));
        $this->assertSame(6, (new ResourceRequirement(7, 2, true))->unitsFor(3));
        $this->assertSame(2, (new ResourceRequirement(7, 2, true))->unitsFor(0), 'A party is at least one person');
    }

    public function testResourceLocksAreTakenInSortedOrderOncePerResource(): void
    {
        $this->assertSame(
            ['booked-resource-3', 'booked-resource-12', 'booked-resource-40'],
            \anvildev\booked\services\ResourceService::lockKeysFor([40, 3, 12, 3]),
            'Numeric order, not string order, and no duplicate lock',
        );
    }
}
