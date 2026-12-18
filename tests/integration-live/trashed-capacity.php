<?php

/**
 * Live check that a trashed booking frees the day capacity of a multi-day
 * service and the seats of an event, and that a restore takes them back (#188).
 *
 * Self-cleaning, also after a failure.
 *
 * Usage (from the Craft project root, DDEV):
 *   ddev exec php plugins/craft-booked/tests/integration-live/trashed-capacity.php
 */

require dirname(__DIR__, 4) . '/bootstrap.php';
/** @var \craft\console\Application $app */
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';
require __DIR__ . '/support/reservations.php';

use anvildev\booked\Booked;
use anvildev\booked\elements\EventDate;
use anvildev\booked\elements\Reservation;
use anvildev\booked\elements\Schedule;
use anvildev\booked\elements\Service;

const PREFIX = 'TRASH188';
const START = '2031-06-03';
const END = '2031-06-04';

$plugin = Booked::getInstance();
$elements = Craft::$app->getElements();
$marker = 'trash188-' . bin2hex(random_bytes(4));

$pass = $fail = 0;
$check = function(string $label, bool $condition, mixed $detail = '') use (&$pass, &$fail): void {
    echo $condition ? "  \u{2713} {$label}\n" : "  \u{2717} {$label} — " . json_encode($detail) . "\n";
    $condition ? $pass++ : $fail++;
};

$purge = function() use ($elements): void {
    bookedPurgeReservations(['like', 'userEmail', 'trash188-%', false]);
    foreach ([EventDate::class, Service::class, Schedule::class] as $class) {
        foreach ($class::find()->siteId('*')->status(null)->trashed(null)->all() as $element) {
            if (str_starts_with((string)$element->title, PREFIX)) {
                $elements->deleteElement($element, true);
            }
        }
    }
};
$purge();

$save = function($element, string $title) use ($elements) {
    $element->title = PREFIX . ' ' . $title;
    if (!$elements->saveElement($element)) {
        throw new RuntimeException("could not save {$title}: " . json_encode($element->getErrors()));
    }
    return $element;
};
$book = function(array $data) use ($plugin, $marker): Reservation|string {
    static $n = 0;
    $n++;
    try {
        return $plugin->getBooking()->createReservation($data + ['userName' => PREFIX, 'userEmail' => "{$marker}-{$n}@example.test", 'quantity' => 1]);
    } catch (\Throwable $e) {
        return get_class($e) . ': ' . $e->getMessage();
    }
};
$trash = function(Reservation $reservation) use ($elements): bool {
    return $elements->deleteElement(Reservation::find()->siteId('*')->status(null)->id($reservation->id)->one());
};
$restore = function(Reservation $reservation) use ($elements): bool {
    return $elements->restoreElement(Reservation::find()->siteId('*')->status(null)->trashed()->id($reservation->id)->one());
};

try {
    echo "Multi-day day capacity (#188)\n";
    $hours = array_fill_keys(range(1, 7), ['enabled' => true, 'start' => '09:00', 'end' => '17:00', 'breakStart' => null, 'breakEnd' => null, 'capacity' => 1]);
    $schedule = $save(new Schedule(['workingHours' => $hours]), 'Schedule');
    $stay = $save(new Service(['durationType' => 'flexible_days', 'duration' => 1, 'minDays' => 1, 'maxDays' => 5]), 'Stay');
    $plugin->getScheduleAssignment()->setSchedulesForService($stay->id, [$schedule->id]);
    $multi = $plugin->getMultiDayAvailability();
    $left = fn() => $multi->getRemainingCapacityForRange(START, END, $stay->id);

    $check('an empty range has 1 place', $left() === 1, $left());
    $range = $book(['serviceId' => $stay->id, 'bookingDate' => START, 'endDate' => END, 'startTime' => null, 'endTime' => null]);
    $check('a booking takes it', $range instanceof Reservation && $left() === 0, [$range, $left()]);
    $check('a trashed booking frees it', $range instanceof Reservation && $trash($range) && $left() === 1, $left());
    $check('a restore takes it back', $range instanceof Reservation && $restore($range) && $left() === 0, $left());

    echo "\nEvent seats (#188)\n";
    $event = $save(new EventDate(['eventDate' => START, 'startTime' => '18:00', 'endTime' => '19:00', 'capacity' => 1]), 'Event');
    $seats = fn() => $plugin->getEventDate()->getRemainingCapacity($event->id);
    $batch = fn() => $plugin->getEventDate()->getBookedCountBatch([$event->id])[$event->id];
    $ticket = $book(['eventDateId' => $event->id]);
    $check('a booking takes the seat', $ticket instanceof Reservation && $seats() === 0 && $batch() === 1, [$ticket, $seats(), $batch()]);
    $check('a trashed booking frees it', $ticket instanceof Reservation && $trash($ticket) && $seats() === 1 && $batch() === 0, [$seats(), $batch()]);
    $other = $book(['eventDateId' => $event->id]);
    $check('so another customer can book it', $other instanceof Reservation, $other);
} catch (\Throwable $e) {
    $check('no exception', false, get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    $purge();
}

echo "\npassed {$pass}, failed {$fail}\n";
exit($fail > 0 ? 1 : 0);
