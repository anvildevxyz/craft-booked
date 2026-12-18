<?php

/**
 * One booking attempt in its own process, for concurrency checks.
 *
 * Usage: php book-worker.php <serviceId> <date> <time> <email> [<quantity>]
 * Prints "ok <id>" or "err <ExceptionClass>: <message>".
 */

require dirname(__DIR__, 5) . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

[$serviceId, $date, $time, $email] = array_slice($argv, 1, 4);
$quantity = (int)($argv[5] ?? 1);

try {
    $reservation = \anvildev\booked\Booked::getInstance()->getBooking()->createBooking([
        'customerName' => 'Concurrency worker',
        'customerEmail' => $email,
        'date' => $date,
        'time' => $time,
        'serviceId' => (int)$serviceId,
        'quantity' => $quantity,
    ]);
    echo "ok {$reservation->id}\n";
} catch (\Throwable $e) {
    echo 'err ' . get_class($e) . ': ' . $e->getMessage() . "\n";
}
