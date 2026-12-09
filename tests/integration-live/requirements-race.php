<?php

/**
 * Live check: a requirement change waits for a booking that is being saved
 * (#206).
 *
 * Before the fix, a booking of a service without resources took no lock. An
 * admin could add a room to the service while the booking was being saved.
 * The back-fill of units did not see the uncommitted booking, and the booking
 * did not claim the room: the room could be overbooked.
 *
 * The parent process takes the booking locks and saves a booking in an open
 * transaction. A child process adds a room requirement meanwhile. The child
 * must wait for the commit, and the booking must then hold a unit of the room.
 *
 * Self-cleaning, also after a failure.
 *
 * Usage (from the Craft project root, DDEV):
 *   ddev exec php plugins/craft-booked/tests/integration-live/requirements-race.php
 */

require dirname(__DIR__, 4) . '/bootstrap.php';
/** @var \craft\console\Application $app */
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';
require __DIR__ . '/support/reservations.php';

use anvildev\booked\Booked;
use anvildev\booked\elements\BookableResource;
use anvildev\booked\elements\Schedule;
use anvildev\booked\elements\Service;

const PREFIX = 'RACE206';
const DATE = '2031-06-10';
const HOLD_SECONDS = 3;

$plugin = Booked::getInstance();
$resources = $plugin->getResources();
$elements = Craft::$app->getElements();
$db = Craft::$app->getDb();

// The child: add the room to the service, and say when that was done.
if (($argv[1] ?? '') === 'child') {
    $resources->setRequirementsForService((int)$argv[2], [['resourceId' => (int)$argv[3]]]);
    echo microtime(true);
    exit(0);
}

$pass = $fail = 0;
$check = function(string $label, bool $condition, mixed $detail = '') use (&$pass, &$fail): void {
    echo $condition ? "  \u{2713} {$label}\n" : "  \u{2717} {$label} — " . json_encode($detail) . "\n";
    $condition ? $pass++ : $fail++;
};
$purge = function() use ($elements): void {
    bookedPurgeReservations(['like', 'userName', PREFIX . '%', false]);
    foreach ([Service::class, BookableResource::class, Schedule::class] as $class) {
        foreach ($class::find()->siteId('*')->status(null)->trashed(null)->all() as $element) {
            if (str_starts_with((string)$element->title, PREFIX)) {
                $elements->deleteElement($element, true);
            }
        }
    }
};
$save = function($element, string $title) use ($elements) {
    $element->title = PREFIX . ' ' . $title;
    if (!$elements->saveElement($element)) {
        throw new RuntimeException("could not save {$title}: " . json_encode($element->getErrors()));
    }
    return $element;
};

$purge();
$locks = [];
$transaction = null;

try {
    $hours = array_fill_keys(range(1, 7), ['enabled' => true, 'start' => '09:00', 'end' => '17:00', 'breakStart' => null, 'breakEnd' => null, 'capacity' => 5]);
    $schedule = $save(new Schedule(['workingHours' => $hours]), 'Hours');
    $service = $save(new Service(['duration' => 60]), 'Service');
    $plugin->getScheduleAssignment()->setSchedulesForService($service->id, [$schedule->id]);
    $room = $save(new BookableResource(['quantity' => 1]), 'Room');

    echo "A booking is being saved while an admin adds a room\n";
    // What BookingService does: the locks, then the transaction, then the save.
    $locks = $resources->acquireLocks((int)$service->id);
    $transaction = $db->beginTransaction();
    $booking = bookedSeedReservation([
        'userName' => PREFIX . ' booking',
        'bookingDate' => DATE,
        'startTime' => '10:00',
        'endTime' => '11:00',
        'serviceId' => $service->id,
    ]);

    $child = proc_open(
        [PHP_BINARY, __FILE__, 'child', (string)$service->id, (string)$room->id],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
    );
    sleep(HOLD_SECONDS);
    $transaction->commit();
    $transaction = null;
    $released = microtime(true);
    $resources->releaseLocks($locks);
    $locks = [];

    $childDone = (float)stream_get_contents($pipes[1]);
    $childError = trim((string)stream_get_contents($pipes[2]));
    proc_close($child);

    $check('the room change ran', $childDone > 0, $childError);
    $check('the room change waited for the booking to commit', $childDone >= $released, round($released - $childDone, 2) . ' s too early');
    $units = (int)(new \craft\db\Query())
        ->from('{{%booked_reservation_resources}}')
        ->where(['reservationId' => $booking->id, 'resourceId' => $room->id])
        ->sum('quantity');
    $check('the booking holds a unit of the room', $units === 1, $units);
} catch (\Throwable $e) {
    $check('no exception', false, get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    $transaction?->rollBack();
    $resources->releaseLocks($locks);
    $purge();
}

echo "\npassed {$pass}, failed {$fail}\n";
exit($fail > 0 ? 1 : 0);
