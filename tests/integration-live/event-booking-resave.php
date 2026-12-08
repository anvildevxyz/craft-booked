<?php

/**
 * Live check that an existing event booking can be saved again on a full or
 * started event (#174, #187), while a save that takes more seats is still
 * refused there.
 *
 * Self-cleaning, also after a failure.
 *
 * Usage (from the Craft project root, DDEV):
 *   ddev exec php plugins/craft-booked/tests/integration-live/event-booking-resave.php
 */

require dirname(__DIR__, 4) . '/bootstrap.php';
/** @var \craft\console\Application $app */
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';
require __DIR__ . '/support/reservations.php';

use anvildev\booked\Booked;
use anvildev\booked\elements\EventDate;
use anvildev\booked\elements\Reservation;

const PREFIX = 'EVT174';
const DATE = '2031-04-08';

$plugin = Booked::getInstance();
$booking = $plugin->getBooking();
$elements = Craft::$app->getElements();
$db = Craft::$app->getDb();
$marker = 'evt174-' . bin2hex(random_bytes(4));

$pass = $fail = 0;
$check = function(string $label, bool $condition, mixed $detail = '') use (&$pass, &$fail): void {
    echo $condition ? "  \u{2713} {$label}\n" : "  \u{2717} {$label} — " . json_encode($detail) . "\n";
    $condition ? $pass++ : $fail++;
};

$purge = function() use ($elements): void {
    bookedPurgeReservations(['like', 'userEmail', 'evt174-%', false]);
    foreach (EventDate::find()->siteId('*')->status(null)->trashed(null)->all() as $element) {
        if (str_starts_with((string)$element->title, PREFIX)) {
            $elements->deleteElement($element, true);
        }
    }
};
$purge();

$event = function(string $title, int $capacity, string $date = DATE) use ($elements): EventDate {
    $event = new EventDate(['eventDate' => $date, 'startTime' => '18:00', 'endTime' => '19:00', 'capacity' => $capacity]);
    $event->title = PREFIX . ' ' . $title;
    if (!$elements->saveElement($event)) {
        throw new RuntimeException("could not save {$title}: " . json_encode($event->getErrors()));
    }
    return $event;
};
$n = 0;
$book = function(EventDate $event, int $quantity = 1) use ($booking, $marker, &$n): Reservation|string {
    $n++;
    try {
        return $booking->createReservation([
            'userName' => PREFIX, 'userEmail' => "{$marker}-{$n}@example.test",
            'eventDateId' => $event->id, 'quantity' => $quantity,
        ]);
    } catch (\Throwable $e) {
        return get_class($e) . ': ' . $e->getMessage();
    }
};
$attempt = function(callable $fn): string {
    try {
        return $fn() === false ? 'refused' : 'ok';
    } catch (\Throwable $e) {
        return get_class($e) . ': ' . $e->getMessage();
    }
};
$load = fn(Reservation $reservation): Reservation => Reservation::find()->siteId('*')->status(null)->id($reservation->id)->one();
$remaining = function(EventDate $event) use ($plugin): ?int {
    return $plugin->getEventDate()->getRemainingCapacity($event->id);
};

try {
    echo "Full event: changes that take no seats work (#174, #187)\n";
    $full = $event('Full', 2);
    $pair = $book($full, 2);
    $check('2 seats fill the event', $pair instanceof Reservation && $remaining($full) === 0, $pair);
    $check('reducing the seats works', $attempt(fn() => $booking->reduceQuantity($pair->id, 1)) === 'ok' && $load($pair)->quantity === 1, $load($pair)->getErrors());
    $check('and frees one seat', $remaining($full) === 1, $remaining($full));
    $single = $book($full);
    $check('a new booking takes the last seat', $single instanceof Reservation && $remaining($full) === 0, $single);
    $edited = $load($single);
    $edited->notes = 'Window seat';
    $check('a note can be saved', $elements->saveElement($edited), $edited->getErrors());
    $check('a no-show can be marked', $load($single)->markAsNoShow(), $load($single)->getErrors());

    echo "\nFull event: changes that take seats are refused\n";
    $check('a new booking is refused', !($book($full) instanceof Reservation));
    $check('more seats are refused', $attempt(fn() => $booking->increaseQuantity($pair->id, 1)) !== 'ok' && $load($pair)->quantity === 1);
    $raised = $load($pair);
    $raised->quantity = 2;
    $check('more seats through a direct save are refused', !$elements->saveElement($raised) && $raised->hasErrors('eventDateId'), $raised->getErrors());
    $booking->cancelReservation($pair->id);
    $check('a cancellation frees its seat', $remaining($full) === 1, $remaining($full));
    $taker = $book($full);
    $revived = $load($pair);
    $revived->status = 'confirmed';
    $check('a cancelled booking cannot come back on the full event', $taker instanceof Reservation && !$elements->saveElement($revived) && $revived->hasErrors('eventDateId'), $revived->getErrors());
    $other = $event('Other full', 1);
    $book($other);
    $moved = $load($taker);
    $moved->eventDateId = $other->id;
    $check('a move to another full event is refused', !$elements->saveElement($moved) && $moved->hasErrors('eventDateId'), $moved->getErrors());

    echo "\nStarted event (#187)\n";
    $past = $event('Started', 5);
    $guest = $book($past);
    $db->createCommand()->update('{{%booked_event_dates}}', ['eventDate' => date('Y-m-d', strtotime('-1 day'))], ['id' => $past->id])->execute();
    Craft::$app->getElements()->invalidateCachesForElementType(EventDate::class);
    $check('a no-show can be marked after the start', $guest instanceof Reservation && $load($guest)->markAsNoShow(), $guest instanceof Reservation ? $load($guest)->getErrors() : $guest);
    $check('a new booking is refused', !($book($past) instanceof Reservation));
} catch (\Throwable $e) {
    $check('no exception', false, get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    $purge();
}

echo "\npassed {$pass}, failed {$fail}\n";
exit($fail > 0 ? 1 : 0);
