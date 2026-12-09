<?php

namespace anvildev\booked\services;

use anvildev\booked\elements\BlackoutDate;
use anvildev\booked\records\BlackoutDateRecord;
use Craft;
use craft\base\Component;
use craft\db\Query;
use craft\helpers\Db;

/**
 * Manages blackout dates -- blocked date ranges during which bookings are unavailable.
 *
 * Blackouts can be scoped globally, per-employee, or per-location. The availability
 * system subtracts blackout periods when calculating open slots.
 */
class BlackoutDateService extends Component
{
    /**
     * Get all active blackout periods for a date with their associated employee/location IDs.
     * Returns all data in a single query using LEFT JOINs, eliminating N+1 queries.
     *
     * @return array Array of ['id' => int, 'locationIds' => int[], 'employeeIds' => int[], 'resourceIds' => int[]]
     */
    public function getBlackoutsForDate(string $date): array
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            Craft::warning("getBlackoutsForDate called with invalid date format: '{$date}' (expected Y-m-d)", __METHOD__);
            return [];
        }

        $rows = (new Query())
            ->select(['b.id AS blackoutId', 'b.locationScoped', 'b.employeeScoped', 'b.resourceScoped', 'bl.locationId', 'be.employeeId', 'br.resourceId'])
            ->from(['b' => BlackoutDateRecord::tableName()])
            // A trashed blackout keeps its row for a restore (#197), so skip it here.
            ->innerJoin(['e' => '{{%elements}}'], '[[e.id]] = [[b.id]] AND [[e.dateDeleted]] IS NULL')
            ->leftJoin(
                ['bl' => '{{%booked_blackout_dates_locations}}'],
                '[[bl.blackoutDateId]] = [[b.id]]'
            )
            ->leftJoin(
                ['be' => '{{%booked_blackout_dates_employees}}'],
                '[[be.blackoutDateId]] = [[b.id]]'
            )
            ->leftJoin(
                ['br' => '{{%booked_blackout_dates_resources}}'],
                '[[br.blackoutDateId]] = [[b.id]]'
            )
            ->where(['b.isActive' => true])
            ->andWhere(['<=', 'b.startDate', $date])
            ->andWhere(['>=', 'b.endDate', $date])
            ->all();

        $blackouts = [];
        foreach ($rows as $row) {
            $id = (int) $row['blackoutId'];
            $blackouts[$id] ??= ['id' => $id, 'locationIds' => [], 'employeeIds' => [], 'resourceIds' => [], 'scoped' => [
                'locationIds' => (bool)$row['locationScoped'],
                'employeeIds' => (bool)$row['employeeScoped'],
                'resourceIds' => (bool)$row['resourceScoped'],
            ]];

            if ($row['locationId'] !== null) {
                $blackouts[$id]['locationIds'][(int) $row['locationId']] = true;
            }
            if ($row['employeeId'] !== null) {
                $blackouts[$id]['employeeIds'][(int) $row['employeeId']] = true;
            }
            if ($row['resourceId'] !== null) {
                $blackouts[$id]['resourceIds'][(int) $row['resourceId']] = true;
            }
        }

        $result = [];
        foreach ($blackouts as $b) {
            $lost = self::lostScope($b['scoped'], [
                'locationIds' => !empty($b['locationIds']),
                'employeeIds' => !empty($b['employeeIds']),
                'resourceIds' => !empty($b['resourceIds']),
            ]);
            if ($lost === self::APPLIES_TO_NOTHING) {
                continue;
            }
            $result[] = [
                'id' => $b['id'],
                'locationIds' => array_keys($b['locationIds']),
                'employeeIds' => array_keys($b['employeeIds']),
                'resourceIds' => array_keys($b['resourceIds']),
                // Its locations or employees were deleted for good; only its resources stay closed.
                'staffLost' => $lost === self::STAFF_LOST,
            ];
        }

        return $result;
    }

    private const SCOPE_TABLES = [
        'locationIds' => ['locationScoped', '{{%booked_blackout_dates_locations}}'],
        'employeeIds' => ['employeeScoped', '{{%booked_blackout_dates_employees}}'],
        'resourceIds' => ['resourceScoped', '{{%booked_blackout_dates_resources}}'],
    ];
    private const APPLIES_TO_NOTHING = 'nothing';
    private const STAFF_LOST = 'staff';

    /**
     * What a blackout still closes when parts of its scope were deleted for good (#202).
     *
     * Its locations and employees combine: a booking must match both. So when
     * either list is lost, that part closes nothing. Its resources are a
     * separate part. An empty list that was never set still means "all".
     *
     * @param array<string, bool> $scoped Per scope key: the blackout was saved with ids
     * @param array<string, bool> $hasIds Per scope key: ids still exist
     * @return string|null APPLIES_TO_NOTHING, STAFF_LOST, or null when nothing is lost
     */
    private static function lostScope(array $scoped, array $hasIds): ?string
    {
        // Rows without a flag (an import) still count as a scope.
        $isScoped = fn(string $key) => $scoped[$key] || $hasIds[$key];
        $isLost = fn(string $key) => $scoped[$key] && !$hasIds[$key];

        $staffLost = $isLost('locationIds') || $isLost('employeeIds');
        $resourceOnly = !$isScoped('locationIds') && !$isScoped('employeeIds') && $isScoped('resourceIds');
        $staffApplies = !$staffLost && !$resourceOnly;

        if (!$staffApplies && !$hasIds['resourceIds']) {
            return self::APPLIES_TO_NOTHING;
        }

        return $staffLost ? self::STAFF_LOST : null;
    }

    /**
     * The blackouts that list this location, employee or resource. Read them
     * before a hard delete: the delete cascades these rows.
     *
     * @return int[]
     */
    public function getBlackoutIdsScopedTo(int $elementId): array
    {
        $ids = [];
        foreach (self::SCOPE_TABLES as $key => [, $table]) {
            $column = substr($key, 0, -3) . 'Id';
            $ids = [...$ids, ...(new Query())->select(['blackoutDateId'])->from($table)->where([$column => $elementId])->column()];
        }

        return array_values(array_unique(array_map('intval', $ids)));
    }

    /**
     * Turn off the active blackouts that close nothing now, because their scope
     * was deleted for good (#202). This shows it in the control panel.
     *
     * @param int[]|null $blackoutIds Check only these; null checks all
     * @return int The number of blackouts turned off
     */
    public function deactivateLostScopes(?array $blackoutIds = null): int
    {
        if ($blackoutIds === []) {
            return 0;
        }

        $select = ['b.id', 'b.locationScoped', 'b.employeeScoped', 'b.resourceScoped'];
        foreach (self::SCOPE_TABLES as $key => [, $table]) {
            $select[$key] = (new Query())->select(['COUNT(*)'])->from(['s' => $table])->where('[[s.blackoutDateId]] = [[b.id]]');
        }
        $rows = (new Query())
            ->select($select)
            ->from(['b' => BlackoutDateRecord::tableName()])
            ->where(['b.isActive' => true])
            ->andWhere(['or', ['b.locationScoped' => true], ['b.employeeScoped' => true], ['b.resourceScoped' => true]])
            ->andFilterWhere(['b.id' => $blackoutIds])
            ->all();

        $lost = [];
        foreach ($rows as $row) {
            $scoped = $hasIds = [];
            foreach (self::SCOPE_TABLES as $key => [$flag]) {
                $scoped[$key] = (bool)$row[$flag];
                $hasIds[$key] = (int)$row[$key] > 0;
            }
            if (self::lostScope($scoped, $hasIds) === self::APPLIES_TO_NOTHING) {
                $lost[] = (int)$row['id'];
            }
        }

        if ($lost) {
            Craft::$app->getDb()->createCommand()
                ->update(BlackoutDateRecord::tableName(), ['isActive' => false], ['id' => $lost])
                ->execute();
            Craft::$app->getDb()->createCommand()
                ->update('{{%elements}}', ['dateUpdated' => Db::prepareDateForDb(new \DateTime())], ['id' => $lost], [], false)
                ->execute();
            Craft::$app->getElements()->invalidateCachesForElementType(BlackoutDate::class);
            Craft::warning('Turned off blackout dates whose scope was deleted: ' . implode(', ', $lost), __METHOD__);
        }

        return count($lost);
    }

    public function isDateBlackedOut(string $date, ?int $employeeId = null, ?int $locationId = null): bool
    {
        $blackouts = $this->getBlackoutsForDate($date);
        return !empty($blackouts) && $this->matchesAnyBlackout($blackouts, $employeeId, $locationId, $date);
    }

    /**
     * Whether a booking that needs no staff is blacked out. An employee's day
     * off must not close a room.
     */
    public function isDateBlackedOutWithoutStaff(string $date, ?int $locationId = null): bool
    {
        $blackouts = array_filter($this->getBlackoutsForDate($date), fn(array $blackout) => empty($blackout['employeeIds']));

        return $this->matchesAnyBlackout($blackouts, null, $locationId, $date);
    }

    /**
     * Check if any blackout applies to the given employee/location (in-memory matching).
     *
     * Global blackouts (no employee or location scope) always match. Scoped blackouts
     * match when the given employee/location overlaps with the blackout's scope. When
     * either identifier is null (unknown), scoped blackouts are conservatively treated
     * as matching — because the booking could be for any employee/location in the scope.
     *
     * @param array $blackouts Blackout records from getBlackoutsForDate()
     * @param int|null $employeeId Employee to check, or null (conservative: assumes match)
     * @param int|null $locationId Location to check, or null (conservative: assumes match)
     * @param string $date Used for log messages only; matching is done by the blackout date objects
     */
    public function matchesAnyBlackout(array $blackouts, ?int $employeeId, ?int $locationId, string $date = ''): bool
    {
        foreach ($blackouts as $blackout) {
            $allLocations = empty($blackout['locationIds']);
            $allEmployees = empty($blackout['employeeIds']);

            // Its locations or employees were deleted for good: it closes only its resources (#202).
            if (!empty($blackout['staffLost'])) {
                continue;
            }

            // Scoped to resources only: it closes those, not the whole business.
            // ResourceService reads it for the services that need them.
            if ($allLocations && $allEmployees && !empty($blackout['resourceIds'])) {
                continue;
            }

            // Global blackout (no scoping) — always applies
            if ($allLocations && $allEmployees) {
                Craft::debug("Date $date is blacked out (global)", __METHOD__);
                return true;
            }

            // Location match: true if blackout has no location scope, if the given
            // location is in the blackout's list, or conservatively if locationId is
            // unknown (null) — because the booking could be at any of the scoped locations.
            $locMatch = $allLocations || ($locationId !== null && in_array($locationId, $blackout['locationIds']));
            if ($locationId === null && !$allLocations) {
                $locMatch = true;
                Craft::info("Conservative blackout match: locationId is null, treating location-scoped blackout as potentially applying for date {$date}", __METHOD__);
            }

            // Employee match: true if blackout has no employee scope, if the given
            // employee is in the blackout's list, or conservatively if employeeId is
            // unknown (null) — because the booking could be for any of the scoped employees.
            $empMatch = $allEmployees || ($employeeId !== null && in_array($employeeId, $blackout['employeeIds']));
            if ($employeeId === null && !$allEmployees) {
                $empMatch = true;
                Craft::info("Conservative blackout match: employeeId is null, treating employee-scoped blackout as potentially applying for date {$date}", __METHOD__);
            }

            if ($locMatch && $empMatch) {
                Craft::debug("Date $date is blacked out (Employee: $employeeId, Location: $locationId)", __METHOD__);
                return true;
            }
        }

        return false;
    }
}
