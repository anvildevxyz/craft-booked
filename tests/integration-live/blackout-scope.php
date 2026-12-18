<?php

/**
 * Live check: a blackout date keeps its scope on every save path (#173).
 * A save that does not set locationIds, employeeIds or resourceIds (an
 * active toggle, `craft resave`, the MCP tool) must keep the stored scope,
 * and a loaded blackout must report its scope ids (GraphQL, MCP).
 *
 * Self-cleaning, also after a failure.
 *
 * Usage (from the Craft project root, DDEV):
 *   ddev exec php plugins/craft-booked/tests/integration-live/blackout-scope.php
 */

require dirname(__DIR__, 4) . '/bootstrap.php';
/** @var \craft\console\Application $app */
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

use anvildev\booked\elements\BlackoutDate;
use anvildev\booked\elements\Employee;
use anvildev\booked\elements\Location;
use anvildev\booked\mcp\support\Presenter;

const PREFIX = 'SCOPE173';

$elements = Craft::$app->getElements();
$pass = $fail = 0;
$check = function(string $label, bool $condition, mixed $detail = '') use (&$pass, &$fail): void {
    echo $condition ? "  \u{2713} {$label}\n" : "  \u{2717} {$label} — " . json_encode($detail) . "\n";
    $condition ? $pass++ : $fail++;
};
$purge = function() use ($elements): void {
    foreach ([BlackoutDate::class, Employee::class, Location::class] as $class) {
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
$scope = function(int $id): array {
    $column = fn(string $table, string $col) => array_map('intval', (new \craft\db\Query())->select([$col])->from($table)->where(['blackoutDateId' => $id])->column());
    return [
        'locations' => $column('{{%booked_blackout_dates_locations}}', 'locationId'),
        'employees' => $column('{{%booked_blackout_dates_employees}}', 'employeeId'),
    ];
};
$purge();

try {
    echo "Blackout scope on every save path (#173)\n";
    $location = $save(new Location(), 'Location');
    $employee = $save(new Employee(['email' => 'scope173-' . bin2hex(random_bytes(3)) . '@example.test']), 'Employee');
    $blackout = $save(new BlackoutDate([
        'startDate' => '2031-10-01', 'endDate' => '2031-10-02',
        'locationIds' => [$location->id], 'employeeIds' => [$employee->id],
    ]), 'Closed');
    $expected = ['locations' => [(int)$location->id], 'employees' => [(int)$employee->id]];
    $check('the new blackout is scoped', $scope($blackout->id) === $expected, $scope($blackout->id));

    // What the MCP active toggle does: load, change isActive, save.
    $loaded = BlackoutDate::find()->siteId('*')->id($blackout->id)->status(null)->one();
    $loaded->isActive = false;
    $elements->saveElement($loaded);
    $check('a re-save that does not set the scope keeps it', $scope($blackout->id) === $expected, $scope($blackout->id));

    $loaded = BlackoutDate::find()->siteId('*')->id($blackout->id)->status(null)->one();
    $presented = Presenter::blackoutDate($loaded);
    $check('a loaded blackout reports its scope (MCP, GraphQL)',
        $presented['locationIds'] == [$location->id] && $presented['employeeIds'] == [$employee->id], $presented);

    $location->enabled = false;
    $elements->saveElement($location);
    $eager = BlackoutDate::find()->siteId('*')->id($blackout->id)->status(null)->with(['locations', 'employees'])->one();
    $check('eager loading gets a disabled location', array_map(fn($l) => (int)$l->id, $eager->getLocations()) === [(int)$location->id], $eager->getLocations());

    $loaded->locationIds = [];
    $elements->saveElement($loaded);
    $check('an explicit empty list still clears the locations',
        $scope($blackout->id) === ['locations' => [], 'employees' => [(int)$employee->id]], $scope($blackout->id));
} catch (\Throwable $e) {
    $check('no exception', false, get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    $purge();
}

echo "\npassed {$pass}, failed {$fail}\n";
exit($fail > 0 ? 1 : 0);
