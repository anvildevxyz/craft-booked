<?php

namespace anvildev\booked\records;

use craft\db\ActiveRecord;

/**
 * @property int $id
 * @property int $resourceId
 * @property int $scheduleId
 * @property int $sortOrder
 * @property \DateTime $dateCreated
 * @property \DateTime $dateUpdated
 * @property string $uid
 */
class ResourceScheduleAssignmentRecord extends ActiveRecord
{
    public static function tableName(): string
    {
        return '{{%booked_resource_schedule_assignments}}';
    }
}
