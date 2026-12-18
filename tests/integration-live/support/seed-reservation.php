<?php

/**
 * Seed one reservation element from a shell script and print its id.
 *
 * Shell suites cannot INSERT into `booked_reservations` since #88: the row's
 * id must be an element id. This CLI saves a real Reservation element instead.
 *
 *   ddev exec php plugins/craft-booked/tests/integration-live/support/seed-reservation.php \
 *       <token> <userName> <status> <serviceId> <bookingDate> <userEmail> [<dateCreated>]
 *
 * <dateCreated> (Y-m-d H:i:s) backdates the reservation row, for checks that
 * act on old bookings, such as garbage collection of stale pending bookings.
 */

require dirname(__DIR__, 5) . '/bootstrap.php';
/** @var \craft\console\Application $app */
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';
require __DIR__ . '/reservations.php';

if ($argc < 7) {
    fwrite(STDERR, "Usage: seed-reservation.php <token> <userName> <status> <serviceId> <bookingDate> <userEmail> [<dateCreated>]\n");
    exit(2);
}

[, $token, $userName, $status, $serviceId, $bookingDate, $userEmail] = $argv;
$dateCreated = $argv[7] ?? null;

$reservation = bookedSeedReservation([
    'confirmationToken' => $token,
    'userName' => $userName,
    'userEmail' => $userEmail,
    'status' => $status,
    'serviceId' => (int)$serviceId,
    'bookingDate' => $bookingDate,
]);

if ($dateCreated !== null) {
    Craft::$app->getDb()->createCommand()
        ->update('{{%booked_reservations}}', ['dateCreated' => $dateCreated], ['id' => $reservation->id])
        ->execute();
}

echo $reservation->id . "\n";
