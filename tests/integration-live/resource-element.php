<?php

/**
 * Live check for the Resource element (#160, for resources #147).
 *
 * Saves, validates, queries and deletes a real resource against the real
 * database, and proves the delete guard: a resource that a future confirmed or
 * pending booking holds is not deleted through the element, and the CP's
 * delete dialog gets an active blocker that names the bookings. Past,
 * cancelled and trashed bookings do not block.
 *
 * Self-cleaning, also after a failure.
 *
 * Usage (from the Craft project root, DDEV):
 *   ddev exec php plugins/craft-booked/tests/integration-live/resource-element.php
 */

require dirname(__DIR__, 4) . '/bootstrap.php';
/** @var \craft\console\Application $app */
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';
require __DIR__ . '/support/reservations.php';

use anvildev\booked\Booked;
use anvildev\booked\elements\BookableResource;
use anvildev\booked\elements\Location;
use craft\elements\actions\Delete;
use craft\elements\ElementCollection;
use anvildev\booked\elements\Service;
use anvildev\booked\records\ReservationRecord;
use anvildev\booked\records\ReservationResourceRecord;

const PREFIX = 'RES160';

$elements = Craft::$app->getElements();
$db = Craft::$app->getDb();
$marker = 'res160-' . bin2hex(random_bytes(4));
$today = (new DateTime('today', new DateTimeZone(Craft::$app->getTimeZone())))->format('Y-m-d');
$future = (new DateTime($today))->modify('+10 days')->format('Y-m-d');
$past = (new DateTime($today))->modify('-10 days')->format('Y-m-d');

$pass = 0;
$fail = 0;
$check = function(string $label, bool $condition, string $detail = '') use (&$pass, &$fail): void {
    if ($condition) {
        echo "  \u{2713} {$label}\n";
        $pass++;
    } else {
        echo "  \u{2717} {$label}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
        $fail++;
    }
};

$purge = function() use ($elements): void {
    bookedPurgeReservations(['like', 'confirmationToken', 'res160-%', false]);
    foreach ([BookableResource::class, Service::class, Location::class] as $class) {
        foreach ($class::find()->siteId('*')->status(null)->trashed(null)->all() as $element) {
            if (str_starts_with((string)$element->title, PREFIX)) {
                $elements->deleteElement($element, true);
            }
        }
    }
};

/** A booking that holds $units of $resource. */
$hold = function(BookableResource $resource, Service $service, string $date, string $status, string $tag, ?string $endDate = null, int $units = 1) use ($marker): int {
    $reservation = bookedSeedReservation([
        'userName' => PREFIX . " {$tag}",
        'bookingDate' => $date,
        'endDate' => $endDate,
        'startTime' => $endDate === null ? '10:00' : null,
        'endTime' => $endDate === null ? '11:00' : null,
        'status' => $status,
        'serviceId' => $service->id,
        'confirmationToken' => "{$marker}-{$tag}",
    ]);
    $row = new ReservationResourceRecord();
    $row->reservationId = (int)$reservation->id;
    $row->resourceId = (int)$resource->id;
    $row->quantity = $units;
    $row->save(false);

    return (int)$reservation->id;
};

/** The active deletion blockers the CP's delete dialog would show (Craft 5.10+). */
$activeBlockers = function(BookableResource $resource): array {
    $blockers = BookableResource::deletionBlockers(new ElementCollection([$resource]), false);
    return array_values(array_filter($blockers, fn($blocker) => $blocker->isActive()));
};

/** Run Craft's Delete action, as a non-CP caller would. */
$deleteViaAction = function(BookableResource $resource): void {
    $action = new Delete(['elementType' => BookableResource::class]);
    $action->performAction(BookableResource::find()->siteId('*')->status(null)->id($resource->id));
};

$exists = fn(int $id): bool => BookableResource::find()->siteId('*')->status(null)->id($id)->exists();

$purge();
echo "Resource element (#160)\n";

try {
    // Craft's Delete action skips elements the current user cannot delete.
    $admin = \craft\elements\User::find()->admin(true)->status(null)->one();
    Craft::$app->getUser()->setIdentity($admin);

    echo "\nSave and validate\n";
    $location = new Location();
    $location->title = PREFIX . ' Location';
    $elements->saveElement($location, false);

    $room = new BookableResource();
    $room->title = PREFIX . ' Room';
    $room->quantity = 3;
    $room->locationId = $location->id;
    $check('a resource with 3 units and a location saves', $elements->saveElement($room), json_encode($room->getErrors()));

    $loaded = BookableResource::find()->siteId('*')->id($room->id)->one();
    $check('it reads back quantity 3 and its location', $loaded?->quantity === 3 && $loaded?->locationId === $location->id && $loaded?->getLocation()?->id === $location->id);
    $check('it is found by location', BookableResource::find()->siteId('*')->locationId($location->id)->ids() === [$room->id]);

    $check('it is not localized, so a query for every site finds exactly one row', (int)BookableResource::find()->siteId('*')->id($room->id)->count() === 1);

    $zero = new BookableResource();
    $zero->title = PREFIX . ' Zero';
    $zero->quantity = 0;
    $check('quantity 0 is refused', !$elements->saveElement($zero) && $zero->hasErrors('quantity'));

    $loaded->quantity = 5;
    $loaded->enabled = false;
    $elements->saveElement($loaded);
    $reloaded = BookableResource::find()->siteId('*')->id($room->id)->status(null)->one();
    $check('an edit to quantity and status persists', $reloaded?->quantity === 5 && $reloaded?->enabled === false);
    $check('a disabled resource is excluded by enabled()', !BookableResource::find()->siteId('*')->id($room->id)->enabled()->exists());

    echo "\nDelete guard\n";
    $service = new Service();
    $service->title = PREFIX . ' Service';
    $service->duration = 60;
    $elements->saveElement($service, false);

    $resources = Booked::getInstance()->getResources();

    $hold($room, $service, $past, ReservationRecord::STATUS_CONFIRMED, 'past');
    $hold($room, $service, $future, ReservationRecord::STATUS_CANCELLED, 'cancelled');
    $check('past and cancelled bookings do not count', $resources->countFutureHoldingBookings($room->id) === 0);

    $confirmedId = $hold($room, $service, $future, ReservationRecord::STATUS_CONFIRMED, 'confirmed');
    $hold($room, $service, $future, ReservationRecord::STATUS_PENDING, 'pending');
    $hold($room, $service, $past, ReservationRecord::STATUS_CONFIRMED, 'multiday', $future);
    $check('confirmed, pending and a multi-day booking that ends later count', $resources->countFutureHoldingBookings($room->id) === 3, (string)$resources->countFutureHoldingBookings($room->id));

    $blockers = $activeBlockers($room);
    $summary = $blockers ? $blockers[0]->getSummary() : '';
    $check('the CP delete dialog gets one active blocker naming 3 bookings', count($blockers) === 1 && str_contains($summary, '3'), $summary);
    $check('the blocker offers no way around it', $blockers && $blockers[0]->getActions() === []);

    $deleteViaAction($room);
    $check('Craft\'s Delete action cannot remove it either', $exists($room->id));

    $deleted = $elements->deleteElement(BookableResource::find()->siteId('*')->status(null)->id($room->id)->one());
    $check('a direct element delete is refused too', $deleted === false && $exists($room->id));

    // A trashed booking no longer holds the resource.
    bookedPurgeReservations(['like', 'confirmationToken', "{$marker}-pending", false]);
    bookedPurgeReservations(['like', 'confirmationToken', "{$marker}-multiday", false]);
    $elements->deleteElementById($confirmedId);
    $check('a trashed booking stops counting', $resources->countFutureHoldingBookings($room->id) === 0);

    $check('with no future holds there is no active blocker', $activeBlockers($room) === []);
    $deleteViaAction($room);
    $check('with no future holds the Delete action deletes it', !$exists($room->id));
    $check('the CP action soft-deletes: the resource is in the trash', BookableResource::find()->siteId('*')->status(null)->trashed()->id($room->id)->exists());
} catch (\Throwable $e) {
    $check('no exception', false, get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    $purge();
    $left = (int)(new \craft\db\Query())->from('{{%booked_reservations}}')->where(['like', 'confirmationToken', 'res160-%', false])->count();
    $check('cleanup left no bookings behind', $left === 0, (string)$left);
}

echo "\npassed {$pass}, failed {$fail}\n";
exit($fail > 0 ? 1 : 0);
