<?php

/**
 * Fixture CLI for the multi-day CP browser E2E (#177).
 *
 *   ddev exec php plugins/craft-booked/tests/integration-live/multiday-fixture.php setup
 *   ddev exec php plugins/craft-booked/tests/integration-live/multiday-fixture.php range <reservationId>
 *   ddev exec php plugins/craft-booked/tests/integration-live/multiday-fixture.php cancel <reservationId>
 *   ddev exec php plugins/craft-booked/tests/integration-live/multiday-fixture.php book <start> <end>
 *   ddev exec php plugins/craft-booked/tests/integration-live/multiday-fixture.php status <reservationId>
 *   ddev exec php plugins/craft-booked/tests/integration-live/multiday-fixture.php range-of <emailName>
 *   ddev exec php plugins/craft-booked/tests/integration-live/multiday-fixture.php purge
 *
 * `setup` makes a multi-day service on a schedule with capacity 1, books it
 * for 1–2 July 2031 ("first") and 4–5 July 2031 ("second"), and prints both
 * booking ids as JSON. `range` prints "bookingDate endDate" of a booking.
 * `cancel` cancels a booking. `book` books the service for another range and
 * prints the booking id. `status` prints the status of a booking. `range-of`
 * prints "bookingDate endDate startTime" of the booking for an e-mail name. `purge`
 * removes the bookings, the service and the schedule.
 */

require dirname(__DIR__, 4) . '/bootstrap.php';
/** @var \craft\console\Application $app */
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';
require __DIR__ . '/support/reservations.php';

use anvildev\booked\Booked;
use anvildev\booked\elements\Schedule;
use anvildev\booked\elements\Service;

const E2E_PREFIX = 'E2E Multi-day';
const E2E_MARKER = 'md177e2e-';

$plugin = Booked::getInstance();
$elements = Craft::$app->getElements();

$purge = function() use ($elements): void {
    bookedPurgeReservations(['like', 'userEmail', E2E_MARKER . '%', false]);
    foreach ([Service::class, Schedule::class] as $class) {
        foreach ($class::find()->siteId('*')->status(null)->trashed(null)->all() as $element) {
            if (str_starts_with((string)$element->title, E2E_PREFIX)) {
                $elements->deleteElement($element, true);
            }
        }
    }
};
$save = function($element, string $title) use ($elements) {
    $element->title = E2E_PREFIX . ' ' . $title;
    if (!$elements->saveElement($element)) {
        fwrite(STDERR, "could not save {$title}: " . json_encode($element->getErrors()) . "\n");
        exit(1);
    }
    return $element;
};

switch ($argv[1] ?? '') {
    case 'setup':
        $purge();
        $hours = array_fill_keys(range(1, 7), ['enabled' => true, 'start' => '09:00', 'end' => '17:00', 'breakStart' => null, 'breakEnd' => null, 'capacity' => 1]);
        $schedule = $save(new Schedule(['workingHours' => $hours]), 'Schedule');
        $stay = $save(new Service(['durationType' => 'flexible_days', 'duration' => 1, 'minDays' => 1, 'maxDays' => 7]), 'Stay');
        $plugin->getScheduleAssignment()->setSchedulesForService($stay->id, [$schedule->id]);
        // A service with a fixed number of days, for a new booking in the CP (#193).
        $weekend = $save(new Service(['durationType' => 'days', 'duration' => 2]), 'Weekend');
        $plugin->getScheduleAssignment()->setSchedulesForService($weekend->id, [$schedule->id]);
        $ids = [];
        foreach (['first' => ['2031-07-01', '2031-07-02'], 'second' => ['2031-07-04', '2031-07-05']] as $name => [$start, $end]) {
            $reservation = $plugin->getBooking()->createReservation([
                'userName' => E2E_PREFIX, 'userEmail' => E2E_MARKER . "{$name}@example.test",
                'serviceId' => $stay->id, 'bookingDate' => $start, 'endDate' => $end, 'quantity' => 1,
            ]);
            $ids[$name] = $reservation->id;
        }
        echo json_encode($ids) . "\n";
        break;

    case 'range':
        $row = (new \craft\db\Query())->select(['bookingDate', 'endDate'])->from('{{%booked_reservations}}')->where(['id' => (int)($argv[2] ?? 0)])->one();
        echo $row ? "{$row['bookingDate']} {$row['endDate']}" : 'missing';
        echo "\n";
        break;

    case 'cancel':
        echo $plugin->getBooking()->cancelReservation((int)($argv[2] ?? 0)) ? "cancelled\n" : "failed\n";
        break;

    case 'book':
        $stay = Service::find()->siteId('*')->status(null)->title(E2E_PREFIX . ' Stay')->one();
        $reservation = $plugin->getBooking()->createReservation([
            'userName' => E2E_PREFIX, 'userEmail' => E2E_MARKER . 'extra-' . bin2hex(random_bytes(3)) . '@example.test',
            'serviceId' => $stay->id, 'bookingDate' => (string)($argv[2] ?? ''), 'endDate' => (string)($argv[3] ?? ''), 'quantity' => 1,
        ]);
        echo $reservation->id . "\n";
        break;

    case 'range-of':
        $row = (new \craft\db\Query())->select(['bookingDate', 'endDate', 'startTime'])->from('{{%booked_reservations}}')
            ->where(['userEmail' => E2E_MARKER . ($argv[2] ?? '') . '@example.test'])->one();
        echo $row ? "{$row['bookingDate']} {$row['endDate']} " . ($row['startTime'] ?? 'none') : 'missing';
        echo "\n";
        break;

    case 'status':
        echo (new \craft\db\Query())->select('status')->from('{{%booked_reservations}}')->where(['id' => (int)($argv[2] ?? 0)])->scalar() . "\n";
        break;

    case 'purge':
        $purge();
        echo "purged\n";
        break;

    default:
        fwrite(STDERR, "Usage: multiday-fixture.php setup | range <id> | cancel <id> | book <start> <end> | status <id> | range-of <name> | purge\n");
        exit(2);
}
