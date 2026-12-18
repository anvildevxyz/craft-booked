<?php

namespace anvildev\booked\services;

use anvildev\booked\contracts\ReservationQueryInterface;
use anvildev\booked\elements\db\ReservationQuery;
use anvildev\booked\elements\Employee;
use anvildev\booked\records\EmployeeManagerRecord;
use anvildev\booked\records\ReservationResourceRecord;
use Craft;
use craft\base\Component;
use craft\db\Query;

/**
 * Centralizes permission logic for the Booked plugin.
 *
 * Provides employee lookup for staff scoping, and query-level
 * filtering so staff members see only their own bookings.
 * Sources: the employee the user IS (userId 1:1) plus employees
 * that employee manages via the booked_employee_managers junction table.
 */
class PermissionService extends Component
{
    /**
     * Request-scoped cache of employees by user ID.
     *
     * This cache lives only for the duration of a single HTTP request (or console command).
     * It is NOT persisted across requests since it is stored as an in-memory property.
     * For long-lived processes (e.g. queue workers handling multiple jobs), call
     * clearCache() between jobs to prevent stale data.
     *
     * @var array<int, Employee[]>
     */
    private array $employeesCache = [];

    /** @return Employee[] */
    public function getEmployeesForCurrentUser(): array
    {
        $user = Craft::$app->getUser()->getIdentity();
        return $user ? $this->getEmployeesForUser($user->id) : [];
    }

    /** @return Employee[] */
    public function getEmployeesForUser(int $userId): array
    {
        if (!isset($this->employeesCache[$userId])) {
            $ownEmployee = Employee::find()->siteId('*')->userId($userId)->one();
            $employees = [];

            if ($ownEmployee) {
                $employees[$ownEmployee->id] = $ownEmployee;

                $managedIds = EmployeeManagerRecord::find()
                    ->where(['employeeId' => $ownEmployee->id])
                    ->select(['managedEmployeeId'])
                    ->column();

                if ($managedIds) {
                    foreach (Employee::find()->siteId('*')->id($managedIds)->all() as $managed) {
                        $employees[$managed->id] = $managed;
                    }
                }
            }

            $this->employeesCache[$userId] = array_values($employees);
        }

        return $this->employeesCache[$userId];
    }

    /**
     * Clear the employees cache. Useful in long-lived processes (e.g. queue workers)
     * where the cache may become stale across different user contexts.
     */
    public function clearCache(): void
    {
        $this->employeesCache = [];
    }

    /**
     * Staff = has viewBookings but NOT manageBookings, and is linked to an Employee.
     *
     * @api Public developer API — available for plugin extensions and custom modules.
     */
    public function isStaffMember(): bool
    {
        $user = Craft::$app->getUser()->getIdentity();
        return $user
            && !$user->admin
            && $user->can('booked-viewBookings')
            && !$user->can('booked-manageBookings')
            && count($this->getEmployeesForCurrentUser()) > 0;
    }

    /** @return int[]|null Null means full access. */
    public function getStaffEmployeeIds(): ?array
    {
        $user = Craft::$app->getUser()->getIdentity();
        if (!$user
            || $user->admin
            || !$user->can('booked-viewBookings')
            || $user->can('booked-manageBookings')
        ) {
            return null;
        }

        $employees = $this->getEmployeesForCurrentUser();

        return count($employees) > 0
            ? array_map(fn(Employee $e) => $e->id, $employees)
            : [];
    }

    /**
     * Scope a reservation query to the current user's employees.
     *
     * @template T of ReservationQueryInterface
     * @param T $query
     * @return T
     */
    public function scopeReservationQuery(ReservationQueryInterface $query): ReservationQueryInterface
    {
        $ids = $this->getStaffEmployeeIds();
        if ($ids === null) {
            return $query;
        }

        // A booking without staff belongs to no employee. Staff who manage the
        // resources see it, because they prepare the room (#147).
        $seesResourceBookings = (bool)Craft::$app->getUser()->getIdentity()?->can('booked-manageResources');
        $resourceTable = str_replace(['{{%', '}}'], '', ReservationResourceRecord::tableName());

        // Craft 6-only: andWhere() on a ReservationQuery is a Craft 6 adapter
        // mixin built on a condition bridge with confirmed bugs
        // (MIGRATION_PLAN.md findings #10, #12), so this scopes through
        // Laravel's own query builder directly instead. The Craft 5/
        // non-Commerce ReservationModelQuery fallback is a real ActiveRecord
        // query, unaffected by any of that, and keeps using andWhere().
        if ($query instanceof ReservationQuery) {
            if ($seesResourceBookings) {
                $query->getQuery()->where(fn(\Illuminate\Database\Query\Builder $q) => $q
                    ->whereIn('booked_reservations.employeeId', $ids)
                    ->orWhere(fn(\Illuminate\Database\Query\Builder $q2) => $q2
                        ->whereNull('booked_reservations.employeeId')
                        ->whereIn('booked_reservations.id', fn(\Illuminate\Database\Query\Builder $sub) => $sub
                            ->select('reservationId')
                            ->from($resourceTable))));
                return $query;
            }

            if (empty($ids)) {
                // Empty managed employee list — return no results rather than
                // relying on the DB driver's handling of an empty IN().
                $query->getQuery()->whereRaw('0 = 1');
                return $query;
            }

            $query->getQuery()->whereIn('booked_reservations.employeeId', $ids);

            return $query;
        }

        if ($seesResourceBookings) {
            $query->andWhere(['or',
                ['booked_reservations.employeeId' => $ids],
                ['and',
                    ['booked_reservations.employeeId' => null],
                    ['booked_reservations.id' => (new Query())->select(['reservationId'])->from(ReservationResourceRecord::tableName())],
                ],
            ]);

            return $query;
        }

        if (empty($ids)) {
            // Empty managed employee list — return no results rather than relying on
            // Yii's handling of empty IN() which varies by DB driver.
            $query->andWhere('0=1');
            return $query;
        }

        $query->andWhere(['employeeId' => $ids]);

        return $query;
    }
}
