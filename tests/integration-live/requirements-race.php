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

// A child process. It says "ready" first: the parent waits for that line, so
// a slow start cannot hide the race.
// - requirements: add a room to a service, then say when that was done.
// - rowlock: lock a service row as a booking (shared) or as a requirement
//   change (exclusive) does, with a 1 s timeout; say "locked" or "timeout".
if (in_array($argv[1] ?? '', ['requirements', 'rowlock'], true)) {
    echo "ready\n";
    if ($argv[1] === 'requirements') {
        $resources->setRequirementsForService((int)$argv[2], [['resourceId' => (int)$argv[3]]]);
        echo microtime(true);
        exit(0);
    }
    $db->createCommand('SET SESSION innodb_lock_wait_timeout = 1')->execute();
    $transaction = $db->beginTransaction();
    try {
        (new ReflectionMethod($resources, 'lockServiceRows'))->invoke($resources, [(int)$argv[2]], $argv[3] === 'exclusive');
        echo 'locked';
    } catch (\yii\db\Exception $e) {
        echo str_contains($e->getMessage(), 'Lock wait timeout') ? 'timeout' : $e->getMessage();
    }
    $transaction->rollBack();
    exit(0);
}

/** @return array{0: resource, 1: array<int, resource>} The child and its pipes, once it is ready */
$spawn = function(string ...$args): array {
    $child = proc_open([PHP_BINARY, __FILE__, ...$args], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (trim((string)fgets($pipes[1])) !== 'ready') {
        throw new RuntimeException('the child did not start: ' . stream_get_contents($pipes[2]));
    }
    return [$child, $pipes];
};
/** @return array{0: float, 1: string} When the child was done, and its errors */
$finish = function($child, array $pipes): array {
    $done = (float)stream_get_contents($pipes[1]);
    $errors = trim((string)stream_get_contents($pipes[2]));
    proc_close($child);
    return [$done, $errors];
};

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
$child = null;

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

    [$child, $pipes] = $spawn('requirements', (string)$service->id, (string)$room->id);
    sleep(HOLD_SECONDS);
    $transaction->commit();
    $transaction = null;
    $released = microtime(true);
    $resources->releaseLocks($locks);
    $locks = [];

    [$childDone, $childError] = $finish($child, $pipes);
    $child = null;

    $check('the room change ran', $childDone > 0, $childError);
    $check('the room change waited for the booking to commit', $childDone >= $released, round($released - $childDone, 2) . ' s too early');
    $units = (int)(new \craft\db\Query())
        ->from('{{%booked_reservation_resources}}')
        ->where(['reservationId' => $booking->id, 'resourceId' => $room->id])
        ->sum('quantity');
    $check('the booking holds a unit of the room', $units === 1, $units);

    echo "While a booking is saved, its service row is share-locked\n";
    $plain = $save(new Service(['duration' => 60]), 'Plain');
    $plugin->getScheduleAssignment()->setSchedulesForService($plain->id, [$schedule->id]);
    $locks = $resources->acquireLocks((int)$plain->id);
    $transaction = $db->beginTransaction();
    bookedSeedReservation(['userName' => PREFIX . ' first', 'bookingDate' => DATE, 'startTime' => '10:00', 'endTime' => '11:00', 'serviceId' => $plain->id]);
    $lockAs = function(string $mode) use ($spawn, $finish, $plain): string {
        [$child, $pipes] = $spawn('rowlock', (string)$plain->id, $mode);
        $result = '';
        while (!feof($pipes[1])) {
            $result .= fgets($pipes[1]);
        }
        [, $errors] = $finish($child, $pipes);
        return trim($result) ?: $errors;
    };
    $shared = $lockAs('shared');
    $exclusive = $lockAs('exclusive');
    $transaction->rollBack();
    $transaction = null;
    $resources->releaseLocks($locks);
    $locks = [];
    $check('another booking of the service does not wait', $shared === 'locked', $shared);
    $check('a requirement change of the service waits', $exclusive === 'timeout', $exclusive);

    echo "A room added after the booking took its locks\n";
    $late = $save(new Service(['duration' => 60]), 'Late');
    $plugin->getScheduleAssignment()->setSchedulesForService($late->id, [$schedule->id]);
    $locks = $resources->acquireLocks((int)$late->id);
    // Another request adds the room now: a committed row, past this request's memo.
    $db->createCommand()->insert('{{%booked_service_resources}}', [
        'serviceId' => $late->id, 'resourceId' => $room->id, 'quantity' => 1, 'perSeat' => false, 'sortOrder' => 0,
        'dateCreated' => date('Y-m-d H:i:s'), 'dateUpdated' => date('Y-m-d H:i:s'), 'uid' => \craft\helpers\StringHelper::UUID(),
    ])->execute();
    $refused = null;
    try {
        bookedSeedReservation(['userName' => PREFIX . ' late', 'bookingDate' => DATE, 'startTime' => '16:00', 'endTime' => '17:00', 'serviceId' => $late->id]);
    } catch (\anvildev\booked\exceptions\BookingConflictException $e) {
        $refused = $e->getMessage();
    }
    $resources->releaseLocks($locks);
    $locks = [];
    $check('the booking is refused, not saved without the room lock', $refused !== null);
} catch (\Throwable $e) {
    $check('no exception', false, get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    $transaction?->rollBack();
    $resources->releaseLocks($locks);
    // Stop the child before the purge, so it cannot write for deleted elements.
    if (is_resource($child ?? null)) {
        proc_terminate($child);
        proc_close($child);
    }
    $purge();
}

echo "\npassed {$pass}, failed {$fail}\n";
exit($fail > 0 ? 1 : 0);
