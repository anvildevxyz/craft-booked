<?php

namespace anvildev\booked\records;

use craft\db\ActiveRecord;

/**
 * A resource that a service requires (#147).
 *
 * @property int $id
 * @property int $serviceId
 * @property int $resourceId
 * @property int $quantity
 * @property bool $perSeat
 * @property int $sortOrder
 * @property \DateTime $dateCreated
 * @property \DateTime $dateUpdated
 * @property string $uid
 */
class ServiceResourceRecord extends ActiveRecord
{
    public static function tableName(): string
    {
        return '{{%booked_service_resources}}';
    }
}
