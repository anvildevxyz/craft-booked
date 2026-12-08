<?php

/**
 * Fixture CLI for the blackout CP browser E2E (#173).
 *
 *   ddev exec php plugins/craft-booked/tests/integration-live/blackout-fixture.php setup
 *   ddev exec php plugins/craft-booked/tests/integration-live/blackout-fixture.php scope <blackoutId>
 *   ddev exec php plugins/craft-booked/tests/integration-live/blackout-fixture.php trash-location <locationId>
 *   ddev exec php plugins/craft-booked/tests/integration-live/blackout-fixture.php purge
 *
 * `setup` makes a location and an employee, a blackout date scoped to both,
 * then disables the location and the employee. It prints the ids as JSON.
 * `scope` prints the stored scope of a blackout as JSON. `purge` removes all
 * of it.
 */

require dirname(__DIR__, 4) . '/bootstrap.php';
/** @var \craft\console\Application $app */
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

use anvildev\booked\elements\BlackoutDate;
use anvildev\booked\elements\Employee;
use anvildev\booked\elements\Location;

const E2E_PREFIX = 'E2E Blackout';

$elements = Craft::$app->getElements();

$purge = function() use ($elements): void {
    foreach ([BlackoutDate::class, Employee::class, Location::class] as $class) {
        foreach ($class::find()->siteId('*')->status(null)->trashed(null)->all() as $element) {
            if (str_starts_with((string)$element->title, E2E_PREFIX)) {
                $elements->deleteElement($element, true);
            }
        }
    }
    // A trashed location no longer loads as an element, so remove its row directly.
    $ids = (new \craft\db\Query())->select(['elementId'])->from('{{%elements_sites}}')->where(['like', 'title', E2E_PREFIX . '%', false])->column();
    if ($ids) {
        Craft::$app->getDb()->createCommand()->delete('{{%elements}}', ['id' => $ids, 'type' => Location::class])->execute();
    }
};
$save = function($element, string $title) use ($elements) {
    $element->title = E2E_PREFIX . ' ' . $title;
    if (!$elements->saveElement($element)) {
        fwrite(STDERR, "could not save {$title}: " . json_encode($element->getErrors()) . "\n");
        exit(1);
    }
    return $element;
};

switch ($argv[1] ?? '') {
    case 'setup':
        $purge();
        $location = $save(new Location(), 'Location');
        $employee = $save(new Employee(['email' => 'e2e-blackout-' . bin2hex(random_bytes(3)) . '@example.test']), 'Employee');
        $blackout = $save(new BlackoutDate([
            'startDate' => '2031-09-01', 'endDate' => '2031-09-02',
            'locationIds' => [$location->id], 'employeeIds' => [$employee->id],
        ]), 'Closed');
        foreach ([$location, $employee] as $element) {
            $element->enabled = false;
            if (!$elements->saveElement($element)) {
                fwrite(STDERR, 'could not disable ' . $element->title . ': ' . json_encode($element->getErrors()) . "\n");
                exit(1);
            }
        }
        echo json_encode(['blackout' => $blackout->id, 'location' => $location->id, 'employee' => $employee->id]) . "\n";
        break;

    case 'scope':
        $id = (int)($argv[2] ?? 0);
        $column = fn(string $table, string $col) => array_map('intval', (new \craft\db\Query())->select([$col])->from($table)->where(['blackoutDateId' => $id])->column());
        echo json_encode([
            'locations' => $column('{{%booked_blackout_dates_locations}}', 'locationId'),
            'employees' => $column('{{%booked_blackout_dates_employees}}', 'employeeId'),
        ]) . "\n";
        break;

    case 'trash-location':
        $location = Location::find()->siteId('*')->status(null)->id((int)($argv[2] ?? 0))->one();
        echo $location && $elements->deleteElement($location) ? "trashed\n" : "failed\n";
        break;

    case 'purge':
        $purge();
        echo "purged\n";
        break;

    default:
        fwrite(STDERR, "Usage: blackout-fixture.php setup | scope <blackoutId> | trash-location <id> | purge\n");
        exit(2);
}
