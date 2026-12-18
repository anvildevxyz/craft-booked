<?php

namespace anvildev\booked\controllers;

use anvildev\booked\Booked;
use anvildev\booked\controllers\traits\BookingHelpersTrait;
use anvildev\booked\controllers\traits\JsonResponseTrait;
use anvildev\booked\elements\Employee;
use anvildev\booked\elements\Schedule;
use anvildev\booked\helpers\FormFieldHelper;
use Craft;
use craft\web\Controller;
use craft\web\Response;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;

/**
 * Frontend schedule management (employee self-service + admin mode)
 */
class EmployeeScheduleController extends Controller
{
    use BookingHelpersTrait;
    use JsonResponseTrait;

    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }
        $this->requireLogin();
        return true;
    }

    public function actionIndex(?int $employeeId = null): Response
    {
        $canManageAll = $this->canManageAllEmployees();
        $employee = null;
        $isAdminMode = false;
        $employees = [];

        if ($employeeId !== null) {
            if (!$canManageAll) {
                throw new ForbiddenHttpException(Craft::t('booked', 'employeeSchedule.noPermissionManage'));
            }
            $employee = Employee::find()->siteId('*')->id($employeeId)->status(null)->one();
            if (!$employee) {
                throw new NotFoundHttpException(Craft::t('booked', 'errors.employeeNotFound'));
            }
            if (!$employee->userId) {
                throw new NotFoundHttpException(Craft::t('booked', 'employeeSchedule.noLinkedAccount'));
            }
            $isAdminMode = true;
        } elseif ($canManageAll) {
            $isAdminMode = true;
            $employees = $this->getAllEmployeesWithUsers();
        } else {
            $employee = $this->getEmployeeForCurrentUser();
            if (!$employee) {
                throw new ForbiddenHttpException(Craft::t('booked', 'employeeSchedule.notLinked'));
            }
        }

        $schedules = $employee
            ? Booked::getInstance()->getScheduleAssignment()->getSchedulesForEmployee($employee->id)
            : [];

        return $this->renderTemplate('booked/frontend/employee-schedule', [
            'employee' => $employee,
            'employees' => $employees,
            'schedules' => $schedules,
            'days' => [
                1 => Craft::t('booked', 'labels.monday'),
                2 => Craft::t('booked', 'labels.tuesday'),
                3 => Craft::t('booked', 'labels.wednesday'),
                4 => Craft::t('booked', 'labels.thursday'),
                5 => Craft::t('booked', 'labels.friday'),
                6 => Craft::t('booked', 'labels.saturday'),
                7 => Craft::t('booked', 'labels.sunday'),
            ],
            'isAdminMode' => $isAdminMode,
            'selectedEmployeeId' => $employee?->id,
        ]);
    }

    public function actionListEmployees(): Response
    {
        $this->requireAcceptsJson();

        if (!$this->canManageAllEmployees()) {
            throw new ForbiddenHttpException(Craft::t('booked', 'employeeSchedule.noPermissionView'));
        }

        return $this->jsonSuccess('', [
            'employees' => array_map(fn(Employee $e) => [
                'id' => $e->id,
                'title' => $e->title,
                'userId' => $e->userId,
                'userName' => $e->getUser()?->getName() ?? $e->title,
            ], $this->getAllEmployeesWithUsers()),
        ]);
    }

    public function actionGetSchedules(): Response
    {
        $this->requireAcceptsJson();

        $rawEmployeeId = Craft::$app->request->getParam('employeeId');

        if ($rawEmployeeId === null || $rawEmployeeId === '') {
            $employee = $this->getEmployeeForCurrentUser();
            if (!$employee) {
                return $this->jsonError(Craft::t('booked', 'employeeSchedule.notLinked'));
            }
        } else {
            $employee = $this->findEmployee($rawEmployeeId);
            if (!$employee) {
                return $this->jsonError(Craft::t('booked', 'errors.employeeNotFound'));
            }
            if (!$this->canManageEmployee($employee)) {
                throw new ForbiddenHttpException(Craft::t('booked', 'employeeSchedule.noPermissionViewSchedules'));
            }
        }

        return $this->jsonSuccess('', [
            'schedules' => array_map(fn(Schedule $s) => [
                'id' => $s->id,
                'title' => $s->title,
                'workingHours' => $s->workingHours,
                'startDate' => $s->startDate,
                'endDate' => $s->endDate,
                'enabled' => $s->enabled,
            ], Booked::getInstance()->getScheduleAssignment()->getSchedulesForEmployee($employee->id)),
        ]);
    }

    public function actionSaveSchedule(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();

        $request = Craft::$app->request;
        $rawScheduleId = $request->getBodyParam('id');
        $employee = $this->findEmployee($request->getRequiredBodyParam('employeeId'));
        if (!$employee) {
            return $this->jsonError(Craft::t('booked', 'errors.employeeNotFound'));
        }
        if (!$this->canManageEmployee($employee)) {
            throw new ForbiddenHttpException(Craft::t('booked', 'employeeSchedule.noPermissionManageSchedules'));
        }

        $scheduleAssignment = Booked::getInstance()->getScheduleAssignment();

        $isNew = $rawScheduleId === null || $rawScheduleId === '' || $rawScheduleId === '0' || $rawScheduleId === 0;
        if (!$isNew) {
            $schedule = $this->findSchedule($rawScheduleId);
            if (!$schedule) {
                return $this->jsonError(Craft::t('booked', 'employeeSchedule.scheduleNotFound'));
            }
            $canEdit = false;
            foreach ($schedule->getAssignedEmployees() as $assigned) {
                if ($this->canManageEmployee($assigned)) {
                    $canEdit = true;
                    break;
                }
            }
            if (!$canEdit) {
                throw new ForbiddenHttpException(Craft::t('booked', 'employeeSchedule.noPermissionEdit'));
            }
        } else {
            $schedule = new Schedule();
        }

        $schedule->title = $request->getBodyParam('title');

        $workingHours = $request->getBodyParam('workingHours', []);
        if (is_string($workingHours)) {
            $workingHours = json_decode($workingHours, true) ?? [];
        }
        $schedule->workingHours = FormFieldHelper::formatWorkingHoursFromRequest($workingHours);
        $schedule->startDate = FormFieldHelper::extractDateValue($request->getBodyParam('startDate'));
        $schedule->endDate = FormFieldHelper::extractDateValue($request->getBodyParam('endDate'));

        $enabled = $request->getBodyParam('enabled');
        $schedule->enabled = ($enabled === null || $enabled === '')
            ? true
            : in_array($enabled, [true, '1', 1, 'true'], true);

        if (!Craft::$app->elements->saveElement($schedule)) {
            return $this->jsonError(Craft::t('booked', 'employeeSchedule.saveFailed'), null, $schedule->getErrors());
        }

        if ($isNew) {
            $currentScheduleIds = $scheduleAssignment->getScheduleIdsForEmployee($employee->id);
            $currentScheduleIds[] = $schedule->id;
            $scheduleAssignment->setSchedulesForEmployee($employee->id, $currentScheduleIds);
        }

        return $this->jsonSuccess('', [
            'schedule' => [
                'id' => $schedule->id,
                'title' => $schedule->title,
                'enabled' => $schedule->enabled,
            ],
        ]);
    }

    public function actionDeleteSchedule(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();

        $request = Craft::$app->request;
        $schedule = $this->findSchedule($request->getRequiredBodyParam('id'));
        if (!$schedule) {
            return $this->jsonError(Craft::t('booked', 'employeeSchedule.scheduleNotFound'));
        }

        $rawEmployeeId = $request->getBodyParam('employeeId');
        if ($rawEmployeeId === null || $rawEmployeeId === '') {
            $employee = $this->getEmployeeForCurrentUser();
            if (!$employee) {
                return $this->jsonError(Craft::t('booked', 'employeeSchedule.notLinked'));
            }
        } else {
            $employee = $this->findEmployee($rawEmployeeId);
            if (!$employee) {
                return $this->jsonError(Craft::t('booked', 'errors.employeeNotFound'));
            }
        }

        if (!$this->canManageEmployee($employee)) {
            throw new ForbiddenHttpException(Craft::t('booked', 'employeeSchedule.noPermissionDelete'));
        }

        $scheduleAssignment = Booked::getInstance()->getScheduleAssignment();

        if (count($schedule->getAssignedEmployees()) > 1) {
            $scheduleAssignment->unassignScheduleFromEmployee($schedule->id, $employee->id);
            return $this->jsonSuccess(Craft::t('booked', 'employeeSchedule.unassigned'));
        }

        return Craft::$app->elements->deleteElement($schedule)
            ? $this->jsonSuccess(Craft::t('booked', 'employeeSchedule.deleted'))
            : $this->jsonError(Craft::t('booked', 'employeeSchedule.deleteFailed'));
    }

    public function actionAssignSchedule(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();

        $request = Craft::$app->request;
        $rawScheduleId = $request->getRequiredBodyParam('scheduleId');
        $employee = $this->findEmployee($request->getRequiredBodyParam('employeeId'));
        if (!$employee) {
            return $this->jsonError(Craft::t('booked', 'errors.employeeNotFound'));
        }
        if (!$this->canManageEmployee($employee)) {
            throw new ForbiddenHttpException(Craft::t('booked', 'employeeSchedule.noPermissionManageSchedules'));
        }

        $schedule = $this->findSchedule($rawScheduleId);
        if (!$schedule) {
            return $this->jsonError(Craft::t('booked', 'employeeSchedule.scheduleNotFound'));
        }

        $scheduleAssignment = Booked::getInstance()->getScheduleAssignment();
        $currentScheduleIds = $scheduleAssignment->getScheduleIdsForEmployee($employee->id);
        if (!in_array($schedule->id, $currentScheduleIds)) {
            $currentScheduleIds[] = $schedule->id;
            $scheduleAssignment->setSchedulesForEmployee($employee->id, $currentScheduleIds);
        }

        return $this->jsonSuccess(Craft::t('booked', 'employeeSchedule.assigned'));
    }

    /**
     * The employee for a request ID. An ID that is not one positive integer finds nothing (#210).
     */
    private function findEmployee(mixed $rawId): ?Employee
    {
        $id = $this->normalizeId($rawId);
        return $id ? Employee::find()->siteId('*')->id($id)->status(null)->one() : null;
    }

    /**
     * The schedule for a request ID. An ID that is not one positive integer finds nothing (#210).
     */
    private function findSchedule(mixed $rawId): ?Schedule
    {
        $id = $this->normalizeId($rawId);
        return $id ? Schedule::find()->siteId('*')->id($id)->status(null)->one() : null;
    }

    private function getEmployeeForCurrentUser(): ?Employee
    {
        $user = Craft::$app->user->identity;
        return $user ? Employee::find()->siteId('*')->userId($user->id)->status(null)->one() : null;
    }

    private function canManageAllEmployees(): bool
    {
        return Craft::$app->user->checkPermission('booked-manageEmployees');
    }

    private function canManageEmployee(?Employee $employee): bool
    {
        if (!$employee) {
            return false;
        }
        if ($this->canManageAllEmployees()) {
            return true;
        }
        $user = Craft::$app->user->identity;
        return $user && $employee->userId === $user->id;
    }

    private function getAllEmployeesWithUsers(): array
    {
        $query = Employee::find()->siteId('*');

        // Craft 6: where() is a real native Laravel method now, not a Yii-compat
        // mixin - it misreads ['not', [...]] as an array-of-wheres (treating 0/1
        // as column names, producing `0` = 'not' SQL), the same bug family as
        // findings #10/#12/#16. method_exists(getQuery()) is how this migration
        // tells a Craft 6 ElementQuery apart from a real Yii ActiveQuery.
        if (method_exists($query, 'getQuery')) {
            $query->getQuery()->whereNotNull('booked_employees.userId');
        } else {
            $query->where(['not', ['userId' => null]]);
        }

        return $query->status('enabled')->orderBy('title')->all();
    }
}
