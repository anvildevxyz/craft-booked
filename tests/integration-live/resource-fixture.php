<?php

/**
 * Fixture CLI for the resources CP browser E2E (#160).
 *
 *   ddev exec php plugins/craft-booked/tests/integration-live/resource-fixture.php hold <resourceId>
 *   ddev exec php plugins/craft-booked/tests/integration-live/resource-fixture.php release
 *   ddev exec php plugins/craft-booked/tests/integration-live/resource-fixture.php rental
 *   ddev exec php plugins/craft-booked/tests/integration-live/resource-fixture.php pair <rentalId> <workshopId> <date>
 *   ddev exec php plugins/craft-booked/tests/integration-live/resource-fixture.php time <reservationId>
 *   ddev exec php plugins/craft-booked/tests/integration-live/resource-fixture.php purge
 *
 * `hold` makes one future confirmed booking that holds one unit of the resource.
 * `rental` makes one room (09:00–12:00) that two staff-less services share, and
 * prints their ids and a bookable date as JSON. An employee is on holiday on
 * that date. `pair` books the room through both services: the rental at 09:00
 * and the workshop at 10:00, and prints both booking ids as JSON. `time` prints
 * the start time of a booking. `release` removes the bookings. `purge` also removes every resource and
 * service whose title starts with the E2E prefix.
 */

require dirname(__DIR__, 4) . '/bootstrap.php';
/** @var \craft\console\Application $app */
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';
require __DIR__ . '/support/reservations.php';

use anvildev\booked\Booked;
use anvildev\booked\elements\BlackoutDate;
use anvildev\booked\elements\BookableResource;
use anvildev\booked\elements\Employee;
use anvildev\booked\elements\Schedule;
use anvildev\booked\elements\Service;
use anvildev\booked\records\ReservationResourceRecord;

const E2E_PREFIX = 'E2E Resource';
const E2E_MARKER = 'res160e2e-';

$elements = Craft::$app->getElements();

$release = fn(): int => bookedPurgeReservations(['or', ['like', 'confirmationToken', E2E_MARKER . '%', false], ['like', 'userEmail', E2E_MARKER . '%', false]]);

switch ($argv[1] ?? '') {
    case 'hold':
        $resourceId = (int)($argv[2] ?? 0);
        if (!BookableResource::find()->siteId('*')->status(null)->id($resourceId)->exists()) {
            fwrite(STDERR, "Resource {$resourceId} not found\n");
            exit(1);
        }
        $service = Service::find()->siteId('*')->status(null)->title(E2E_PREFIX . ' Service')->one();
        if (!$service) {
            $service = new Service();
            $service->title = E2E_PREFIX . ' Service';
            $service->duration = 60;
            $elements->saveElement($service, false);
        }
        $reservation = bookedSeedReservation([
            'userName' => E2E_PREFIX . ' hold',
            'bookingDate' => (new DateTime('+14 days'))->format('Y-m-d'),
            'startTime' => '10:00',
            'endTime' => '11:00',
            'serviceId' => $service->id,
            'confirmationToken' => E2E_MARKER . bin2hex(random_bytes(6)),
        ]);
        $row = new ReservationResourceRecord();
        $row->reservationId = (int)$reservation->id;
        $row->resourceId = $resourceId;
        $row->quantity = 1;
        $row->save(false);
        echo "holding resource {$resourceId} with booking {$reservation->id}\n";
        break;

    case 'rental':
        $schedule = new Schedule();
        $schedule->title = E2E_PREFIX . ' Hours';
        $schedule->workingHours = array_fill_keys(range(1, 7), ['enabled' => true, 'start' => '09:00', 'end' => '12:00', 'breakStart' => null, 'breakEnd' => null, 'capacity' => null]);
        $elements->saveElement($schedule, false);
        $room = new BookableResource();
        $room->title = E2E_PREFIX . ' Room';
        $elements->saveElement($room, false);
        Booked::getInstance()->getResources()->setSchedulesForResource($room->id, [$schedule->id]);
        $ids = [];
        foreach (['rental', 'workshop'] as $name) {
            $service = new Service();
            $service->title = E2E_PREFIX . " {$name}";
            $service->duration = 60;
            $elements->saveElement($service, false);
            Booked::getInstance()->getResources()->setRequirementsForService($service->id, [['resourceId' => $room->id]]);
            $ids[$name] = $service->id;
        }
        // Somebody's day off must not close the room's calendar.
        $date = (new DateTime('+14 days'))->format('Y-m-d');
        $employee = new Employee(['title' => E2E_PREFIX . ' Employee', 'email' => E2E_MARKER . 'staff@example.test']);
        $elements->saveElement($employee, false);
        $elements->saveElement(new BlackoutDate(['title' => E2E_PREFIX . ' Holiday', 'startDate' => $date, 'endDate' => $date, 'employeeIds' => [$employee->id]]), false);
        Craft::$app->getCache()->flush();
        echo json_encode($ids + ['room' => $room->id, 'date' => $date]);
        break;

    case 'pair':
        $pair = [];
        foreach (['rental' => [(int)($argv[2] ?? 0), '09:00', '10:00'], 'workshop' => [(int)($argv[3] ?? 0), '10:00', '11:00']] as $name => [$serviceId, $start, $end]) {
            $pair[$name] = bookedSeedReservation([
                'userName' => E2E_PREFIX . " {$name}",
                'userEmail' => E2E_MARKER . "{$name}@example.test",
                'bookingDate' => (string)($argv[4] ?? ''),
                'startTime' => $start,
                'endTime' => $end,
                'serviceId' => $serviceId,
            ])->id;
        }
        echo json_encode($pair);
        break;

    case 'time':
        echo (new \craft\db\Query())->select('startTime')->from('{{%booked_reservations}}')->where(['id' => (int)($argv[2] ?? 0)])->scalar();
        break;

    case 'requirements':
        echo json_encode(Booked::getInstance()->getResources()->getRequirements((int)($argv[2] ?? 0)));
        break;

    case 'release':
        echo 'released ' . $release() . " booking(s)\n";
        break;

    case 'purge':
        $release();
        foreach ([BlackoutDate::class, BookableResource::class, Service::class, Employee::class, Schedule::class] as $class) {
            foreach ($class::find()->siteId('*')->status(null)->trashed(null)->all() as $element) {
                if (str_starts_with((string)$element->title, E2E_PREFIX)) {
                    $elements->deleteElement($element, true);
                }
            }
        }
        echo "purged\n";
        break;

    default:
        fwrite(STDERR, "Usage: resource-fixture.php hold <resourceId> | rental | requirements <serviceId> | release | purge\n");
        exit(2);
}
