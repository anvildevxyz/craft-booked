<?php

/**
 * Live check: a blackout whose scope is deleted for good does not become
 * global (#202).
 *
 * The scope rows cascade when a location, employee or resource is deleted
 * permanently: by a hard delete, or by Craft's garbage collection, which
 * deletes element rows with SQL. An empty scope read as "everything", so a
 * blackout for one location then closed every location.
 *
 * Self-cleaning, also after a failure.
 *
 * Usage (from the Craft project root, DDEV):
 *   ddev exec php plugins/craft-booked/tests/integration-live/blackout-scope-lost.php
 */

require dirname(__DIR__, 4) . '/bootstrap.php';
/** @var \craft\console\Application $app */
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

use anvildev\booked\Booked;
use anvildev\booked\elements\BlackoutDate;
use anvildev\booked\elements\BookableResource;
use anvildev\booked\elements\Employee;
use anvildev\booked\elements\Location;
use craft\db\Query;

const PREFIX = 'LOST202';
const DATE = '2031-12-09';

$plugin = Booked::getInstance();
$blackouts = $plugin->getBlackoutDate();
$elements = Craft::$app->getElements();

$pass = $fail = 0;
$check = function(string $label, bool $condition, mixed $detail = '') use (&$pass, &$fail): void {
    echo $condition ? "  \u{2713} {$label}\n" : "  \u{2717} {$label} — " . json_encode($detail) . "\n";
    $condition ? $pass++ : $fail++;
};
$purge = function() use ($elements): void {
    foreach ([BlackoutDate::class, BookableResource::class, Employee::class, Location::class] as $class) {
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
$blackout = fn(string $title, array $scope) => $save(new BlackoutDate(['startDate' => DATE, 'endDate' => DATE] + $scope), $title);
$active = fn(BlackoutDate $b): bool => (bool)(new Query())->select(['isActive'])->from('{{%booked_blackout_dates}}')->where(['id' => $b->id])->scalar();
$closed = fn(?int $employeeId, ?int $locationId): bool => $blackouts->isDateBlackedOut(DATE, $employeeId, $locationId);

try {
    $l = $save(new Location(), 'L');
    $m = $save(new Location(), 'M');
    $n = $save(new Location(), 'N');
    $e = $save(new Employee(['email' => 'lost202-' . bin2hex(random_bytes(3)) . '@example.test']), 'E');
    $other = $save(new Employee(['email' => 'lost202-' . bin2hex(random_bytes(3)) . '@example.test']), 'Other');
    $r = $save(new BookableResource(['quantity' => 1]), 'Room');

    $onlyL = $blackout('Only L', ['locationIds' => [$l->id]]);
    $lAndM = $blackout('L and M', ['locationIds' => [$l->id, $m->id]]);
    $onlyE = $blackout('Only E', ['employeeIds' => [$e->id]]);
    $onlyRoom = $blackout('Only room', ['resourceIds' => [$r->id]]);
    $onlyN = $blackout('Only N', ['locationIds' => [$n->id]]);
    $k = $save(new Location(), 'K');
    $room2 = $save(new BookableResource(['quantity' => 1]), 'Room 2');
    $kAndRoom2 = $blackout('K and Room 2', ['locationIds' => [$k->id], 'resourceIds' => [$room2->id]]);
    $copy = $elements->duplicateElement($save(new BlackoutDate(['startDate' => DATE, 'endDate' => DATE, 'locationIds' => [$m->id]]), 'Source'));
    $check('a duplicate keeps the scope of its source', $copy->getLocationIds() === [(int)$m->id]
        && !$blackouts->matchesAnyBlackout(array_filter($blackouts->getBlackoutsForDate(DATE), fn($b) => $b['id'] === (int)$copy->id), (int)$other->id, 999999), $copy->getLocationIds());
    $check('before: M is closed (by "L and M")', $closed(null, (int)$m->id));

    echo "A hard delete of the only location\n";
    $elements->deleteElement($l, true);
    $check('"Only L" does not close another location', !$blackouts->matchesAnyBlackout(
        array_filter($blackouts->getBlackoutsForDate(DATE), fn($b) => $b['id'] === (int)$onlyL->id), null, (int)$m->id));
    $check('"Only L" is turned off', !$active($onlyL));
    $fresh = BlackoutDate::find()->id($onlyL->id)->status(null)->one();
    $check('the index shows the location as deleted, not "all"', $fresh->isScopeLost('locationIds')
        && str_contains($fresh->getAttributeHtml('location'), Craft::t('booked', 'labels.scopeDeleted')));
    $check('MCP shows the location as deleted', \anvildev\booked\mcp\support\Presenter::blackoutDate($fresh)['locationsDeleted'] === true);

    echo "A re-save from the form (it posts the lost scope empty)\n";
    $fresh->locationIds = [];
    $fresh->employeeIds = [];
    $fresh->isActive = true;
    $elements->saveElement($fresh);
    $check('the blackout keeps its lost scope and does not close M', BlackoutDate::find()->id($onlyL->id)->status(null)->one()->isScopeLost('locationIds')
        && !$blackouts->matchesAnyBlackout(array_filter($blackouts->getBlackoutsForDate(DATE), fn($b) => $b['id'] === (int)$onlyL->id), null, (int)$m->id));
    $check('"L and M" still closes M and stays on', $closed(null, (int)$m->id) && $active($lAndM));

    echo "A hard delete of the only employee\n";
    $elements->deleteElement($e, true);
    $check('"Only E" does not close another employee', !$blackouts->matchesAnyBlackout(
        array_filter($blackouts->getBlackoutsForDate(DATE), fn($b) => $b['id'] === (int)$onlyE->id), (int)$other->id, null));
    $check('"Only E" is turned off', !$active($onlyE));

    echo "A hard delete of the only resource\n";
    $elements->deleteElement($r, true);
    $check('"Only room" does not become a global blackout', !$blackouts->matchesAnyBlackout(
        array_filter($blackouts->getBlackoutsForDate(DATE), fn($b) => $b['id'] === (int)$onlyRoom->id), null, (int)$m->id));
    $check('"Only room" is turned off', !$active($onlyRoom));

    echo "Garbage collection (an SQL delete of the element row)\n";
    Craft::$app->getDb()->createCommand()->delete('{{%elements}}', ['id' => $n->id])->execute();
    $check('"Only N" applies to nothing at once', !$blackouts->matchesAnyBlackout(
        array_filter($blackouts->getBlackoutsForDate(DATE), fn($b) => $b['id'] === (int)$onlyN->id), null, (int)$m->id));
    Craft::$app->getGc()->trigger(\craft\services\Gc::EVENT_RUN);
    $check('the GC run turns "Only N" off', !$active($onlyN));

    echo "A location and resource blackout loses its location\n";
    $elements->deleteElement($k, true);
    $check('it still closes Room 2', $plugin->getResources()->getOpenWindows((int)$room2->id, DATE) === []);
    $check('it does not close another location', !$blackouts->matchesAnyBlackout(
        array_filter($blackouts->getBlackoutsForDate(DATE), fn($b) => $b['id'] === (int)$kAndRoom2->id), null, (int)$m->id));
    $check('it stays on', $active($kAndRoom2));
    $elements->deleteElement($room2, true);
    $check('when Room 2 goes too, it is turned off', !$active($kAndRoom2));

    echo "An explicit empty scope is still global\n";
    $lAndM->locationIds = [];
    $elements->saveElement($lAndM);
    $check('a blackout saved without locations closes every location', $closed(null, 999999));
} catch (\Throwable $ex) {
    $check('no exception', false, get_class($ex) . ': ' . $ex->getMessage() . ' @ ' . $ex->getFile() . ':' . $ex->getLine());
} finally {
    $purge();
}

echo "\npassed {$pass}, failed {$fail}\n";
exit($fail > 0 ? 1 : 0);
