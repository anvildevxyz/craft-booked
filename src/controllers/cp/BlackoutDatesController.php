<?php

namespace anvildev\booked\controllers\cp;

use anvildev\booked\elements\BlackoutDate;
use Craft;
use craft\helpers\DateTimeHelper;
use craft\web\Controller;
use craft\web\Response;
use yii\web\BadRequestHttpException;
use yii\web\NotFoundHttpException;

class BlackoutDatesController extends Controller
{
    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }
        $this->requirePermission('booked-manageBlackoutDates');
        return true;
    }

    public function actionIndex(): Response
    {
        return $this->renderTemplate('booked/blackout-dates/_index', [
            'title' => Craft::t('booked', 'titles.blackoutDates'),
        ]);
    }

    public function actionNew(): Response
    {
        return $this->renderTemplate('booked/blackout-dates/edit', [
            'blackoutDate' => null,
            'title' => Craft::t('booked', 'titles.newBlackoutDate'),
        ]);
    }

    public function actionEdit(int $id): Response
    {
        $blackoutDate = BlackoutDate::find()->siteId('*')->status(null)->id($id)->one()
            ?? throw new NotFoundHttpException(Craft::t('booked', 'errors.blackoutDateNotFound'));

        return $this->renderTemplate('booked/blackout-dates/edit', [
            'blackoutDate' => $blackoutDate,
            'title' => Craft::t('booked', 'titles.editBlackoutDate'),
        ]);
    }

    public function actionSave(): \yii\web\Response
    {
        $this->requirePostRequest();

        $request = Craft::$app->request;
        $id = $request->getBodyParam('id') ?: $request->getBodyParam('elementId');

        $blackoutDate = $id
            ? (BlackoutDate::find()->siteId('*')->status(null)->id($id)->one() ?? throw new NotFoundHttpException(Craft::t('booked', 'errors.blackoutDateNotFound')))
            : new BlackoutDate();

        $blackoutDate->title = $request->getRequiredBodyParam('title');

        $startDateTime = DateTimeHelper::toDateTime($request->getRequiredBodyParam('startDate'));
        $blackoutDate->startDate = $startDateTime ? $startDateTime->format('Y-m-d') : '';

        $endDateTime = DateTimeHelper::toDateTime($request->getRequiredBodyParam('endDate'));
        $blackoutDate->endDate = $endDateTime ? $endDateTime->format('Y-m-d') : '';

        // The form cannot show a scope element that no longer loads (a trashed
        // location or employee). Keep those ids, or the save would drop them, and
        // an empty scope means "everything" (#173).
        $unshown = $id ? [
            'locationIds' => array_diff($blackoutDate->getLocationIds(), array_map(fn($e) => (int)$e->id, $blackoutDate->getLocations())),
            'employeeIds' => array_diff($blackoutDate->getEmployeeIds(), array_map(fn($e) => (int)$e->id, $blackoutDate->getEmployees())),
        ] : [];

        // Absent: keep the stored scope. A select that the user cleared posts ''.
        foreach (['locationIds', 'employeeIds', 'resourceIds'] as $param) {
            $ids = $request->getBodyParam($param);
            if ($ids === '') {
                $ids = [];
            } elseif ($ids !== null && !is_array($ids)) {
                throw new BadRequestHttpException("Invalid {$param}");
            }
            if ($ids !== null) {
                $blackoutDate->$param = array_values(array_unique(array_merge(array_map('intval', $ids), $unshown[$param] ?? [])));
            }
        }

        $blackoutDate->isActive = (bool) $request->getBodyParam('isActive', true);

        if (!Craft::$app->elements->saveElement($blackoutDate)) {
            Craft::$app->getSession()->setError(Craft::t('booked', 'messages.blackoutDateNotSaved'));
            return $this->renderTemplate('booked/blackout-dates/edit', [
                'blackoutDate' => $blackoutDate,
                'title' => Craft::t('booked', $id ? 'titles.editBlackoutDate' : 'titles.newBlackoutDate'),
            ]);
        }

        Craft::$app->getSession()->setNotice(Craft::t('booked', 'messages.blackoutDateSaved'));
        return $this->redirect('booked/blackout-dates');
    }

    public function actionDelete(): Response
    {
        $this->requirePostRequest();

        $blackoutDate = BlackoutDate::find()->siteId('*')->status(null)->id(Craft::$app->request->getRequiredBodyParam('id'))->one()
            ?? throw new NotFoundHttpException(Craft::t('booked', 'errors.blackoutDateNotFound'));

        if (Craft::$app->elements->deleteElement($blackoutDate)) {
            Craft::$app->getSession()->setNotice(Craft::t('booked', 'messages.blackoutDateDeleted'));
        } else {
            Craft::$app->getSession()->setError(Craft::t('booked', 'messages.blackoutDateNotDeleted'));
        }

        return $this->redirectToPostedUrl();
    }
}
