<?php

/**
 * Live check for the resource-only rental tracer bullet (#161, for #147).
 *
 * A room with 2 units and opening hours 09:00–12:00 is required by two
 * services that have no employees and no schedule of their own. The script
 * proves, against the real database:
 *  - slots come from the room's opening hours;
 *  - a booking reserves a unit, and occupancy counts bookings from BOTH
 *    services, so the shared room blocks across services;
 *  - a third booking at a full time is refused inside the mutex;
 *  - cancellation releases the unit;
 *  - parallel bookings for the last units, made in separate processes through
 *    the two services, leave exactly as many bookings as there are units.
 *
 * Self-cleaning, also after a failure.
 *
 * Usage (from the Craft project root, DDEV):
 *   ddev exec php plugins/craft-booked/tests/integration-live/resource-rental.php
 */

require dirname(__DIR__, 4) . '/bootstrap.php';
/** @var \craft\console\Application $app */
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';
require __DIR__ . '/support/reservations.php';

use anvildev\booked\Booked;
use anvildev\booked\elements\BookableResource;
use anvildev\booked\elements\Schedule;
use anvildev\booked\elements\Service;
use anvildev\booked\records\ReservationResourceRecord;

const PREFIX = 'RES161';
const DATE = '2031-03-11'; // a Tuesday, far enough ahead to be bookable

$plugin = Booked::getInstance();
$elements = Craft::$app->getElements();
$marker = 'res161-' . bin2hex(random_bytes(4));

$pass = 0;
$fail = 0;
$check = function(string $label, bool $condition, string $detail = '') use (&$pass, &$fail): void {
    if ($condition) {
        echo "  \u{2713} {$label}\n";
        $pass++;
    } else {
        echo "  \u{2717} {$label}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
        $fail++;
    }
};

$purge = function() use ($elements): void {
    bookedPurgeReservations(['like', 'userEmail', 'res161-%', false]);
    foreach ([Service::class, BookableResource::class, Schedule::class] as $class) {
        foreach ($class::find()->siteId('*')->status(null)->trashed(null)->all() as $element) {
            if (str_starts_with((string)$element->title, PREFIX)) {
                $elements->deleteElement($element, true);
            }
        }
    }
};

$saveOrFail = function($element, string $what) use ($elements): void {
    if (!$elements->saveElement($element)) {
        throw new RuntimeException("could not save {$what}: " . json_encode($element->getErrors()));
    }
};

$times = function(int $serviceId) use ($plugin): array {
    $plugin->getAvailability()->clearSlotCache();
    return array_map(fn($slot) => $slot['time'], $plugin->getAvailability()->getAvailableSlots(DATE, null, null, $serviceId));
};

$book = function(int $serviceId, string $time, string $tag) use ($plugin, $marker): array {
    try {
        $reservation = $plugin->getBooking()->createBooking([
            'customerName' => PREFIX . " {$tag}",
            'customerEmail' => "{$marker}-{$tag}@example.test",
            'date' => DATE,
            'time' => $time,
            'serviceId' => $serviceId,
            'quantity' => 1,
        ]);
        return ['ok' => true, 'id' => (int)$reservation->id, 'error' => ''];
    } catch (\Throwable $e) {
        return ['ok' => false, 'id' => null, 'error' => get_class($e) . ': ' . $e->getMessage()];
    }
};

$purge();
echo "Resource-only rental (#161), date " . DATE . "\n";

try {
    echo "\nSetup\n";
    $hours = [];
    foreach (range(1, 7) as $day) {
        $hours[$day] = ['enabled' => true, 'start' => '09:00', 'end' => '12:00', 'breakStart' => null, 'breakEnd' => null, 'capacity' => null];
    }
    $schedule = new Schedule();
    $schedule->title = PREFIX . ' Room hours';
    $schedule->workingHours = $hours;
    $saveOrFail($schedule, 'schedule');

    $room = new BookableResource();
    $room->title = PREFIX . ' Room';
    $room->quantity = 2;
    $saveOrFail($room, 'room');
    $plugin->getResources()->setSchedulesForResource($room->id, [$schedule->id]);

    $services = [];
    foreach (['Rental', 'Workshop'] as $label) {
        $service = new Service();
        $service->title = PREFIX . " {$label}";
        $service->duration = 60;
        $service->bufferBefore = 0;
        $service->bufferAfter = 0;
        $saveOrFail($service, "service {$label}");
        $plugin->getResources()->setRequirementsForService($service->id, [['resourceId' => $room->id, 'quantity' => 1, 'perSeat' => false]]);
        $services[$label] = $service->id;
    }
    [$rental, $workshop] = [$services['Rental'], $services['Workshop']];
    $check('both services are resource-only', $plugin->getResources()->isResourceOnlyService($rental) && $plugin->getResources()->isResourceOnlyService($workshop));

    echo "\nRead path\n";
    $check('slots come from the room hours: 09:00, 10:00, 11:00', $times($rental) === ['09:00', '10:00', '11:00'], json_encode($times($rental)));
    $check('the other service sees the same slots', $times($workshop) === ['09:00', '10:00', '11:00']);

    echo "\nWrite path and cross-service blocking\n";
    $first = $book($rental, '10:00', 'r1');
    $check('a rental at 10:00 books', $first['ok'], $first['error']);
    $row = $first['ok'] ? ReservationResourceRecord::findOne(['reservationId' => $first['id'], 'resourceId' => $room->id]) : null;
    $check('the booking holds 1 unit of the room', $row !== null && (int)$row->quantity === 1);
    $check('10:00 stays open: 1 of 2 units is free', in_array('10:00', $times($workshop), true));

    $second = $book($workshop, '10:00', 'w1');
    $check('a workshop at 10:00, through the other service, books the last unit', $second['ok'], $second['error']);
    $check('10:00 is gone for the rental service', !in_array('10:00', $times($rental), true), json_encode($times($rental)));
    $check('10:00 is gone for the workshop service', !in_array('10:00', $times($workshop), true));
    $check('09:00 and 11:00 stay open', $times($rental) === ['09:00', '11:00']);

    $third = $book($rental, '10:00', 'r2');
    $check('a third booking at 10:00 is refused', !$third['ok'] && str_contains($third['error'], 'Conflict'), $third['error']);
    $check('isSlotAvailable agrees', !$plugin->getAvailability()->isSlotAvailable(DATE, '10:00', '11:00', null, null, $rental, 1, null, 0, null, true));

    echo "\nCancellation\n";
    $plugin->getBooking()->cancelReservation($first['id'], 'live test');
    $check('after one cancellation 10:00 is open again, for both services', in_array('10:00', $times($rental), true) && in_array('10:00', $times($workshop), true));
    $again = $book($workshop, '10:00', 'w2');
    $check('the released unit can be booked again', $again['ok'], $again['error']);

    echo "\nConcurrency: 6 parallel bookings for the 2 units at 11:00, through both services\n";
    $worker = __DIR__ . '/support/book-worker.php';
    $procs = [];
    for ($i = 0; $i < 6; $i++) {
        $serviceId = $i % 2 === 0 ? $rental : $workshop;
        $cmd = sprintf('php %s %d %s %s %s', escapeshellarg($worker), $serviceId, DATE, '11:00', escapeshellarg("{$marker}-race{$i}@example.test"));
        $procs[] = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes) ?: null;
        $outputs[] = $pipes;
    }
    $results = [];
    foreach ($procs as $i => $proc) {
        $results[] = trim(stream_get_contents($outputs[$i][1]));
        proc_close($proc);
    }
    $accepted = count(array_filter($results, fn($r) => str_starts_with($r, 'ok ')));
    $check('exactly 2 of 6 are accepted', $accepted === 2, json_encode($results));
    $held = (int)(new \craft\db\Query())
        ->from(['rr' => ReservationResourceRecord::tableName()])
        ->innerJoin(['r' => '{{%booked_reservations}}'], '[[r.id]] = [[rr.reservationId]]')
        ->where(['rr.resourceId' => $room->id, 'r.bookingDate' => DATE, 'r.startTime' => ['11:00', '11:00:00'], 'r.status' => ['confirmed', 'pending']])
        ->sum('rr.quantity');
    $check('the room holds exactly 2 units at 11:00', $held === 2, (string)$held);
    $check('the refusals are conflicts, not crashes', count(array_filter($results, fn($r) => str_contains($r, 'BookingConflictException'))) === 4, json_encode($results));
} catch (\Throwable $e) {
    $check('no exception', false, get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    $purge();
    $left = (int)(new \craft\db\Query())->from('{{%booked_reservations}}')->where(['like', 'userEmail', 'res161-%', false])->count();
    $check('cleanup left no bookings behind', $left === 0, (string)$left);
}

echo "\npassed {$pass}, failed {$fail}\n";
exit($fail > 0 ? 1 : 0);
