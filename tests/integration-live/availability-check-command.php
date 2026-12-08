<?php

/**
 * Live check of `craft booked/availability/check` for a service that needs a
 * resource and has no staff (#175). The command must show the resource and
 * give the same slots as the engine, also after a booking takes one hour.
 *
 * Self-cleaning, also after a failure.
 *
 * Usage (from the Craft project root, DDEV):
 *   ddev exec php plugins/craft-booked/tests/integration-live/availability-check-command.php
 */

require dirname(__DIR__, 4) . '/bootstrap.php';
/** @var \craft\console\Application $app */
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';
require __DIR__ . '/support/reservations.php';

use anvildev\booked\Booked;
use anvildev\booked\elements\BookableResource;
use anvildev\booked\elements\Reservation;
use anvildev\booked\elements\Schedule;
use anvildev\booked\elements\Service;

const PREFIX = 'CHK175';
const DATE = '2031-08-05'; // a Tuesday

$plugin = Booked::getInstance();
$resources = $plugin->getResources();
$elements = Craft::$app->getElements();
$marker = 'chk175-' . bin2hex(random_bytes(4));

$pass = $fail = 0;
$check = function(string $label, bool $condition, mixed $detail = '') use (&$pass, &$fail): void {
    echo $condition ? "  \u{2713} {$label}\n" : "  \u{2717} {$label} — " . json_encode($detail) . "\n";
    $condition ? $pass++ : $fail++;
};

$purge = function() use ($elements): void {
    bookedPurgeReservations(['like', 'userEmail', 'chk175-%', false]);
    foreach ([Service::class, BookableResource::class, Schedule::class] as $class) {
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
/** Run the real console command in a separate process, as an admin would. */
$command = function(int $serviceId): string {
    $root = dirname(__DIR__, 4);
    exec('php ' . escapeshellarg("{$root}/craft") . ' booked/availability/check --service=' . $serviceId . ' --date=' . DATE . ' --color=0 2>&1', $lines);
    return implode("\n", $lines);
};
$engine = function(Service $service) use ($plugin): array {
    $plugin->getAvailability()->clearSlotCache();
    return array_column($plugin->getAvailability()->getAvailableSlots(DATE, null, null, $service->id), 'time');
};
$total = fn(string $output): ?int => preg_match('/Total: (\d+) slot/', $output, $m) ? (int)$m[1] : null;

try {
    echo "Resource-only service (#175)\n";
    $hours = array_fill_keys(range(1, 7), ['enabled' => true, 'start' => '09:00', 'end' => '12:00', 'breakStart' => null, 'breakEnd' => null, 'capacity' => null]);
    $schedule = $save(new Schedule(['workingHours' => $hours]), 'Open 9-12');
    $room = $save(new BookableResource(['quantity' => 1]), 'Room');
    $resources->setSchedulesForResource($room->id, [$schedule->id]);
    $rent = $save(new Service(['duration' => 60, 'bufferBefore' => 0, 'bufferAfter' => 0]), 'Rent');
    $resources->setRequirementsForService($rent->id, [['resourceId' => $room->id, 'quantity' => 1, 'perSeat' => false]]);

    $output = $command($rent->id);
    $slots = $engine($rent);
    $check('the engine offers 3 slots', count($slots) === 3, $slots);
    $check('the command names the source', str_contains($output, 'Opening hours of the resources'), $output);
    $check('it does not say "No working hours"', !str_contains($output, 'No working hours'), $output);
    $check('it shows the room and its opening hours', str_contains($output, PREFIX . ' Room') && str_contains($output, 'Open: 09:00–12:00'), $output);
    $check('step 1 shows the shared opening hours', (bool)preg_match('/no staff\)\n\s+09:00–12:00/u', $output), $output);
    $check('its final result matches the engine', $total($output) === count($slots), [$total($output), $slots]);

    $booked = $plugin->getBooking()->createReservation([
        'userName' => PREFIX, 'userEmail' => "{$marker}@example.test", 'bookingDate' => DATE,
        'startTime' => '10:00', 'serviceId' => $rent->id, 'quantity' => 1,
    ]);
    $output = $command($rent->id);
    $slots = $engine($rent);
    $check('a booking takes 10:00', $booked instanceof Reservation && !in_array('10:00', $slots, true), $slots);
    $check('the command shows the taken hour', str_contains($output, 'Taken 10:00–11:00: 1 unit(s)'), $output);
    $check('and still matches the engine', $total($output) === count($slots), [$total($output), $slots]);

    $rent->enabled = false;
    $elements->saveElement($rent);
    $output = $command($rent->id);
    $check('a disabled service is found and named as disabled', str_contains($output, 'The service is disabled'), $output);
    $check('and has no slots', $total($output) === null && str_contains($output, 'No available slots'), $output);
} catch (\Throwable $e) {
    $check('no exception', false, get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    $purge();
}

echo "\npassed {$pass}, failed {$fail}\n";
exit($fail > 0 ? 1 : 0);
