<?php

/**
 * Fixture CLI for the resources CP browser E2E (#160).
 *
 *   ddev exec php plugins/craft-booked/tests/integration-live/resource-fixture.php hold <resourceId>
 *   ddev exec php plugins/craft-booked/tests/integration-live/resource-fixture.php release
 *   ddev exec php plugins/craft-booked/tests/integration-live/resource-fixture.php purge
 *
 * `hold` makes one future confirmed booking that holds one unit of the resource.
 * `release` removes those bookings. `purge` also removes every resource and
 * service whose title starts with the E2E prefix.
 */

require dirname(__DIR__, 4) . '/bootstrap.php';
/** @var \craft\console\Application $app */
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';
require __DIR__ . '/support/reservations.php';

use anvildev\booked\elements\BookableResource;
use anvildev\booked\elements\Service;
use anvildev\booked\records\ReservationResourceRecord;

const E2E_PREFIX = 'E2E Resource';
const E2E_MARKER = 'res160e2e-';

$elements = Craft::$app->getElements();

$release = fn(): int => bookedPurgeReservations(['like', 'confirmationToken', E2E_MARKER . '%', false]);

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

    case 'release':
        echo 'released ' . $release() . " booking(s)\n";
        break;

    case 'purge':
        $release();
        foreach ([BookableResource::class, Service::class] as $class) {
            foreach ($class::find()->siteId('*')->status(null)->trashed(null)->all() as $element) {
                if (str_starts_with((string)$element->title, E2E_PREFIX)) {
                    $elements->deleteElement($element, true);
                }
            }
        }
        echo "purged\n";
        break;

    default:
        fwrite(STDERR, "Usage: resource-fixture.php hold <resourceId> | release | purge\n");
        exit(2);
}
