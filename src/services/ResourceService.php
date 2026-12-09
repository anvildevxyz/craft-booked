<?php

namespace anvildev\booked\services;

use anvildev\booked\Booked;
use anvildev\booked\elements\BookableResource;
use anvildev\booked\elements\Employee;
use anvildev\booked\elements\Reservation;
use anvildev\booked\elements\Schedule;
use anvildev\booked\elements\Service;
use anvildev\booked\exceptions\BookingConflictException;
use anvildev\booked\helpers\ResourceOccupancy;
use anvildev\booked\helpers\TrashedElements;
use anvildev\booked\models\ResourceRequirement;
use anvildev\booked\records\ReservationRecord;
use anvildev\booked\records\ReservationResourceRecord;
use anvildev\booked\records\ResourceScheduleAssignmentRecord;
use anvildev\booked\records\ServiceResourceRecord;
use anvildev\booked\records\SoftLockRecord;
use Craft;
use craft\base\Component;
use craft\db\Query;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use yii\db\Expression;

/**
 * Resources (#147): rooms, stations and equipment that bookings reserve units of.
 */
class ResourceService extends Component
{
    /** @var array<string, true> Resource locks this request holds */
    private array $heldLocks = [];

    /** @var array<int, true> Services whose resource locks acquireLocks() took in this request */
    private array $lockedServices = [];

    /** @var array<int, ResourceRequirement[]> Requirements per service, for this request (#181) */
    private array $requirementsCache = [];

    /** @var array<int, bool> Whether a service books without staff, for this request (#181) */
    private array $resourceOnlyCache = [];

    /**
     * Forget the memoized requirements and resource-only answers. Call it when
     * requirements, resources or the employees of a service change, and at the
     * start of each request in a long-running process (Booked::clearResourceMemos()).
     */
    public function clearRequirementsCache(): void
    {
        $this->requirementsCache = [];
        $this->resourceOnlyCache = [];
    }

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
     * later. Trashed and cancelled bookings do not hold units.
     *
     * @param int[] $resourceIds
     * @return int[]
     */
    public function getFutureHoldingReservationIds(array $resourceIds, ?string $today = null): array
    {
        if (empty($resourceIds)) {
            return [];
        }

        $today ??= $this->today();

        return array_map('intval', (new Query())
            ->select(['r.id'])
            ->distinct()
            ->from(['rr' => ReservationResourceRecord::tableName()])
            ->innerJoin(['r' => ReservationRecord::tableName()], '[[r.id]] = [[rr.reservationId]]')
            ->innerJoin(['e' => '{{%elements}}'], '[[e.id]] = [[r.id]]')
            ->where(['rr.resourceId' => $resourceIds])
            ->andWhere(['r.status' => ReservationRecord::HOLDING_STATUSES])
            ->andWhere(['e.dateDeleted' => null])
            ->andWhere(['>=', new Expression('COALESCE([[r.endDate]], [[r.bookingDate]])'), $today])
            ->column());
    }

    // =========================================================================
    // Service requirements
    // =========================================================================

    /**
     * The resources a service requires, in their CP order. Memoized for the
     * request (#181): a month of availability asks for them on every day.
     *
     * @param bool $fresh Read the saved state and refresh the memo. The booking
     *   path does this inside its locks; claimUnits() reads them again with a
     *   lock on the service row (#206).
     * @return ResourceRequirement[]
     */
    public function getRequirements(?int $serviceId, bool $fresh = false): array
    {
        if (!$serviceId) {
            return [];
        }
        if (!$fresh && isset($this->requirementsCache[$serviceId])) {
            return $this->requirementsCache[$serviceId];
        }
        // The resource-only answer depends on the requirements.
        unset($this->resourceOnlyCache[$serviceId]);

        return $this->requirementsCache[$serviceId] = array_map(
            fn(array $row) => new ResourceRequirement((int)$row['resourceId'], (int)$row['quantity'], (bool)$row['perSeat']),
            (new Query())
                ->select(['resourceId', 'quantity', 'perSeat'])
                ->from(ServiceResourceRecord::tableName())
                ->where(['serviceId' => $serviceId])
                ->orderBy(['sortOrder' => SORT_ASC, 'id' => SORT_ASC])
                ->all(),
        );
    }

    /** @return array<array{label: string, value: int}> Every resource, for a CP select. */
    public function getResourceOptions(): array
    {
        return array_map(
            fn(BookableResource $resource) => ['label' => (string)$resource->title, 'value' => (int)$resource->id],
            BookableResource::find()->siteId('*')->status(null)->orderBy(['title' => SORT_ASC])->all(),
        );
    }

    /**
     * A service that requires resources and has no enabled employee. It books
     * without staff, so it is employee-less even without a service schedule.
     */
    public function isResourceOnlyService(?int $serviceId, bool $fresh = false): bool
    {
        if (!$serviceId) {
            return false;
        }
        if ($fresh) {
            $this->getRequirements($serviceId, true);
        }

        return $this->resourceOnlyCache[$serviceId] ??= $this->hasRequirements($serviceId)
            && (int)Employee::find()->siteId('*')->serviceId($serviceId)->enabled()->count() === 0;
    }

    public function hasRequirements(?int $serviceId): bool
    {
        return $serviceId !== null && $this->getRequirements($serviceId) !== [];
    }

    /**
     * Replace a service's requirements. Rows with no resource are skipped; a
     * resource listed twice keeps its first row.
     *
     * When the requirements change, the service's upcoming bookings hold the
     * new units at once. Otherwise a room added to a service that already has
     * bookings would look free at those times.
     *
     * It locks the service row, so a booking that is being saved commits first
     * and gets its units too, and a new booking waits for the change (#206).
     * Call it outside a transaction: a snapshot from before the wait would
     * miss that booking.
     *
     * @param array<array{resourceId: int|string, quantity?: int|string, perSeat?: bool|string}> $rows
     */
    public function setRequirementsForService(int $serviceId, array $rows): void
    {
        $requirements = [];
        foreach ($rows as $row) {
            $resourceId = (int)($row['resourceId'] ?? 0);
            if ($resourceId > 0) {
                $requirements[$resourceId] ??= new ResourceRequirement(
                    $resourceId,
                    max(1, (int)($row['quantity'] ?? 1)),
                    filter_var($row['perSeat'] ?? false, FILTER_VALIDATE_BOOLEAN),
                );
            }
        }
        $requirements = array_values($requirements);
        if ($requirements == $this->getRequirements($serviceId, true)) {
            return;
        }
        if (Craft::$app->getDb()->getTransaction() !== null) {
            Craft::warning("setRequirementsForService({$serviceId}) runs inside a transaction: its back-fill can miss a booking that commits meanwhile (#206)", __METHOD__);
        }
        $this->clearRequirementsCache();

        $transaction = Craft::$app->getDb()->beginTransaction();
        try {
            // First statement: wait for the bookings of this service that are
            // being saved, so the reads below see them (#206).
            $this->lockServiceRows([$serviceId], true);
            if ($requirements == $this->getRequirements($serviceId, true)) {
                $transaction->commit();
                return;
            }

            ServiceResourceRecord::deleteAll(['serviceId' => $serviceId]);
            foreach ($requirements as $sortOrder => $requirement) {
                $record = new ServiceResourceRecord();
                $record->serviceId = $serviceId;
                $record->resourceId = $requirement->resourceId;
                $record->quantity = $requirement->quantity;
                $record->perSeat = $requirement->perSeat;
                $record->sortOrder = $sortOrder;
                $record->uid = StringHelper::UUID();
                $record->save(false);
            }

            $upcoming = (new Query())
                ->select(['id', 'quantity'])
                ->from(ReservationRecord::tableName())
                ->where(['serviceId' => $serviceId, 'eventDateId' => null, 'status' => ReservationRecord::HOLDING_STATUSES])
                ->andWhere(['>=', new Expression('COALESCE([[endDate]], [[bookingDate]])'), $this->today()])
                ->all();
            foreach ($upcoming as $row) {
                $this->writeUnits((int)$row['id'], $requirements, (int)$row['quantity']);
            }
            $transaction->commit();
            // The reads above filled the memo with the old requirements.
            $this->clearRequirementsCache();
        } catch (\Throwable $e) {
            $transaction->rollBack();
            throw $e;
        }
    }

    /**
     * Lock the resources a service requires until {@see releaseLocks()}.
     *
     * Take the locks BEFORE a transaction starts, so that the checks inside it
     * read every booking that committed while this request waited. Keys this
     * request already holds are skipped, so nested calls are safe. The lock is
     * per resource, not per day: a multi-day and a timed booking of the same
     * room must exclude each other.
     *
     * @return string[] The keys this call took; pass them to releaseLocks()
     * @throws BookingConflictException When a lock stays busy
     */
    public function acquireLocks(?int $serviceId): array
    {
        $taken = [];
        foreach (self::lockKeysFor(array_map(fn(ResourceRequirement $r) => $r->resourceId, $this->getRequirements($serviceId, true))) as $key) {
            if (isset($this->heldLocks[$key])) {
                continue;
            }
            if (!Booked::getInstance()->mutex->get()->acquire($key, 10)) {
                $this->releaseLocks($taken);
                throw new BookingConflictException(Craft::t('booked', 'booking.systemBusy'));
            }
            $this->heldLocks[$key] = true;
            $taken[] = $key;
        }
        if ($serviceId) {
            $this->lockedServices[$serviceId] = true;
        }

        return $taken;
    }

    /**
     * Lock the row of each service for the rest of the current transaction:
     * shared for a booking, exclusive for a requirement change (#206).
     * Bookings do not wait for each other; a requirement change waits for the
     * bookings that are being saved, and they wait for it. The database frees
     * the locks at the commit.
     *
     * @param int[] $serviceIds Locked in id order, so two callers cannot deadlock
     */
    private function lockServiceRows(array $serviceIds, bool $exclusive): void
    {
        $serviceIds = array_values(array_unique(array_filter(array_map('intval', $serviceIds))));
        sort($serviceIds);
        $db = Craft::$app->getDb();
        foreach ($serviceIds as $serviceId) {
            $db->createCommand('SELECT [[id]] FROM {{%booked_services}} WHERE [[id]] = :id ' . $this->lockClause($exclusive), [':id' => $serviceId])
                ->queryScalar();
        }
    }

    private function lockClause(bool $exclusive): string
    {
        if ($exclusive) {
            return 'FOR UPDATE';
        }

        return Craft::$app->getDb()->getIsPgsql() ? 'FOR SHARE' : 'LOCK IN SHARE MODE';
    }

    /**
     * The requirements as committed now, with a locking read. A plain read in
     * a MySQL transaction can return the snapshot from its first read, from
     * before a requirement change that committed meanwhile.
     *
     * @return ResourceRequirement[]
     */
    private function readRequirementsLocked(int $serviceId): array
    {
        $query = (new Query())
            ->select(['resourceId', 'quantity', 'perSeat'])
            ->from(ServiceResourceRecord::tableName())
            ->where(['serviceId' => $serviceId])
            ->orderBy(['sortOrder' => SORT_ASC, 'id' => SORT_ASC])
            ->createCommand();
        // setSql() drops the bound values, so build the locking command anew.
        $rows = Craft::$app->getDb()
            ->createCommand($query->getSql() . ' ' . $this->lockClause(false), $query->params)
            ->queryAll();

        $requirements = array_map(
            fn(array $row) => new ResourceRequirement((int)$row['resourceId'], (int)$row['quantity'], (bool)$row['perSeat']),
            $rows,
        );
        unset($this->resourceOnlyCache[$serviceId]);

        return $this->requirementsCache[$serviceId] = $requirements;
    }

    /** @param string[] $keys */
    public function releaseLocks(array $keys): void
    {
        foreach (array_reverse($keys) as $key) {
            Booked::getInstance()->mutex->get()->release($key);
            unset($this->heldLocks[$key]);
        }
        if ($this->heldLocks === []) {
            $this->lockedServices = [];
        }
    }

    /**
     * @param int[] $resourceIds
     * @return string[] One mutex name per resource, sorted by resource id
     */
    public static function lockKeysFor(array $resourceIds): array
    {
        $ids = array_values(array_unique(array_map('intval', $resourceIds)));
        sort($ids);

        return array_map(fn(int $id) => "booked-resource-{$id}", $ids);
    }

    // =========================================================================
    // Opening hours
    // =========================================================================

    /**
     * @param int[] $scheduleIds Schedule ids in order
     */
    public function setSchedulesForResource(int $resourceId, array $scheduleIds): void
    {
        $transaction = Craft::$app->getDb()->beginTransaction();
        try {
            // Links to trashed schedules stay for a restore (#197).
            [$condition, $kept] = TrashedElements::syncCondition(ResourceScheduleAssignmentRecord::class, 'resourceId', $resourceId, 'scheduleId');
            ResourceScheduleAssignmentRecord::deleteAll($condition);
            foreach (array_values(array_diff(array_unique(array_map('intval', $scheduleIds)), $kept)) as $sortOrder => $scheduleId) {
                $record = new ResourceScheduleAssignmentRecord();
                $record->resourceId = $resourceId;
                $record->scheduleId = $scheduleId;
                $record->sortOrder = $sortOrder;
                $record->uid = StringHelper::UUID();
                $record->save(false);
            }
            $transaction->commit();
        } catch (\Throwable $e) {
            $transaction->rollBack();
            throw $e;
        }
    }

    /** @return Schedule[] */
    public function getSchedulesForResource(int $resourceId): array
    {
        $ids = ResourceScheduleAssignmentRecord::find()
            ->select(['scheduleId'])
            ->where(['resourceId' => $resourceId])
            ->orderBy(['sortOrder' => SORT_ASC])
            ->column();
        if (empty($ids)) {
            return [];
        }

        $schedules = Schedule::find()->siteId('*')->id($ids)->status(null)->indexBy('id')->all();

        return array_values(array_filter(array_map(fn($id) => $schedules[$id] ?? null, $ids)));
    }

    /**
     * The resource's open windows on a date, in minutes. Null means the
     * resource has no schedule and does not restrict the time. An empty list
     * means it is closed all day.
     *
     * @return array<array{0: int, 1: int}>|null
     */
    public function getOpenWindows(int $resourceId, string $date): ?array
    {
        foreach (Booked::getInstance()->getBlackoutDate()->getBlackoutsForDate($date) as $blackout) {
            if (in_array($resourceId, $blackout['resourceIds'], true)) {
                return [];
            }
        }

        $schedules = $this->getSchedulesForResource($resourceId);
        if (empty($schedules)) {
            return null;
        }

        $active = [];
        foreach ($schedules as $sortOrder => $schedule) {
            if ($schedule->enabled && $schedule->isActiveOn($date)) {
                $clone = clone $schedule;
                $clone->sortOrder = $sortOrder;
                $active[] = $clone;
            }
        }
        if (empty($active)) {
            return [];
        }

        $schedule = ScheduleAssignmentService::sortByDateSpecificityAndSortOrder($active)[0];
        $dayOfWeek = (int)(new \DateTime($date))->format('N');

        $windows = [];
        foreach ($schedule->getWorkingSlotsForDay($dayOfWeek) as $slot) {
            if (empty($slot['start']) || empty($slot['end'])) {
                continue;
            }
            $windows[] = [self::minutes($slot['start']), self::minutes($slot['end'])];
        }

        return $windows;
    }

    /**
     * Opening hours shared by every resource a service requires, as time
     * windows for slot generation. Used by resource-only services that have no
     * schedule of their own. Null when no required resource has a schedule.
     *
     * @return array<array{start: string, end: string}>|null
     */
    public function getSharedOpeningWindows(int $serviceId, string $date): ?array
    {
        $shared = null;
        foreach ($this->getRequirements($serviceId) as $requirement) {
            $windows = $this->getOpenWindows($requirement->resourceId, $date);
            if ($windows === null) {
                continue;
            }
            $shared = $shared === null ? $windows : self::intersect($shared, $windows);
        }

        if ($shared === null) {
            return null;
        }

        return array_map(fn(array $w) => ['start' => self::time($w[0]), 'end' => self::time($w[1])], $shared);
    }

    // =========================================================================
    // Occupancy
    // =========================================================================

    /**
     * The units taken from these resources on a date, as minute intervals.
     *
     * Counts bookings from every service, plus the soft locks of other
     * customers when $includeHolds is true. Bookings with no time and multi-day
     * bookings take the whole day. Intervals are widened so that the longer of
     * the two services' buffers fits between two bookings.
     *
     * @param int[] $resourceIds
     * @return array<int, array<array{start: int, end: int, units: int}>> keyed by resource id
     */
    public function getOccupancy(array $resourceIds, string $date, ?Service $candidate = null, ?int $excludeReservationId = null, bool $includeHolds = false, ?string $excludeToken = null): array
    {
        $result = array_fill_keys($resourceIds, []);
        if (empty($resourceIds)) {
            return $result;
        }

        // Day services store their buffers in days, so a booking that ended
        // yesterday can still take today.
        $padDays = (int)(new Query())
            ->from(['s' => '{{%booked_services}}'])
            ->innerJoin(['e' => '{{%elements}}'], '[[e.id]] = [[s.id]] AND [[e.dateDeleted]] IS NULL')
            ->where(['s.durationType' => ['days', 'flexible_days']])
            ->max('GREATEST(COALESCE([[bufferBefore]], 0), COALESCE([[bufferAfter]], 0))');
        $from = (new \DateTime($date))->modify("-{$padDays} days")->format('Y-m-d');
        $to = (new \DateTime($date))->modify("+{$padDays} days")->format('Y-m-d');

        $bookings = (new Query())
            ->select(['rr.resourceId', 'units' => 'rr.quantity', 'r.startTime', 'r.endTime', 'date' => 'r.bookingDate', 'r.endDate', 'r.serviceId'])
            ->from(['rr' => ReservationResourceRecord::tableName()])
            ->innerJoin(['r' => ReservationRecord::tableName()], '[[r.id]] = [[rr.reservationId]]')
            ->innerJoin(['e' => '{{%elements}}'], '[[e.id]] = [[r.id]]')
            ->where(['rr.resourceId' => $resourceIds, 'r.status' => ReservationRecord::HOLDING_STATUSES, 'e.dateDeleted' => null])
            ->andWhere(['<=', 'r.bookingDate', $to])
            ->andWhere(['>=', new Expression('COALESCE([[r.endDate]], [[r.bookingDate]])'), $from])
            ->andFilterWhere(['not', ['r.id' => $excludeReservationId]])
            ->all();

        $holds = [];
        if ($includeHolds) {
            $holds = (new Query())
                ->select(['sr.resourceId', 'sr.quantity', 'sr.perSeat', 'party' => 'l.quantity', 'l.startTime', 'l.endTime', 'l.date', 'l.endDate', 'l.serviceId'])
                ->from(['l' => SoftLockRecord::tableName()])
                ->innerJoin(['sr' => ServiceResourceRecord::tableName()], '[[sr.serviceId]] = [[l.serviceId]]')
                ->where(['sr.resourceId' => $resourceIds])
                ->andWhere(['>', 'l.expiresAt', Db::prepareDateForDb(new \DateTime())])
                ->andWhere(['<=', 'l.date', $to])
                ->andWhere(['>=', new Expression('COALESCE([[l.endDate]], [[l.date]])'), $from])
                ->andFilterWhere(['not', ['l.token' => $excludeToken]])
                ->all();
            foreach ($holds as &$hold) {
                $hold['units'] = (new ResourceRequirement((int)$hold['resourceId'], (int)$hold['quantity'], (bool)$hold['perSeat']))->unitsFor((int)$hold['party']);
            }
            unset($hold);
        }

        $rows = array_merge($bookings, $holds);
        $serviceIds = array_unique(array_filter(array_column($rows, 'serviceId')));
        $services = $serviceIds
            ? Service::find()->siteId('*')->unique()->status(null)->id($serviceIds)->indexBy('id')->all()
            : [];

        foreach ($rows as $row) {
            $interval = $this->toInterval($row, $date, $services[$row['serviceId']] ?? null, $candidate);
            if ($interval !== null) {
                $result[(int)$row['resourceId']][] = $interval + ['units' => max(1, (int)$row['units'])];
            }
        }

        return $result;
    }

    /** @return array{start: int, end: int}|null Null when the row does not touch the date */
    private function toInterval(array $row, string $date, ?Service $service, ?Service $candidate): ?array
    {
        $first = (string)$row['date'];
        $last = (string)($row['endDate'] ?: $first);
        if ($service?->isDayService()) {
            $first = (new \DateTime($first))->modify('-' . (int)$service->bufferBefore . ' days')->format('Y-m-d');
            $last = (new \DateTime($last))->modify('+' . (int)$service->bufferAfter . ' days')->format('Y-m-d');
        }
        if ($date < $first || $date > $last) {
            return null;
        }

        $startTime = (string)$row['startTime'];
        $endTime = (string)$row['endTime'];
        if ($first !== $last || $startTime === '' || ($endTime !== '' && self::minutes($startTime) === self::minutes($endTime))) {
            return ['start' => 0, 'end' => ResourceOccupancy::DAY_END];
        }

        $start = self::minutes($startTime);
        $end = $endTime !== '' ? self::minutes($endTime) : $start + (int)($service->duration ?? 60);
        if ($end < $start) {
            $end = ResourceOccupancy::DAY_END;
        }
        [$ownBefore, $ownAfter] = self::minuteBuffers($service);
        [$newBefore, $newAfter] = self::minuteBuffers($candidate);

        return ['start' => $start - max($ownBefore, $newAfter), 'end' => $end + max($ownAfter, $newBefore)];
    }

    /** @return array{0: int, 1: int} */
    private static function minuteBuffers(?Service $service): array
    {
        return $service === null || $service->isDayService()
            ? [0, 0]
            : [(int)$service->bufferBefore, (int)$service->bufferAfter];
    }

    /**
     * Drop the slots whose resources cannot hold the party, and cap each kept
     * slot's availableCapacity at what the resources allow. Services without
     * requirements get their slots back unchanged.
     */
    public function filterSlots(array $slots, Service $service, string $date, int $partySize = 1, ?int $excludeReservationId = null, ?string $softLockToken = null): array
    {
        if (empty($slots) || empty($requirements = $this->getRequirements($service->id))) {
            return $slots;
        }

        $context = $this->loadContext($requirements, $service, $date, $excludeReservationId, true, $softLockToken);

        $kept = [];
        foreach ($slots as $slot) {
            $cap = $this->partyCap(
                $requirements,
                $context,
                self::minutes($slot['time']),
                self::minutes($slot['endTime']),
                isset($slot['locationId']) ? (int)$slot['locationId'] : null,
            );
            if ($cap < max(1, $partySize)) {
                continue;
            }
            if ($cap !== PHP_INT_MAX) {
                $slot['availableCapacity'] = min($slot['availableCapacity'] ?? $cap, $cap);
            }
            $kept[] = $slot;
        }

        return $kept;
    }

    /**
     * Whether a day-based booking finds its resources open and free on every
     * day. Like the seat check, it leaves holds to {@see SoftLockService}.
     */
    public function isRangeAvailable(int $serviceId, string $startDate, string $endDate, int $partySize, ?int $locationId = null): bool
    {
        if (empty($requirements = $this->getRequirements($serviceId))) {
            return true;
        }

        $service = Service::find()->siteId('*')->status(null)->id($serviceId)->one();
        foreach (MultiDayAvailabilityService::getDatesInRange($startDate, $endDate) as $date) {
            $context = $this->loadContext($requirements, $service, $date, null, false, null);
            // A day booking takes the whole day; it only needs the resource to open at all.
            $context['openWindows'] = array_map(fn(?array $windows) => $windows === [] ? [] : null, $context['openWindows']);
            if ($this->partyCap($requirements, $context, 0, ResourceOccupancy::DAY_END, $locationId) < $partySize) {
                return false;
            }
        }

        return $this->fits($service, $requirements, $startDate, $endDate, null, null, $partySize);
    }

    /**
     * Whether other customers' holds, and not bookings, are what leaves too few
     * units. Full resources are refused later with their own message.
     */
    public function isBlockedByHolds(int $serviceId, string $startDate, ?string $endDate, ?string $startTime, ?string $endTime, int $partySize, ?string $excludeToken = null): bool
    {
        if (empty($requirements = $this->getRequirements($serviceId))) {
            return false;
        }

        $service = Service::find()->siteId('*')->status(null)->id($serviceId)->one();

        return !$this->fits($service, $requirements, $startDate, $endDate, $startTime, $endTime, $partySize, null, true, $excludeToken)
            && $this->fits($service, $requirements, $startDate, $endDate, $startTime, $endTime, $partySize);
    }

    /**
     * Record the units a saved reservation holds, after checking that they are
     * free. Reservation::afterSave() calls this inside the save transaction, so
     * that every way to create or change a booking is covered.
     *
     * @param array|null $previous The stored attributes before this save, or null for a new booking
     * @throws BookingConflictException
     */
    public function claimUnits(Reservation $reservation, ?array $previous): void
    {
        if (!in_array($reservation->status, ReservationRecord::HOLDING_STATUSES, true)) {
            return;
        }

        $wasHolding = $previous !== null && in_array($previous['status'], ReservationRecord::HOLDING_STATUSES, true);
        // Before 1.11.1 a no-show freed its units, so another booking may hold
        // them now: check again when a no-show becomes pending or confirmed (#180).
        $revived = $previous !== null && $previous['status'] === ReservationRecord::STATUS_NO_SHOW
            && $reservation->status !== ReservationRecord::STATUS_NO_SHOW;
        $moved = !$wasHolding || $revived;
        foreach (['serviceId', 'eventDateId', 'bookingDate', 'endDate', 'startTime', 'endTime'] as $attribute) {
            $value = fn($v) => str_ends_with($attribute, 'Time') ? substr((string)$v, 0, 5) : (string)$v;
            $moved = $moved || $value($previous[$attribute] ?? '') !== $value($reservation->$attribute);
        }
        $grown = $previous === null || (int)$reservation->quantity > (int)$previous['quantity'];
        if (!$moved && !$grown && (int)$reservation->quantity === (int)$previous['quantity']) {
            // Nothing that touches the units changed: keep what was booked.
            return;
        }

        // Event dates do not use resources (#158).
        $requirements = $reservation->eventDateId || !$reservation->serviceId ? [] : $this->requirementsForClaim($reservation, $previous);
        if ($requirements && ($moved || $grown) && !$reservation->skipResourceCheck && !$this->canHold($reservation)) {
            throw new BookingConflictException(Craft::t('booked', 'booking.resourceUnavailable'));
        }

        $this->writeUnits((int)$reservation->id, $requirements, (int)$reservation->quantity);
    }

    /**
     * The requirements to claim, read so that a requirement change cannot
     * pass this booking (#206): its service row (and the old one, after a
     * move) stays share-locked until the booking commits, and the read sees
     * a change that committed before.
     *
     * @return ResourceRequirement[]
     * @throws BookingConflictException When the requirements changed after acquireLocks() locked their resources
     */
    private function requirementsForClaim(Reservation $reservation, ?array $previous): array
    {
        $serviceId = (int)$reservation->serviceId;
        if (Craft::$app->getDb()->getTransaction() === null) {
            return $this->getRequirements($serviceId, true);
        }

        $this->lockServiceRows([$serviceId, (int)($previous['serviceId'] ?? 0)], false);
        $requirements = $this->readRequirementsLocked($serviceId);

        if (isset($this->lockedServices[$serviceId]) && array_diff(
            self::lockKeysFor(array_map(fn(ResourceRequirement $r) => $r->resourceId, $requirements)),
            array_keys($this->heldLocks),
        )) {
            // A room was added after acquireLocks(): its lock is not held here.
            throw new BookingConflictException(Craft::t('booked', 'booking.systemBusy'));
        }

        return $requirements;
    }

    /** Whether the resources have room for a reservation, besides the units it already holds. */
    public function canHold(Reservation $reservation): bool
    {
        if ($reservation->eventDateId || empty($requirements = $this->getRequirements($reservation->serviceId, true))) {
            return true;
        }

        return $this->fits(
            Service::find()->siteId('*')->status(null)->id($reservation->serviceId)->one(),
            $requirements,
            $reservation->bookingDate,
            $reservation->endDate,
            $reservation->startTime,
            $reservation->endTime,
            (int)$reservation->quantity,
            $reservation->id,
        );
    }

    /** Whether enough units are free for a booking, opening hours aside. */
    private function fits(?Service $service, array $requirements, string $startDate, ?string $endDate, ?string $startTime, ?string $endTime, int $partySize, ?int $excludeReservationId = null, bool $includeHolds = false, ?string $excludeToken = null): bool
    {
        $ids = array_map(fn(ResourceRequirement $r) => $r->resourceId, $requirements);
        $quantities = BookableResource::find()->siteId('*')->status(null)->id($ids)->indexBy('id')->all();

        // The candidate is read like a stored row, without its minute buffers:
        // getOccupancy() already leaves room for them. Day buffers add days.
        $row = ['date' => $startDate, 'endDate' => $endDate, 'startTime' => $startTime, 'endTime' => $endTime];
        $first = $startDate;
        $last = $endDate ?: $startDate;
        if ($service?->isDayService()) {
            $first = (new \DateTime($first))->modify('-' . (int)$service->bufferBefore . ' days')->format('Y-m-d');
            $last = (new \DateTime($last))->modify('+' . (int)$service->bufferAfter . ' days')->format('Y-m-d');
        }

        $dates = MultiDayAvailabilityService::getDatesInRange($first, $last);
        // No dates (unreadable, or the end before the start): nothing was checked.
        if ($dates === []) {
            return false;
        }
        foreach ($dates as $date) {
            $occupancy = $this->getOccupancy($ids, $date, $service, $excludeReservationId, $includeHolds, $excludeToken);
            $slot = $first === $last
                ? $this->toInterval($row, $date, null, null)
                : ['start' => 0, 'end' => ResourceOccupancy::DAY_END];
            foreach ($requirements as $requirement) {
                $free = ResourceOccupancy::freeUnits($occupancy[$requirement->resourceId], $quantities[$requirement->resourceId]->quantity ?? 0, $slot['start'], $slot['end']);
                if ($free < $requirement->unitsFor($partySize)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * The largest party the required resources allow in [start, end).
     * PHP_INT_MAX when only per-booking requirements apply and all are met;
     * 0 when a resource is disabled, closed, at another location, or full.
     */
    private function partyCap(array $requirements, array $context, int $start, int $end, ?int $locationId): int
    {
        $cap = PHP_INT_MAX;
        foreach ($requirements as $requirement) {
            $resource = $context['resources'][$requirement->resourceId] ?? null;
            $windows = $context['openWindows'][$requirement->resourceId] ?? null;
            if (!$resource?->enabled
                || ($locationId !== null && $resource->locationId !== null && $resource->locationId !== $locationId)
                || ($windows !== null && !self::inside($windows, $start, $end))
            ) {
                return 0;
            }

            $free = ResourceOccupancy::freeUnits($context['occupancy'][$requirement->resourceId], $resource->quantity, $start, $end);
            $cap = min($cap, $requirement->perSeat
                ? intdiv($free, $requirement->quantity)
                : ($free >= $requirement->quantity ? PHP_INT_MAX : 0));
        }

        return $cap;
    }

    /** @param ResourceRequirement[] $requirements */
    private function writeUnits(int $reservationId, array $requirements, int $partySize): void
    {
        ReservationResourceRecord::deleteAll(['reservationId' => $reservationId]);
        foreach ($requirements as $requirement) {
            $record = new ReservationResourceRecord();
            $record->reservationId = $reservationId;
            $record->resourceId = $requirement->resourceId;
            $record->quantity = $requirement->unitsFor($partySize);
            $record->save(false);
        }
    }

    /**
     * The resources a booking holds, with the number of units.
     *
     * @return array<array{id: int, title: string, quantity: int}>
     */
    public function getReservedResources(?int $reservationId): array
    {
        if (!$reservationId) {
            return [];
        }

        $units = (new Query())
            ->select(['quantity'])
            ->from(ReservationResourceRecord::tableName())
            ->where(['reservationId' => $reservationId])
            ->indexBy('resourceId')
            ->column();
        if (empty($units)) {
            return [];
        }

        // A past booking still names a resource that is disabled or in the trash.
        $resources = BookableResource::find()->siteId('*')->status(null)->trashed(null)->id(array_keys($units))->orderBy('title')->all();

        return array_map(fn(BookableResource $resource) => [
            'id' => (int)$resource->id,
            'title' => (string)$resource->title,
            'quantity' => (int)$units[$resource->id],
        ], $resources);
    }

    /** For emails, calendar files and exports: "Studio, Projector × 2". */
    public function getReservedResourceNames(?int $reservationId): string
    {
        return implode(', ', array_map(
            fn(array $r) => $r['quantity'] > 1 ? "{$r['title']} × {$r['quantity']}" : $r['title'],
            $this->getReservedResources($reservationId),
        ));
    }

    /**
     * Other services that need a resource this service also needs.
     *
     * @return int[]
     */
    public function getServiceIdsSharingResources(int $serviceId): array
    {
        $resourceIds = array_map(fn(ResourceRequirement $r) => $r->resourceId, $this->getRequirements($serviceId));

        return $resourceIds === [] ? [] : array_map('intval', (new Query())
            ->select(['serviceId'])
            ->distinct()
            ->from(ServiceResourceRecord::tableName())
            ->where(['resourceId' => $resourceIds])
            ->andWhere(['not', ['serviceId' => $serviceId]])
            ->column());
    }

    /**
     * Booked against open unit-hours for each enabled resource. Buffers count as
     * booked. A resource without opening hours counts as open all day.
     *
     * @return array<array{id: int, title: string, openHours: float, bookedHours: float, utilizationPct: float}>
     */
    public function getUtilization(string $startDate, string $endDate): array
    {
        $resources = BookableResource::find()->siteId('*')->orderBy('title')->indexBy('id')->all();
        $open = $booked = array_fill_keys(array_keys($resources), 0);

        for ($day = new \DateTime($startDate); $day->format('Y-m-d') <= $endDate; $day->modify('+1 day')) {
            $date = $day->format('Y-m-d');
            $occupancy = $this->getOccupancy(array_keys($resources), $date);
            foreach ($resources as $id => $resource) {
                foreach ($this->getOpenWindows($id, $date) ?? [[0, ResourceOccupancy::DAY_END]] as [$from, $to]) {
                    $open[$id] += ($to - $from) * $resource->quantity;
                    foreach ($occupancy[$id] as $interval) {
                        $booked[$id] += max(0, min($to, $interval['end']) - max($from, $interval['start'])) * $interval['units'];
                    }
                }
            }
        }

        return array_values(array_map(fn(BookableResource $resource) => [
            'id' => (int)$resource->id,
            'title' => (string)$resource->title,
            'openHours' => round($open[$resource->id] / 60, 1),
            'bookedHours' => round($booked[$resource->id] / 60, 1),
            'utilizationPct' => $open[$resource->id] > 0 ? round(min(100, $booked[$resource->id] / $open[$resource->id] * 100), 1) : 0.0,
        ], $resources));
    }

    /** @return array{resources: array<int, BookableResource>, occupancy: array, openWindows: array<int, array|null>} */
    private function loadContext(array $requirements, ?Service $service, string $date, ?int $excludeReservationId, bool $includeHolds, ?string $softLockToken): array
    {
        $ids = array_map(fn(ResourceRequirement $r) => $r->resourceId, $requirements);
        $openWindows = [];
        foreach ($ids as $id) {
            $openWindows[$id] = $this->getOpenWindows($id, $date);
        }

        return [
            'resources' => BookableResource::find()->siteId('*')->status(null)->id($ids)->indexBy('id')->all(),
            'occupancy' => $this->getOccupancy($ids, $date, $service, $excludeReservationId, $includeHolds, $softLockToken),
            'openWindows' => $openWindows,
        ];
    }

    private function today(): string
    {
        return (new \DateTime('today', new \DateTimeZone(Craft::$app->getTimeZone())))->format('Y-m-d');
    }

    private static function minutes(string $time): int
    {
        $parts = explode(':', $time);

        return (int)$parts[0] * 60 + (int)($parts[1] ?? 0);
    }

    private static function time(int $minutes): string
    {
        return sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
    }

    /** Whether [start, end) lies inside one of the windows. */
    private static function inside(array $windows, int $start, int $end): bool
    {
        foreach ($windows as [$windowStart, $windowEnd]) {
            if ($start >= $windowStart && $end <= $windowEnd) {
                return true;
            }
        }

        return false;
    }

    /** @return array<array{0: int, 1: int}> */
    private static function intersect(array $a, array $b): array
    {
        $result = [];
        foreach ($a as [$aStart, $aEnd]) {
            foreach ($b as [$bStart, $bEnd]) {
                $start = max($aStart, $bStart);
                $end = min($aEnd, $bEnd);
                if ($end > $start) {
                    $result[] = [$start, $end];
                }
            }
        }
        usort($result, fn($x, $y) => $x[0] <=> $y[0]);

        return $result;
    }
}
