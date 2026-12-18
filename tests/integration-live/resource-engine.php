<?php

/**
 * Live check for the resource engine beyond the plain rental (#147):
 * employee + room (#162), per-seat units and quantity changes (#163),
 * whole-day, multi-day, buffers and blackouts (#164), reschedule and restore
 * (#165), and soft locks (#166). Read path and write path are checked together.
 *
 * Each section has its own resources, so one failure does not cascade.
 * Self-cleaning, also after a failure.
 *
 * Usage (from the Craft project root, DDEV):
 *   ddev exec php plugins/craft-booked/tests/integration-live/resource-engine.php
 */

require dirname(__DIR__, 4) . '/bootstrap.php';
/** @var \craft\console\Application $app */
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';
require __DIR__ . '/support/reservations.php';

use anvildev\booked\Booked;
use anvildev\booked\elements\BlackoutDate;
use anvildev\booked\elements\BookableResource;
use anvildev\booked\elements\Employee;
use anvildev\booked\elements\EventDate;
use anvildev\booked\elements\Reservation;
use anvildev\booked\elements\Schedule;
use anvildev\booked\elements\Service;
use anvildev\booked\records\SoftLockRecord;
use craft\db\Query;

const PREFIX = 'RES147';
const DATE = '2031-03-11'; // a Tuesday

$plugin = Booked::getInstance();
$resources = $plugin->getResources();
$elements = Craft::$app->getElements();
$marker = 'res147-' . bin2hex(random_bytes(4));

$pass = $fail = 0;
$check = function(string $label, bool $condition, mixed $detail = '') use (&$pass, &$fail): void {
    echo $condition ? "  \u{2713} {$label}\n" : "  \u{2717} {$label} — " . json_encode($detail) . "\n";
    $condition ? $pass++ : $fail++;
};

$purge = function() use ($elements): void {
    SoftLockRecord::deleteAll(['serviceId' => Service::find()->siteId('*')->status(null)->title(PREFIX . '*')->ids()]);
    bookedPurgeReservations(['like', 'userEmail', 'res147-%', false]);
    foreach ([BlackoutDate::class, EventDate::class, Service::class, BookableResource::class, Employee::class, Schedule::class] as $class) {
        foreach ($class::find()->siteId('*')->status(null)->trashed(null)->all() as $element) {
            if (str_starts_with((string)$element->title, PREFIX)) {
                $elements->deleteElement($element, true);
            }
        }
    }
};

$save = function($element, string $title) use ($elements) {
    $element->title = PREFIX . " {$title}";
    if (!$elements->saveElement($element)) {
        throw new RuntimeException("could not save {$title}: " . json_encode($element->getErrors()));
    }
    return $element;
};
$hours = fn(string $start, string $end, ?int $capacity = null): array => array_fill_keys(range(1, 7), [
    'enabled' => true, 'start' => $start, 'end' => $end, 'breakStart' => null, 'breakEnd' => null, 'capacity' => $capacity,
]);
$schedule = fn(string $title, string $start = '09:00', string $end = '12:00', ?int $capacity = null) => $save(new Schedule(['workingHours' => $hours($start, $end, $capacity)]), $title);
$open = $schedule('Open 9-12');
$room = function(string $title, int $quantity = 1) use ($save, $resources, $open): BookableResource {
    $resource = $save(new BookableResource(['quantity' => $quantity]), $title);
    $resources->setSchedulesForResource($resource->id, [$open->id]);
    return $resource;
};
$service = function(string $title, BookableResource $resource, array $config = [], int $units = 1, bool $perSeat = false) use ($save, $resources): Service {
    $service = $save(new Service($config + ['duration' => 60, 'bufferBefore' => 0, 'bufferAfter' => 0]), $title);
    $resources->setRequirementsForService($service->id, [['resourceId' => $resource->id, 'quantity' => $units, 'perSeat' => $perSeat]]);
    return $service;
};
$slots = function(Service $service, int $quantity = 1, ?int $employeeId = null, ?string $token = null) use ($plugin): array {
    $plugin->getAvailability()->clearSlotCache();
    return array_column($plugin->getAvailability()->getAvailableSlots(DATE, $employeeId, null, $service->id, $quantity, null, $token), null, 'time');
};
$times = fn(...$args): array => array_keys($slots(...$args));
$n = 0;
$book = function(Service $service, string $time, array $extra = []) use ($plugin, $marker, &$n): Reservation|string {
    $n++;
    try {
        return $plugin->getBooking()->createReservation($extra + [
            'userName' => PREFIX, 'userEmail' => "{$marker}-{$n}@example.test", 'bookingDate' => DATE,
            'startTime' => $time, 'serviceId' => $service->id, 'quantity' => 1,
        ]);
    } catch (\Throwable $e) {
        return get_class($e) . ': ' . $e->getMessage();
    }
};
$attempt = function(callable $fn): string {
    try {
        return $fn() === false ? 'refused' : 'ok';
    } catch (\Throwable $e) {
        return get_class($e) . ': ' . $e->getMessage();
    }
};
$units = fn(Reservation $reservation): int => (int)(new Query())->from('{{%booked_reservation_resources}}')->where(['reservationId' => $reservation->id])->sum('quantity');
$isBooked = fn($result): bool => $result instanceof Reservation;

try {
    echo "Employee and room (#162)\n";
    $r = $room('Treatment room');
    $massage = $service('Massage', $r);
    $staff = [];
    foreach (['Ann', 'Bo'] as $name) {
        $staff[$name] = $save(new Employee(['email' => "res147-{$name}@example.test", 'serviceIds' => [$massage->id], 'workingHours' => array_fill_keys(range(1, 7), ['enabled' => false])]), $name);
        $plugin->getScheduleAssignment()->setSchedulesForEmployee($staff[$name]->id, [$open->id]);
    }
    $check('slots need a person and the room', $times($massage) === ['09:00', '10:00', '11:00'], $times($massage));
    $first = $book($massage, '10:00');
    $check('"any available" assigns an employee', $isBooked($first) && $first->employeeId !== null, $first);
    $free = $staff['Ann']->id === ($first->employeeId ?? null) ? $staff['Bo'] : $staff['Ann'];
    $check('the second employee is free but the room is full: no slot', !in_array('10:00', $times($massage, 1, $free->id), true));
    $check('a booking for that free employee is refused', !$isBooked($book($massage, '10:00', ['employeeId' => $free->id])));
    $check('so is "any available"', !$isBooked($book($massage, '10:00')));

    $groupHours = $schedule('Group hours', '09:00', '12:00', 8);
    $mats = $room('Group mats', 5);
    $group = $service('Group', $mats, [], 1, true);
    $coach = $save(new Employee(['email' => 'res147-coach@example.test', 'serviceIds' => [$group->id], 'workingHours' => array_fill_keys(range(1, 7), ['enabled' => false])]), 'Coach');
    $plugin->getScheduleAssignment()->setSchedulesForEmployee($coach->id, [$groupHours->id]);
    $check('the merged slot offers min(8 seats, 5 mats)', ($slots($group)['09:00']['availableCapacity'] ?? null) === 5, $slots($group)['09:00'] ?? null);
    $check('a party of 6 is refused, 5 is accepted', !$isBooked($book($group, '09:00', ['quantity' => 6])) && $isBooked($book($group, '09:00', ['quantity' => 5])));

    echo "\nPer seat and quantity changes (#163)\n";
    $pool = $room('Mats', 10);
    $yoga = $service('Yoga', $pool, [], 1, true);
    $hire = $service('Hire', $pool, [], 4);
    $class = $book($yoga, '09:00', ['quantity' => 6]);
    $check('6 people hold 6 mats', $isBooked($class) && $units($class) === 6, $class);
    $check('4 mats are left: the class offers 4 seats', ($slots($yoga)['09:00']['availableCapacity'] ?? null) === 4);
    $check('a party of 5 sees no slot', !in_array('09:00', $times($yoga, 5), true));
    $hired = $book($hire, '09:00', ['quantity' => 3]);
    $check('a per-booking need of 4 ignores the party size', $isBooked($hired) && $units($hired) === 4, $hired);
    $result = $attempt(fn() => $plugin->getBooking()->increaseQuantity($class->id, 1));
    $check('an increase without free mats is refused', $result !== 'ok' && $units($class) === 6, $result);
    $check('a reduction frees mats', $attempt(fn() => $plugin->getBooking()->reduceQuantity($class->id, 2)) === 'ok' && $units($class) === 4, $units($class));
    $check('then the increase works', $attempt(fn() => $plugin->getBooking()->increaseQuantity($class->id, 1)) === 'ok' && $units($class) === 5, $units($class));

    echo "\nWhole-day, multi-day, buffers, blackouts (#164)\n";
    foreach (['null' => null, 'an empty string' => ''] as $label => $noTime) {
        $hall = $room("Hall {$label}");
        $hourly = $service("Hourly {$label}", $hall);
        bookedSeedReservation(['userEmail' => "{$marker}-day@example.test", 'bookingDate' => DATE, 'startTime' => $noTime, 'endTime' => $noTime, 'serviceId' => $hourly->id, 'confirmationToken' => "{$marker}-{$label}"]);
        $check("a whole-day booking with {$label} as time blocks every slot", $times($hourly) === [], $times($hourly));
    }
    $cabin = $room('Cabin');
    $stay = $service('Stay', $cabin, ['durationType' => 'days', 'duration' => 2]);
    $visit = $service('Visit', $cabin);
    $multi = $plugin->getMultiDayAvailability();
    $check('a free cabin can be booked for 2 days from any day', count($multi->getAvailableStartDates('2031-03-10', '2031-03-13', $stay->id)) === 4, $multi->getAvailableStartDates('2031-03-10', '2031-03-13', $stay->id));
    $visited = $book($visit, '10:00');
    $check('an hourly visit on the 11th blocks stays that include it', $multi->getAvailableStartDates('2031-03-10', '2031-03-13', $stay->id) === ['2031-03-12', '2031-03-13'], $multi->getAvailableStartDates('2031-03-10', '2031-03-13', $stay->id));
    $plugin->getBooking()->cancelReservation($visited->id);
    $stayed = $book($stay, '', ['startTime' => null, 'bookingDate' => '2031-03-10', 'endDate' => '2031-03-11']);
    $check('a 2-day stay books', $isBooked($stayed), $stayed);
    $check('and blocks the hourly visits on its second day', $times($visit) === [], $times($visit));

    $studio = $room('Studio');
    $messy = $service('Messy', $studio, ['bufferAfter' => 30]);
    $short = $service('Short', $studio, ['duration' => 30]);
    $book($messy, '09:00');
    $check('the cleaning time after one service blocks the other service', $times($short) === ['10:30', '11:00', '11:30'], $times($short));

    $repair = $room('Under repair');
    $blocked = $service('Blocked', $repair);
    $other = $service('Other room', $room('Fine room'));
    $blackout = $save(new BlackoutDate(['startDate' => DATE, 'endDate' => DATE, 'resourceIds' => [$repair->id]]), 'Repair');
    $check('a blacked-out resource gives no slots', $times($blocked) === [], $times($blocked));
    $check('the rest of the business stays open', $times($other) === ['09:00', '10:00', '11:00'], $times($other));
    $staffOnly = $save(new Service(['duration' => 60, 'bufferBefore' => 0, 'bufferAfter' => 0]), 'Staff only');
    $carla = $save(new Employee(['email' => 'res147-carla@example.test', 'serviceIds' => [$staffOnly->id], 'workingHours' => array_fill_keys(range(1, 7), ['enabled' => false])]), 'Carla');
    $plugin->getScheduleAssignment()->setSchedulesForEmployee($carla->id, [$open->id]);
    $check('staff of a service without resources keep working', $times($staffOnly) === ['09:00', '10:00', '11:00'], $times($staffOnly));
    $elements->saveElement(BlackoutDate::find()->siteId('*')->id($blackout->id)->one());
    $check('a plain re-save does not turn it into a global blackout', $times($other) === ['09:00', '10:00', '11:00'] && $times($blocked) === []);
    $save(new BlackoutDate(['startDate' => DATE, 'endDate' => DATE, 'employeeIds' => [$staff['Ann']->id]]), 'Holiday');
    $check('an employee on holiday does not close a room', $times($other) === ['09:00', '10:00', '11:00'], $times($other));

    echo "\nReschedule, restore, re-confirm (#165)\n";
    $desk = $room('Desk');
    $a = $service('Desk A', $desk);
    $b = $service('Desk B', $desk);
    $mine = $book($a, '09:00');
    $theirs = $book($b, '10:00');
    $move = fn(string $start, string $end) => $attempt(fn() => $plugin->getBooking()->updateReservation($mine->id, ['bookingDate' => DATE, 'startTime' => $start, 'endTime' => $end]));
    $check('moving to its own slot works', ($result = $move('09:00', '10:00')) === 'ok', $result);
    $check('moving onto the other service\'s booking is refused', str_contains($move('10:00', '11:00'), 'Conflict'));
    $check('moving to a free slot works and frees the old one', $move('11:00', '12:00') === 'ok' && $times($a) === ['09:00'], $times($a));
    $direct = Reservation::find()->siteId('*')->id($mine->id)->one();
    $direct->startTime = '10:00';
    $direct->endTime = '11:00';
    $check('a direct element save (CP form) is refused too', str_contains($attempt(fn() => $direct->save()), 'Conflict'));
    $direct->skipResourceCheck = true;
    $check('unless an admin overrides it', $attempt(fn() => $direct->save()) === 'ok');
    $move('11:00', '12:00');
    $elements->deleteElement(Reservation::find()->siteId('*')->id($theirs->id)->one());
    $taker = $book($a, '10:00');
    $check('a trashed booking frees its unit', $isBooked($taker), $taker);
    $trashed = Reservation::find()->siteId('*')->trashed()->status(null)->id($theirs->id)->one();
    $check('its restore is refused with a reason', !$elements->restoreElement($trashed) && $trashed->hasErrors('serviceId'), $trashed->getErrors());
    $plugin->getBooking()->cancelReservation($taker->id);
    $trashed = Reservation::find()->siteId('*')->trashed()->status(null)->id($theirs->id)->one();
    $check('once the unit is free the restore works', $elements->restoreElement($trashed));
    $result = $attempt(fn() => $plugin->getBooking()->updateReservation($taker->id, ['status' => 'confirmed']));
    $check('re-confirming a cancelled booking on a full room is refused', str_contains($result, 'Conflict'), $result);

    echo "\nNo-show keeps the room, the same as the employee (#180)\n";
    $noShowRoom = $room('No-show room');
    $session = $service('No-show session', $noShowRoom);
    $missed = $book($session, '09:00');
    $fresh = fn() => Reservation::find()->siteId('*')->id($missed->id)->one();
    if (!$isBooked($missed) || !$isBooked($stayed) || !$fresh()->markAsNoShow()) {
        $check('the no-show fixtures book', false, [$missed, $stayed]);
    } else {
        $check('a no-show keeps its slot', !in_array('09:00', $times($session), true), $times($session));
        $check('a booking on its slot is refused', !$isBooked($book($session, '09:00')));
        $result = $attempt(fn() => $plugin->getBooking()->updateReservation($missed->id, ['status' => 'confirmed']));
        $check('back to confirmed without a conflict', $result === 'ok' && $fresh()->status === 'confirmed', $result);
        $plugin->getBooking()->cancelReservation($missed->id);
        $check('a cancellation frees it', in_array('09:00', $times($session), true), $times($session));

        // A no-show from before 1.11.1 freed its room, and someone took it.
        $old = $book($session, '10:00');
        Reservation::find()->siteId('*')->id($old->id)->one()->markAsNoShow();
        $taken = $book($session, '11:00');
        Craft::$app->getDb()->createCommand()->update('{{%booked_reservations}}', ['startTime' => '10:00:00', 'endTime' => '11:00:00'], ['id' => $taken->id])->execute();
        $result = $attempt(fn() => $plugin->getBooking()->updateReservation($old->id, ['status' => 'confirmed']));
        $check('an old no-show whose room was taken is refused when re-confirmed', str_contains($result, 'Conflict'), $result);

        $staying = Reservation::find()->siteId('*')->id($stayed->id)->one();
        $marked = $staying->markAsNoShow();
        $starts = $multi->getAvailableStartDates('2031-03-09', '2031-03-12', $stay->id);
        $check('a multi-day no-show keeps its days', $marked && !in_array('2031-03-10', $starts, true), $starts);
    }

    $event = $save(new EventDate(['eventDate' => DATE, 'startTime' => '18:00', 'endTime' => '19:00', 'capacity' => 1]), 'No-show event');
    $ticket = $book($session, '', ['eventDateId' => $event->id, 'serviceId' => null, 'startTime' => '18:00', 'endTime' => '19:00']);
    // Set directly: an event booking cannot be re-saved on a full event (#187).
    $ticketMarked = $isBooked($ticket) && Craft::$app->getDb()->createCommand()->update('{{%booked_reservations}}', ['status' => 'no_show'], ['id' => $ticket->id])->execute() === 1;
    $remaining = $plugin->getEventDate()->getRemainingCapacity($event->id);
    $check('an event no-show keeps its seat', $ticketMarked && $remaining === 0, [$ticket, $remaining]);

    echo "\nSoft locks (#166)\n";
    $booth = $room('Booth', 2);
    $x = $service('Booth X', $booth);
    $y = $service('Booth Y', $booth);
    $lock = fn(Service $service) => $plugin->getSoftLock()->createLock(['date' => DATE, 'startTime' => '09:00', 'endTime' => '10:00', 'serviceId' => $service->id]);
    $token = $lock($x);
    $check('one hold of 2 units leaves the slot open for both services', is_string($token) && in_array('09:00', $times($x), true) && in_array('09:00', $times($y), true));
    $second = $lock($y);
    $check('two holds, through two services, hide the slot', is_string($second) && !in_array('09:00', $times($x), true) && !in_array('09:00', $times($y), true));
    $check('a third hold is refused', $lock($x) === false);
    $check('the holder still sees its own slot', in_array('09:00', $times($x, 1, null, $token), true));
    $check('a booking without a hold is refused, the holder\'s is accepted', !$isBooked($book($y, '09:00')) && $isBooked($held = $book($x, '09:00', ['softLockToken' => $token])), $held ?? null);
    SoftLockRecord::updateAll(['expiresAt' => '2020-01-01 00:00:00'], ['serviceId' => [$x->id, $y->id]]);
    $check('an expired hold does not block', in_array('09:00', $times($y), true));

    echo "\nAdding a room to a service that has bookings\n";
    $late = $room('Late room');
    $existing = $service('Existing', $room('Old room'));
    $early = $book($existing, '09:00');
    $resources->setRequirementsForService($existing->id, [['resourceId' => $late->id]]);
    $check('its upcoming bookings hold the new room', $times($service('Newcomer', $late)) === ['10:00', '11:00']);
} catch (\Throwable $e) {
    $check('no exception', false, get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    $purge();
}

echo "\npassed {$pass}, failed {$fail}\n";
exit($fail > 0 ? 1 : 0);
