<?php

namespace anvildev\booked\controllers\cp;

use anvildev\booked\Booked;
use anvildev\booked\elements\BookableResource;
use anvildev\booked\elements\Location;
use Craft;
use craft\web\Controller;
use craft\web\Response;
use yii\web\NotFoundHttpException;

/**
 * CP management of resources: rooms, stations and equipment (#147).
 */
class ResourcesController extends Controller
{
    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }
        $this->requirePermission('booked-manageResources');
        return true;
    }

    public function actionIndex(): Response
    {
        return $this->renderTemplate('booked/resources/_index', [
            'title' => Craft::t('booked', 'titles.resources'),
        ]);
    }

    public function actionEdit(?int $id = null, ?BookableResource $resource = null): Response
    {
        if ($resource === null) {
            if ($id) {
                $resource = BookableResource::find()->siteId('*')->id($id)->status(null)->one()
                    ?? throw new NotFoundHttpException(Craft::t('booked', 'errors.resourceNotFound'));
            } else {
                $resource = new BookableResource();
                $resource->siteId = Craft::$app->getSites()->getCurrentSite()->id;
            }
        }

        $locationOptions = [['label' => Craft::t('booked', 'resource.anyLocation'), 'value' => '']];
        foreach (Location::find()->siteId('*')->status(null)->orderBy('title')->all() as $location) {
            $locationOptions[] = ['label' => (string)$location->title, 'value' => $location->id];
        }

        return $this->renderTemplate('booked/resources/edit', [
            'resource' => $resource,
            'locationOptions' => $locationOptions,
        ]);
    }

    public function actionSave(): ?\yii\web\Response
    {
        $this->requirePostRequest();

        $request = Craft::$app->getRequest();
        $id = $request->getBodyParam('elementId');

        $resource = $id
            ? (BookableResource::find()->siteId('*')->id($id)->status(null)->one()
                ?? throw new NotFoundHttpException(Craft::t('booked', 'errors.resourceNotFound')))
            : new BookableResource();

        $resource->title = $request->getBodyParam('title');
        $resource->enabled = (bool)$request->getBodyParam('enabled', true);
        $quantity = $request->getBodyParam('quantity');
        // Keep a non-numeric entry visible to validation instead of casting it to 0.
        $resource->quantity = is_numeric($quantity) ? (int)$quantity : 0;
        $locationId = $request->getBodyParam('locationId');
        $resource->locationId = $locationId !== null && $locationId !== '' ? (int)$locationId : null;

        if (!Craft::$app->getElements()->saveElement($resource)) {
            Craft::$app->getSession()->setError(Craft::t('booked', 'messages.resourceNotSaved'));
            Craft::$app->getUrlManager()->setRouteParams(['resource' => $resource]);
            return null;
        }

        $schedules = $request->getBodyParam('schedules');
        if ($schedules !== null) { // Absent: keep the stored opening hours
            Booked::getInstance()->getResources()->setSchedulesForResource(
                (int)$resource->id,
                is_array($schedules) ? array_map('intval', array_filter($schedules)) : [],
            );
        }

        Craft::$app->getSession()->setNotice(Craft::t('booked', 'messages.resourceSaved'));
        return $this->redirectToPostedUrl($resource, 'booked/resources');
    }
}
