<?php

/**
 * Live check: a soft delete keeps an element's data for a restore (#197).
 *
 * Location, Employee, Schedule, Service, ServiceExtra, EventDate and
 * BlackoutDate deleted their own row (and join rows) on every delete, also a
 * move to the trash. A trashed element then no longer loaded, a restore gave
 * an element without its data, and foreign keys on those rows cascaded:
 * bookings lost their event, a blackout lost its scope, a schedule its
 * assignments. Now only a hard delete removes them, and a trashed blackout
 * does not block dates.
 *
 * Self-cleaning, also after a failure.
 *
 * Usage (from the Craft project root, DDEV):
 *   ddev exec php plugins/craft-booked/tests/integration-live/soft-delete-elements.php
 */

require dirname(__DIR__, 4) . '/bootstrap.php';
/** @var \craft\console\Application $app */
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';
require __DIR__ . '/support/reservations.php';

use anvildev\booked\Booked;
use anvildev\booked\elements\BlackoutDate;
use anvildev\booked\elements\Employee;
use anvildev\booked\elements\EventDate;
use anvildev\booked\elements\Location;
use anvildev\booked\elements\Schedule;
use anvildev\booked\elements\Service;
use anvildev\booked\elements\ServiceExtra;
use anvildev\booked\records\EmployeeManagerRecord;
use craft\db\Query;

const PREFIX = 'SOFT197';
const DATE = '2031-11-04';

$plugin = Booked::getInstance();
$elements = Craft::$app->getElements();
$marker = 'soft197-' . bin2hex(random_bytes(4));
$classes = [BlackoutDate::class, EventDate::class, ServiceExtra::class, Service::class, Schedule::class, Employee::class, Location::class];

$pass = $fail = 0;
$check = function(string $label, bool $condition, mixed $detail = '') use (&$pass, &$fail): void {
    echo $condition ? "  \u{2713} {$label}\n" : "  \u{2717} {$label} — " . json_encode($detail) . "\n";
    $condition ? $pass++ : $fail++;
};
$purge = function() use ($elements, $classes): void {
    bookedPurgeReservations(['like', 'userEmail', 'soft197-%', false]);
    foreach ($classes as $class) {
        foreach ($class::find()->siteId('*')->status(null)->trashed(null)->all() as $element) {
            if (str_starts_with((string)$element->title, PREFIX)) {
                $elements->deleteElement($element, true);
            }
        }
    }
    // Rows that an older build left without their record.
    $ids = (new Query())->select(['elementId'])->from('{{%elements_sites}}')->where(['like', 'title', PREFIX . '%', false])->column();
    if ($ids) {
        Craft::$app->getDb()->createCommand()->delete('{{%elements}}', ['id' => $ids])->execute();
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
$count = fn(string $table, array $where): int => (int)(new Query())->from($table)->where($where)->count();
$trash = fn($element) => $elements->deleteElement($element);
$restore = function(string $class, int $id) use ($elements) {
    $trashed = $class::find()->siteId('*')->status(null)->trashed()->id($id)->one();
    if ($trashed === null || !$elements->restoreElement($trashed)) {
        echo '    (restore of ' . $class . " #{$id} failed: " . ($trashed ? json_encode($trashed->getErrors()) : 'not in the trash') . ")\n";
        return null;
    }
    return $class::find()->siteId('*')->status(null)->id($id)->one();
};

try {
    $hours = array_fill_keys(range(1, 7), ['enabled' => true, 'start' => '09:00', 'end' => '17:00', 'breakStart' => null, 'breakEnd' => null, 'capacity' => null]);
    $location = $save(new Location(['addressLine1' => 'Main Street 1', 'timezone' => 'Europe/Zurich']), 'Location');
    $employee = $save(new Employee(['email' => "{$marker}-e@example.test", 'locationId' => $location->id]), 'Employee');
    $manager = $save(new Employee(['email' => "{$marker}-m@example.test"]), 'Manager');
    (new EmployeeManagerRecord(['employeeId' => $manager->id, 'managedEmployeeId' => $employee->id]))->save();
    $schedule = $save(new Schedule(['workingHours' => $hours]), 'Schedule');
    $plugin->getScheduleAssignment()->setSchedulesForEmployee($employee->id, [$schedule->id]);
    $service = $save(new Service(['duration' => 45, 'bufferBefore' => 0, 'bufferAfter' => 0]), 'Service');
    $plugin->getScheduleAssignment()->setSchedulesForService($service->id, [$schedule->id]);
    $extra = $save(new ServiceExtra(['price' => 12.5]), 'Extra');
    $event = $save(new EventDate(['eventDate' => DATE, 'startTime' => '18:00', 'endTime' => '19:00', 'capacity' => 10]), 'Event');
    $eventBooking = $plugin->getBooking()->createReservation(['userName' => PREFIX, 'userEmail' => "{$marker}-b@example.test", 'eventDateId' => $event->id, 'quantity' => 1]);
    $blackout = $save(new BlackoutDate(['startDate' => DATE, 'endDate' => DATE, 'locationIds' => [$location->id]]), 'Blackout');
    // An event with active bookings cannot be deleted; a cancelled one keeps its history.
    $plugin->getBooking()->cancelReservation($eventBooking->id);

    echo "Moving to the trash keeps the data\n";
    foreach ([$blackout, $event, $extra, $service, $schedule, $employee, $location] as $element) {
        $trash($element);
    }
    $check('the location row stays', $count('{{%booked_locations}}', ['id' => $location->id]) === 1);
    $check('the employee row and its manager stay', $count('{{%booked_employees}}', ['id' => $employee->id]) === 1
        && $count('{{%booked_employee_managers}}', ['managedEmployeeId' => $employee->id]) === 1);
    $check('the schedule row and both assignments stay', $count('{{%booked_schedules}}', ['id' => $schedule->id]) === 1
        && $count('{{%booked_employee_schedule_assignments}}', ['scheduleId' => $schedule->id]) === 1
        && $count('{{%booked_service_schedule_assignments}}', ['scheduleId' => $schedule->id]) === 1);
    $check('the service and extra rows stay', $count('{{%booked_services}}', ['id' => $service->id]) === 1
        && $count('{{%booked_service_extras}}', ['id' => $extra->id]) === 1);
    $eventLink = (new Query())->select(['eventDateId'])->from('{{%booked_reservations}}')->where(['id' => $eventBooking->id])->scalar();
    $check('a cancelled event booking keeps its event', (int)$eventLink === (int)$event->id, $eventLink);
    $check('the blackout keeps its scope', $count('{{%booked_blackout_dates_locations}}', ['blackoutDateId' => $blackout->id]) === 1);
    $check('a trashed blackout does not block the date', !$plugin->getBlackoutDate()->isDateBlackedOut(DATE, null, $location->id));
    echo "A save of the owner keeps the links to trashed elements\n";
    // The edit forms do not show trashed schedules or employees, so they post without them.
    $plugin->getScheduleAssignment()->setSchedulesForService($service->id, []);
    $plugin->getScheduleAssignment()->setSchedulesForEmployee($employee->id, []);
    $sync = new ReflectionMethod(\anvildev\booked\controllers\cp\EmployeesController::class, 'syncManagedEmployees');
    $sync->invoke(new \anvildev\booked\controllers\cp\EmployeesController('employees', Craft::$app), (int)$manager->id, []);
    $check('the service and employee keep their trashed schedule', $count('{{%booked_service_schedule_assignments}}', ['scheduleId' => $schedule->id]) === 1
        && $count('{{%booked_employee_schedule_assignments}}', ['scheduleId' => $schedule->id]) === 1);
    $check('the manager keeps a trashed employee', $count('{{%booked_employee_managers}}', ['managedEmployeeId' => $employee->id]) === 1);
    $check('a trashed location still loads from the trash', Location::find()->siteId('*')->trashed()->id($location->id)->one() !== null);

    echo "A restore brings back the data\n";
    $l = $restore(Location::class, (int)$location->id);
    $check('the location comes back with its address', $l?->addressLine1 === 'Main Street 1' && $l?->timezone === 'Europe/Zurich', $l?->addressLine1);
    $e = $restore(Employee::class, (int)$employee->id);
    $check('the employee comes back with its location', $e !== null && (int)$e->locationId === (int)$location->id, $e?->locationId);
    $s = $restore(Schedule::class, (int)$schedule->id);
    $check('the schedule comes back with its hours', $s !== null && ($s->workingHours[1]['start'] ?? null) === '09:00', $s?->workingHours[1] ?? null);
    $sv = $restore(Service::class, (int)$service->id);
    $check('the service comes back with its duration and schedule', $sv !== null && (int)$sv->duration === 45
        && array_map(fn($x) => (int)$x->id, $plugin->getScheduleAssignment()->getSchedulesForService($sv->id)) === [(int)$schedule->id]);
    $x = $restore(ServiceExtra::class, (int)$extra->id);
    $check('the extra comes back with its price', $x !== null && (float)$x->price === 12.5, $x?->price);
    $ev = $restore(EventDate::class, (int)$event->id);
    $check('the event comes back with its date', $ev?->eventDate === DATE, $ev?->eventDate);
    $b = $restore(BlackoutDate::class, (int)$blackout->id);
    $check('the blackout comes back scoped, not global', $b !== null && $b->getLocationIds() === [(int)$location->id], $b?->getLocationIds());
    $check('and blocks its location again', $plugin->getBlackoutDate()->isDateBlackedOut(DATE, null, $location->id));
    $check('but not another location', !$plugin->getBlackoutDate()->isDateBlackedOut(DATE, null, 999999));

    echo "A hard delete removes the data\n";
    $elements->deleteElement($b, true);
    $elements->deleteElement($l, true);
    $check('the blackout and its scope are gone', $count('{{%booked_blackout_dates}}', ['id' => $blackout->id]) === 0
        && $count('{{%booked_blackout_dates_locations}}', ['blackoutDateId' => $blackout->id]) === 0);
    $check('the location row is gone', $count('{{%booked_locations}}', ['id' => $location->id]) === 0);

    echo "Garbage collection removes the field layout of a service\n";
    $layout = new \craft\models\FieldLayout(['type' => \anvildev\booked\elements\Reservation::class]);
    $withForm = new Service(['duration' => 30]);
    $withForm->setReservationFieldLayout($layout);
    $save($withForm, 'With form');
    $layoutId = (int)$withForm->reservationFieldLayoutId;
    $trash($withForm);
    $check('the trashed service keeps its layout', $layoutId > 0 && $count('{{%fieldlayouts}}', ['id' => $layoutId, 'dateDeleted' => null]) === 1, $layoutId);
    // What GC does after the trash period: a direct delete of the element row, no afterDelete().
    Craft::$app->getDb()->createCommand()->delete('{{%elements}}', ['id' => $withForm->id])->execute();
    Craft::$app->getGc()->trigger(\craft\services\Gc::EVENT_RUN);
    $check('the GC run removes the orphaned layout', $count('{{%fieldlayouts}}', ['id' => $layoutId]) === 0);
} catch (\Throwable $e) {
    $check('no exception', false, get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    $purge();
}

echo "\npassed {$pass}, failed {$fail}\n";
exit($fail > 0 ? 1 : 0);
