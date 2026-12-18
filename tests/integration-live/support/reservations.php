<?php

/**
 * Seed and remove reservations in live scripts.
 *
 * Since #88 a reservation row's id is a foreign key to `elements`, so a raw
 * INSERT into `booked_reservations` is refused. Seed through the element
 * instead. Saving the element also runs ReservationRecord::beforeSave(), so
 * `activeSlotKey` is computed as it is for a real booking: two single-seat
 * bookings for one employee on one slot are refused, as they are in production.
 *
 * Remove seeded bookings through their element rows. Deleting only the
 * `booked_reservations` rows leaves orphan elements behind.
 */

use anvildev\booked\elements\Reservation;
use anvildev\booked\records\ReservationRecord;

/**
 * Save a confirmed booking as a Reservation element and return it.
 *
 * @param array<string, mixed> $attributes Reservation attributes. `confirmationToken`
 *        should start with the script's marker, so that bookedPurgeReservations() finds it.
 */
function bookedSeedReservation(array $attributes): Reservation
{
    $reservation = new Reservation();
    $reservation->userName = 'Live test';
    $reservation->userEmail = 'live-test@example.test';
    $reservation->status = ReservationRecord::STATUS_CONFIRMED;
    $reservation->quantity = 1;

    foreach ($attributes as $name => $value) {
        $reservation->$name = $value;
    }

    if (!Craft::$app->getElements()->saveElement($reservation, false)) {
        throw new RuntimeException('Seeding a reservation failed: ' . json_encode($reservation->getErrors()));
    }

    return $reservation;
}

/**
 * Hard-delete every reservation that matches a condition on `booked_reservations`.
 * Deleting the element row cascades to the reservation row.
 *
 * @param array<mixed> $condition A Yii condition, e.g. ['like', 'confirmationToken', 'marker%', false]
 * @return int The number of reservations removed.
 */
function bookedPurgeReservations(array $condition): int
{
    $db = Craft::$app->getDb();
    $ids = (new \craft\db\Query())
        ->select('id')
        ->from('{{%booked_reservations}}')
        ->where($condition)
        ->column();

    if (empty($ids)) {
        return 0;
    }

    $db->createCommand()->delete('{{%elements}}', ['id' => $ids])->execute();
    // Rows that never had an element (pre-#88 seed data) do not cascade.
    $db->createCommand()->delete('{{%booked_reservations}}', ['id' => $ids])->execute();

    return count($ids);
}
