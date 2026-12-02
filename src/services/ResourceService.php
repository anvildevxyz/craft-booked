<?php

namespace anvildev\booked\services;

use anvildev\booked\records\ReservationRecord;
use anvildev\booked\records\ReservationResourceRecord;
use Craft;
use craft\base\Component;
use craft\db\Query;

/**
 * Resources (#147): rooms, stations and equipment that bookings reserve units of.
 */
class ResourceService extends Component
{
    /** Statuses whose bookings still hold their units. */
    public const HOLDING_STATUSES = [ReservationRecord::STATUS_CONFIRMED, ReservationRecord::STATUS_PENDING];

    /**
     * Count the bookings that hold units of a resource today or later.
     * A multi-day booking counts until its last day.
     */
    public function countFutureHoldingBookings(int $resourceId, ?string $today = null): int
    {
        return count($this->getFutureHoldingReservationIds([$resourceId], $today));
    }

    /**
     * Ids of the bookings that hold units of any of these resources today or
     * later. Trashed bookings and cancelled or no-show bookings do not hold units.
     *
     * @param int[] $resourceIds
     * @return int[]
     */
    public function getFutureHoldingReservationIds(array $resourceIds, ?string $today = null): array
    {
        if (empty($resourceIds)) {
            return [];
        }

        $today ??= (new \DateTime('today', new \DateTimeZone(Craft::$app->getTimeZone())))->format('Y-m-d');

        return array_map('intval', (new Query())
            ->select(['r.id'])
            ->distinct()
            ->from(['rr' => ReservationResourceRecord::tableName()])
            ->innerJoin(['r' => ReservationRecord::tableName()], '[[r.id]] = [[rr.reservationId]]')
            ->innerJoin(['e' => '{{%elements}}'], '[[e.id]] = [[r.id]]')
            ->where(['rr.resourceId' => $resourceIds])
            ->andWhere(['r.status' => self::HOLDING_STATUSES])
            ->andWhere(['e.dateDeleted' => null])
            ->andWhere(['>=', new \yii\db\Expression('COALESCE([[r.endDate]], [[r.bookingDate]])'), $today])
            ->column());
    }
}
