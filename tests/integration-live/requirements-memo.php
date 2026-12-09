<?php

/**
 * Live check: resource requirements are memoized per request (#181).
 *
 * A month of availability for a service without resources used to look up
 * booked_service_resources on every day. The memo reads it once. It must
 * still see a change: setRequirementsForService(), a new enabled employee,
 * and (on the locked booking path) a change that another request made.
 *
 * Self-cleaning, also after a failure.
 *
 * Usage (from the Craft project root, DDEV):
 *   ddev exec php plugins/craft-booked/tests/integration-live/requirements-memo.php
 */

require dirname(__DIR__, 4) . '/bootstrap.php';
/** @var \craft\console\Application $app */
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

use anvildev\booked\Booked;
use anvildev\booked\elements\BookableResource;
use anvildev\booked\elements\Employee;
use anvildev\booked\elements\Schedule;
use anvildev\booked\elements\Service;
use yii\log\Logger;

const PREFIX = 'MEMO181';
const MONTH = '2031-05';

$plugin = Booked::getInstance();
$resources = $plugin->getResources();
$elements = Craft::$app->getElements();
$db = Craft::$app->getDb();

$pass = $fail = 0;
$check = function(string $label, bool $condition, mixed $detail = '') use (&$pass, &$fail): void {
    echo $condition ? "  \u{2713} {$label}\n" : "  \u{2717} {$label} — " . json_encode($detail) . "\n";
    $condition ? $pass++ : $fail++;
};
$purge = function() use ($elements): void {
    foreach ([Employee::class, Service::class, BookableResource::class, Schedule::class] as $class) {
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

/** Run $fn and return the SQL it ran: each query once (the trace line, not the profile lines). */
$queries = function(callable $fn) use ($db): array {
    $logger = Craft::getLogger();
    $logger->flushInterval = PHP_INT_MAX;
    $db->enableLogging = true;
    $logger->messages = [];
    $fn();
    return array_values(array_map(
        fn(array $m) => (string)$m[0],
        array_filter($logger->messages, fn(array $m) => $m[1] === Logger::LEVEL_TRACE && str_starts_with((string)$m[2], 'yii\db\Command::')),
    ));
};

$purge();

try {
    $hours = array_fill_keys(range(1, 7), ['enabled' => true, 'start' => '09:00', 'end' => '17:00', 'breakStart' => null, 'breakEnd' => null, 'capacity' => 2]);
    $schedule = $save(new Schedule(['workingHours' => $hours]), 'Hours');
    $plain = $save(new Service(['duration' => 60]), 'Plain');
    $plugin->getScheduleAssignment()->setSchedulesForService($plain->id, [$schedule->id]);
    $room = $save(new BookableResource(['quantity' => 1]), 'Room');
    $rental = $save(new Service(['duration' => 60]), 'Rental');
    $plugin->getScheduleAssignment()->setSchedulesForService($rental->id, [$schedule->id]);
    // method_exists: so the script also gives the count on main, for a comparison.
    method_exists($resources, 'clearRequirementsCache') && $resources->clearRequirementsCache();

    echo "A month of availability for a service without resources\n";
    $sql = $queries(function() use ($plugin, $plain) {
        foreach (range(1, 31) as $day) {
            $plugin->getAvailability()->getAvailableSlots(sprintf('%s-%02d', MONTH, $day), null, null, (int)$plain->id);
        }
    });
    $lookups = array_filter($sql, fn(string $q) => str_contains($q, 'booked_service_resources'));
    echo "    " . count($sql) . " queries, " . count($lookups) . " in booked_service_resources\n";
    $check('booked_service_resources is read once', count($lookups) === 1, count($lookups));

    echo "The memo sees changes\n";
    $check('no requirements yet', $resources->getRequirements($rental->id) === [] && !$resources->isResourceOnlyService($rental->id));
    $resources->setRequirementsForService($rental->id, [['resourceId' => $room->id]]);
    $check('setRequirementsForService() is seen at once', count($resources->getRequirements($rental->id)) === 1);
    $check('the service now books without staff', $resources->isResourceOnlyService($rental->id));
    $save(new Employee(['email' => 'memo181-' . bin2hex(random_bytes(3)) . '@example.test', 'serviceIds' => [$rental->id]]), 'Staff');
    $check('a new enabled employee is seen at once', !$resources->isResourceOnlyService($rental->id));

    echo "The booking path reads what another request saved\n";
    $resources->getRequirements($plain->id);
    // Another request adds a requirement: a direct insert, which this request's memo does not see.
    $db->createCommand()->insert('{{%booked_service_resources}}', [
        'serviceId' => $plain->id, 'resourceId' => $room->id, 'quantity' => 1, 'perSeat' => false, 'sortOrder' => 0,
        'dateCreated' => date('Y-m-d H:i:s'), 'dateUpdated' => date('Y-m-d H:i:s'), 'uid' => \craft\helpers\StringHelper::UUID(),
    ])->execute();
    $check('a fresh read sees it', count($resources->getRequirements($plain->id, true)) === 1);
    $db->createCommand()->delete('{{%booked_service_resources}}', ['serviceId' => $plain->id])->execute();
    $check('the memo now holds no requirement', $resources->getRequirements($plain->id, true) === [] && $resources->getRequirements($plain->id) === []);
    // Fill the resource-only memo with the old answer (no requirements: false).
    $resources->isResourceOnlyService($plain->id);
    $db->createCommand()->insert('{{%booked_service_resources}}', [
        'serviceId' => $plain->id, 'resourceId' => $room->id, 'quantity' => 1, 'perSeat' => false, 'sortOrder' => 0,
        'dateCreated' => date('Y-m-d H:i:s'), 'dateUpdated' => date('Y-m-d H:i:s'), 'uid' => \craft\helpers\StringHelper::UUID(),
    ])->execute();
    $keys = $resources->acquireLocks((int)$plain->id);
    $check('acquireLocks() locks the room that another request added', in_array('booked-resource-' . $room->id, $keys, true), $keys);
    $resources->releaseLocks($keys);
    $check('the resource-only answer is fresh too', $resources->isResourceOnlyService($plain->id, true));

    echo "A long-running process starts each MCP call or job fresh\n";
    $db->createCommand()->delete('{{%booked_service_resources}}', ['serviceId' => $plain->id])->execute();
    $stale = count($resources->getRequirements($plain->id));
    $plugin->clearResourceMemos();
    $check('clearResourceMemos() drops the old answer', $stale === 1 && $resources->getRequirements($plain->id) === []);
} catch (\Throwable $e) {
    $check('no exception', false, get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    $purge();
}

echo "\npassed {$pass}, failed {$fail}\n";
exit($fail > 0 ? 1 : 0);
