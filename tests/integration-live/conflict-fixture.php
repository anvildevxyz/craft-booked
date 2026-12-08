<?php

/**
 * Fixture CLI for the CP conflict-check browser E2E (#194).
 *
 *   ddev exec php plugins/craft-booked/tests/integration-live/conflict-fixture.php setup
 *   ddev exec php plugins/craft-booked/tests/integration-live/conflict-fixture.php cancel <reservationId>
 *   ddev exec php plugins/craft-booked/tests/integration-live/conflict-fixture.php book <HH:MM>
 *   ddev exec php plugins/craft-booked/tests/integration-live/conflict-fixture.php row <reservationId>
 *   ddev exec php plugins/craft-booked/tests/integration-live/conflict-fixture.php purge
 *
 * `setup` makes a 60-minute service on a schedule with capacity 1, books it
 * at 09:00 ("first") and 11:00 ("second") on 5 August 2031, and prints both
 * booking ids as JSON. `book` books another time and prints the id. `row`
 * prints "startTime status" of a booking.
 */

require dirname(__DIR__, 4) . '/bootstrap.php';
/** @var \craft\console\Application $app */
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';
require __DIR__ . '/support/reservations.php';

use anvildev\booked\Booked;
use anvildev\booked\elements\Schedule;
use anvildev\booked\elements\Service;

const E2E_PREFIX = 'E2E Conflict';
const E2E_MARKER = 'cf194e2e-';
const E2E_DATE = '2031-08-05';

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
$book = function(string $time, string $name) use ($plugin): int {
    $service = Service::find()->siteId('*')->status(null)->title(E2E_PREFIX . ' Session')->one();
    return (int)$plugin->getBooking()->createReservation([
        'userName' => E2E_PREFIX, 'userEmail' => E2E_MARKER . $name . '@example.test',
        'serviceId' => $service->id, 'bookingDate' => E2E_DATE, 'startTime' => $time, 'quantity' => 1,
    ])->id;
};

switch ($argv[1] ?? '') {
    case 'setup':
        $purge();
        $hours = array_fill_keys(range(1, 7), ['enabled' => true, 'start' => '09:00', 'end' => '17:00', 'breakStart' => null, 'breakEnd' => null, 'capacity' => 1]);
        $schedule = $save(new Schedule(['workingHours' => $hours]), 'Schedule');
        $service = $save(new Service(['duration' => 60, 'bufferBefore' => 0, 'bufferAfter' => 0]), 'Session');
        $plugin->getScheduleAssignment()->setSchedulesForService($service->id, [$schedule->id]);
        echo json_encode(['first' => $book('09:00', 'first'), 'second' => $book('11:00', 'second')]) . "\n";
        break;

    case 'cancel':
        echo $plugin->getBooking()->cancelReservation((int)($argv[2] ?? 0)) ? "cancelled\n" : "failed\n";
        break;

    case 'book':
        echo $book((string)($argv[2] ?? ''), 'extra-' . bin2hex(random_bytes(3))) . "\n";
        break;

    case 'row':
        $row = (new \craft\db\Query())->select(['startTime', 'status'])->from('{{%booked_reservations}}')->where(['id' => (int)($argv[2] ?? 0)])->one();
        echo $row ? substr((string)$row['startTime'], 0, 5) . " {$row['status']}" : 'missing';
        echo "\n";
        break;

    case 'purge':
        $purge();
        echo "purged\n";
        break;

    default:
        fwrite(STDERR, "Usage: conflict-fixture.php setup | cancel <id> | book <HH:MM> | row <id> | purge\n");
        exit(2);
}
