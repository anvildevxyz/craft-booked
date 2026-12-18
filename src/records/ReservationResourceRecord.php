<?php

namespace anvildev\booked\records;

use craft\db\ActiveRecord;

/**
 * The units of one resource that one reservation holds (#147).
 *
 * @property int $id
 * @property int $reservationId
 * @property int $resourceId
 * @property int $quantity
 * @property \DateTime $dateCreated
 * @property \DateTime $dateUpdated
 * @property string $uid
 */
class ReservationResourceRecord extends ActiveRecord
{
    public static function tableName(): string
    {
        return '{{%booked_reservation_resources}}';
    }
}
