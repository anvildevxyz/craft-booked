<?php

namespace anvildev\booked\tests\Unit;

use anvildev\booked\records\ReservationRecord;
use anvildev\booked\services\ResourceService;
use anvildev\booked\tests\Support\TestCase;

/**
 * One rule says which bookings keep their time: the employee, the seats, the
 * resource units and the days of a multi-day booking (#180). A path with its
 * own list once freed the room of a no-show but kept its employee.
 */
class HoldingStatusesTest extends TestCase
{
    public function testEverythingButCancelledHolds(): void
    {
        $this->assertEqualsCanonicalizing(
            [ReservationRecord::STATUS_CONFIRMED, ReservationRecord::STATUS_PENDING, ReservationRecord::STATUS_NO_SHOW],
            ReservationRecord::HOLDING_STATUSES,
        );
        $this->assertNotContains(ReservationRecord::STATUS_CANCELLED, ReservationRecord::HOLDING_STATUSES);
    }

    public function testResourcesUseTheSameRule(): void
    {
        $this->assertSame(ReservationRecord::HOLDING_STATUSES, ResourceService::HOLDING_STATUSES);
    }

    /**
     * @dataProvider pathProvider
     */
    public function testPathUsesTheSharedRule(string $file, string $expected): void
    {
        $source = file_get_contents(dirname(__DIR__, 2) . '/src/' . $file);

        $this->assertStringContainsString($expected, $source);
        $this->assertDoesNotMatchRegularExpression(
            '/STATUS_CONFIRMED,\s*(ReservationRecord::)?STATUS_PENDING\]|\[\'confirmed\',\s*\'pending\'(,\s*\'no_show\')?\]/',
            $source,
            "{$file} has its own list of holding statuses",
        );
    }

    public static function pathProvider(): array
    {
        return [
            'seats' => ['services/CapacityService.php', 'SEAT_HOLDING_STATUSES = ReservationRecord::HOLDING_STATUSES'],
            'multi-day capacity' => ['services/MultiDayAvailabilityService.php', "['in', 'r.status', ReservationRecord::HOLDING_STATUSES]"],
            'resources' => ['services/ResourceService.php', 'HOLDING_STATUSES = ReservationRecord::HOLDING_STATUSES'],
        ];
    }
}
