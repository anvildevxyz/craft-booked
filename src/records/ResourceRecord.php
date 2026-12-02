<?php

namespace anvildev\booked\records;

use craft\db\ActiveRecord;

/**
 * @property int $id
 * @property int $quantity
 * @property int|null $locationId
 * @property \DateTime $dateCreated
 * @property \DateTime $dateUpdated
 * @property string $uid
 */
class ResourceRecord extends ActiveRecord
{
    public static function tableName(): string
    {
        return '{{%booked_resources}}';
    }
}
