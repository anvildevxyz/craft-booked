<?php

namespace anvildev\booked\controllers\cp;

use anvildev\booked\Booked;
use anvildev\booked\contracts\ReservationInterface;
use anvildev\booked\controllers\traits\HandlesExceptionsTrait;
use anvildev\booked\controllers\traits\JsonResponseTrait;
use anvildev\booked\elements\Employee;
use anvildev\booked\elements\EventDate;
use anvildev\booked\elements\Location;
use anvildev\booked\elements\Reservation;
use anvildev\booked\elements\Service;
use anvildev\booked\exceptions\BookingConflictException;
use anvildev\booked\factories\ReservationFactory;
use anvildev\booked\helpers\CsvHelper;
use anvildev\booked\helpers\ElementBatch;
use anvildev\booked\helpers\FormFieldHelper;
use anvildev\booked\records\PaymentRecord;
use anvildev\booked\records\ReservationRecord;
use anvildev\booked\services\BookingService;
use anvildev\booked\services\PaymentService;
use Craft;
use craft\helpers\App;
use craft\web\Controller;
use craft\web\Response;
use yii\web\NotFoundHttpException;

class BookingsController extends Controller
{
    use JsonResponseTrait;
    use HandlesExceptionsTrait;

    private BookingService $bookingService;

    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }

        in_array($action->id, ['index', 'view', 'edit', 'export'], true)
            ? $this->requirePermission('booked-viewBookings')
            : $this->requirePermission('booked-manageBookings');

        return true;
    }

    public function init(): void
    {
        parent::init();
        $this->bookingService = Booked::getInstance()->booking;
    }

    /**
     * The bookings index is a native Craft element index.
     *
     * Everything the hand-rolled table used to do — status filters, search,
     * sorting, pagination, per-service and per-employee filtering, CSV export —
     * the Reservation element already declares as sources, sort options,
     * condition rules, actions and an exporter.
     *
     * Staff scoping is not applied here on purpose: Craft builds the index
     * query itself, so it is enforced in ReservationQuery::beforePrepare().
     */
    public function actionIndex(): Response
    {
        $user = Craft::$app->getUser()->getIdentity();

        return $this->renderTemplate('booked/bookings/_index', [
            'title' => Craft::t('booked', 'titles.bookings'),
            'canManage' => $user->admin || $user->can('booked-manageBookings'),
            // Arriving from an Event Date's "View reservations" link.
            'eventDateId' => $this->request->getQueryParam('eventDateId'),
        ]);
    }

    public function actionView(int $id): Response
    {
        return $this->actionEdit($id);
    }

    public function actionEdit(?int $id = null): Response
    {
        $user = Craft::$app->getUser()->getIdentity();
        $canManage = $user->admin || $user->can('booked-manageBookings');

        if ($id) {
            $reservation = $this->findScopedReservation($id)
                ?? throw new NotFoundHttpException('Booking not found');
        } else {
            if (!$canManage) {
                throw new \yii\web\ForbiddenHttpException('User is not authorized to perform this action.');
            }
            $reservation = ReservationFactory::create([
                'siteId' => Craft::$app->request->getParam('siteId') ?: Craft::$app->getSites()->getCurrentSite()->id,
            ]);
        }

        return $this->renderEditForm($reservation);
    }

    /**
     * Render the booking form with everything the template needs. Used for the
     * first view and again after a refused save, so both show the same page.
     */
    private function renderEditForm(Reservation $reservation): Response
    {
        $user = Craft::$app->getUser()->getIdentity();
        $id = $reservation->id;
        $settings = Booked::getInstance()->getSettings();

        $order = null;
        if ($id && Booked::getInstance()->isCommerceEnabled()) {
            try {
                $orderId = (new \craft\db\Query())
                    ->select('orderId')
                    ->from('{{%commerce_lineitems}}')
                    ->where(['purchasableId' => $id])
                    ->scalar();
                if ($orderId) {
                    $order = \craft\commerce\elements\Order::find()->id($orderId)->one();
                }
            } catch (\Exception) {
            }
        }

        $canEditSessionNotes = $user->admin;
        if (!$canEditSessionNotes && $reservation->employeeId) {
            $employees = Booked::getInstance()->getPermission()->getEmployeesForCurrentUser();
            $canEditSessionNotes = in_array($reservation->employeeId, array_column($employees, 'id'), true);
        }

        return $this->renderTemplate('booked/bookings/edit', array_merge(
            [
                'reservation' => $reservation,
                'canManage' => $user->admin || $user->can('booked-manageBookings'),
                'canEditSessionNotes' => $canEditSessionNotes,
                'emailEnabled' => true,
                'smsEnabled' => $settings->isSmsConfigured() && ($settings->smsConfirmationEnabled ?? false),
                'currency' => Booked::getInstance()->reports->getCurrency(),
                'order' => $order,
                'payment' => $id ? $this->getPaymentPanel($reservation) : null,
            ],
            $this->getFormOptions()
        ));
    }

    /**
     * Direct-payment panel context for the booking edit screen (null if N/A):
     * amounts, gateway + external-ID link, and the policy-allowed refund.
     *
     * @return array<string, mixed>|null
     */
    private function getPaymentPanel(ReservationInterface $reservation): ?array
    {
        if (!Booked::getInstance()->getSettings()->isDirectPayment()) {
            return null;
        }
        /** @var PaymentRecord|null $record */
        $record = PaymentRecord::find()
            ->where(['reservationId' => $reservation->getId()])
            ->orderBy(['dateCreated' => SORT_DESC])
            ->one();
        if (!$record) {
            return null;
        }

        $currency = $record->currency ?: Booked::getInstance()->reports->getCurrency();
        $captured = (int) $record->amount;
        $refunded = (int) ($record->refundedAmount ?? 0);

        // Policy-allowed remaining refund (minor units): a % of the captured amount,
        // net of prior refunds — mirrors PaymentService::resolveRefundAmount().
        $maxRefundMinor = 0;
        if (in_array($record->status, [PaymentRecord::STATUS_PAID, PaymentRecord::STATUS_PARTIALLY_REFUNDED], true)) {
            $pct = Booked::getInstance()->getRefundPolicy()->calculateRefundPercentage($reservation);
            $maxRefundMinor = max(0, min($captured - $refunded, (int) floor($captured * $pct / 100) - $refunded));
        }

        $user = Craft::$app->getUser()->getIdentity();
        $canRefund = $maxRefundMinor > 0 && $user !== null && ($user->admin || $user->can('booked-manageRefunds'));

        return [
            'status' => $record->status,
            'gateway' => $record->gateway,
            'externalId' => $record->externalId,
            'dashboardUrl' => $this->gatewayDashboardUrl($record),
            'currency' => $currency,
            'amount' => PaymentService::fromMinorUnits($captured, $currency),
            'refunded' => PaymentService::fromMinorUnits($refunded, $currency),
            'maxRefund' => PaymentService::fromMinorUnits($maxRefundMinor, $currency),
            'canRefund' => $canRefund,
        ];
    }

    /** Deep link to the payment in the gateway's dashboard (Stripe only for now). */
    private function gatewayDashboardUrl(PaymentRecord $record): ?string
    {
        if ($record->gateway !== 'stripe' || !$record->externalId) {
            return null;
        }
        $key = (string) App::parseEnv(Booked::getInstance()->getSettings()->stripeSecretKey);
        $segment = str_starts_with($key, 'sk_test_') ? 'test/' : '';
        return "https://dashboard.stripe.com/{$segment}payments/{$record->externalId}";
    }

    /**
     * Issue a direct-payment refund from the edit screen (gated by
     * `booked-manageRefunds`). Optional `amount` (major units); blank = policy max.
     */
    public function actionRefund(): Response
    {
        $this->requirePostRequest();
        $this->requirePermission('booked-manageRefunds');

        $request = Craft::$app->request;
        $reservation = $this->findScopedReservation((int) $request->getRequiredBodyParam('id'))
            ?? throw new NotFoundHttpException(Craft::t('booked', 'errors.bookingNotFound'));

        $amountParam = $request->getBodyParam('amount');
        $amountMinor = null;
        if ($amountParam !== null && $amountParam !== '') {
            // Convert with the payment's OWN currency (what the panel rendered),
            // not the install currency — they can differ for historical payments.
            /** @var PaymentRecord|null $record */
            $record = PaymentRecord::find()
                ->where(['reservationId' => $reservation->getId()])
                ->orderBy(['dateCreated' => SORT_DESC])
                ->one();
            $currency = $record?->currency ?: Booked::getInstance()->reports->getCurrency();
            $amountMinor = PaymentService::toMinorUnits((float) $amountParam, $currency);
        }

        try {
            $result = Booked::getInstance()->getPayments()->refund($reservation, $amountMinor);
            if (!$result->success) {
                Craft::$app->getSession()->setError($result->error ?: Craft::t('booked', 'payment.refundFailed'));
                return $this->redirectToPostedUrl();
            }
            Craft::$app->getSession()->setNotice(Craft::t('booked', 'payment.refundSucceeded'));
        } catch (\RuntimeException $e) {
            // Guard violations carry a translation key as their message.
            Craft::$app->getSession()->setError(Craft::t('booked', $e->getMessage()));
        } catch (\Throwable $e) {
            return $this->handleException($e);
        }

        return $this->redirectToPostedUrl();
    }

    private function findScopedReservation(int $id): ?ReservationInterface
    {
        $query = ReservationFactory::find()->id($id);
        Booked::getInstance()->getPermission()->scopeReservationQuery($query);
        return $query->one();
    }

    /** @var int[]|null */
    private ?array $dayServiceIds = null;

    /** @return int[] The services that book whole days, so a new booking for them is multi-day. */
    private function dayServiceIds(): array
    {
        return $this->dayServiceIds ??= array_map('intval', (new \craft\db\Query())
            ->select(['s.id'])
            ->from(['s' => '{{%booked_services}}'])
            ->innerJoin(['e' => '{{%elements}}'], '[[e.id]] = [[s.id]] AND [[e.dateDeleted]] IS NULL')
            ->where(['s.durationType' => ['days', 'flexible_days']])
            ->column());
    }

    /** The error for a range with more or fewer days than the service allows, or null. */
    private function dayCountError(Service $service, string $start, string $end): ?string
    {
        if ($end < $start) {
            return null; // The element gives this error (validateEndDateAfterStart).
        }
        $days = (int)(new \DateTime($start))->diff(new \DateTime($end))->days + 1;
        if ($service->isFlexibleDayService()) {
            $min = max(1, (int)($service->minDays ?? 1));
            $max = max($min, (int)($service->maxDays ?? $min));
            return $days < $min || $days > $max
                ? Craft::t('booked', 'errors.flexibleDayCount', ['min' => $min, 'max' => $max])
                : null;
        }
        return $service->duration > 0 && $days !== (int)$service->duration
            ? Craft::t('booked', 'errors.fixedDayCount', ['days' => (int)$service->duration])
            : null;
    }

    private function getFormOptions(): array
    {
        $mapOptions = static fn(iterable $items, string $labelFn = 'title') => array_map(
            static fn($item) => ['value' => $item->id, 'label' => is_callable($labelFn) ? $labelFn($item) : $item->$labelFn],
            is_array($items) ? $items : iterator_to_array($items)
        );

        return [
            'statuses' => Reservation::getStatuses(),
            'dayServiceIds' => $this->dayServiceIds(),
            'serviceOptions' => array_merge(
                [['value' => '', 'label' => Craft::t('booked', 'form.selectService')]],
                array_map(
                    static fn($s) => ['value' => $s->id, 'label' => $s->title . match (true) {
                        $s->isFlexibleDayService() => ' (' . Craft::t('booked', 'labels.days') . ')',
                        $s->isDayService() && $s->duration => " ({$s->duration} " . Craft::t('booked', $s->duration == 1 ? 'labels.day' : 'labels.days') . ')',
                        (bool)$s->duration => " ({$s->duration} min)",
                        default => '',
                    }],
                    Service::find()->orderBy('title')->all()
                )
            ),
            'employeeOptions' => array_merge(
                [['value' => '', 'label' => Craft::t('booked', 'form.noEmployee')]],
                $mapOptions(Employee::find()->siteId('*')->orderBy('title')->all())
            ),
            'locationOptions' => array_merge(
                [['value' => '', 'label' => Craft::t('booked', 'form.noLocation')]],
                $mapOptions(Location::find()->siteId('*')->orderBy('title')->all())
            ),
            'eventDateOptions' => array_merge(
                [['value' => '', 'label' => Craft::t('booked', 'form.notEventBooking')]],
                array_map(
                    static fn($e) => ['value' => $e->id, 'label' => "{$e->title} ({$e->eventDate})"],
                    EventDate::find()->siteId('*')->unique()->where('eventDate', '>=', date('Y-m-d'))->orderBy('eventDate')->all()
                )
            ),
            'timezoneOptions' => array_merge(
                [['value' => '', 'label' => Craft::t('booked', 'form.selectTimezone')]],
                array_map(static fn($tz) => ['value' => $tz, 'label' => $tz], \DateTimeZone::listIdentifiers())
            ),
        ];
    }

    public function actionSave(): Response
    {
        $this->requirePostRequest();

        $request = Craft::$app->request;
        $id = $request->getBodyParam('id');

        $reservation = $id
            ? ($this->findScopedReservation((int)$id) ?? throw new NotFoundHttpException('Booking not found'))
            : ReservationFactory::create();

        $oldStatus = $id ? $reservation->status : null;
        $before = $id ? [
            'bookingDate' => $reservation->bookingDate,
            'endDate' => $reservation->endDate,
            'startTime' => $reservation->startTime,
            'endTime' => $reservation->endTime,
            'quantity' => (int)$reservation->quantity,
            'status' => $reservation->status,
            'serviceId' => $reservation->serviceId,
            'employeeId' => $reservation->employeeId,
            'locationId' => $reservation->locationId,
        ] : null;
        // The form shows an end date and no times for a multi-day booking (#177).
        // A new booking is multi-day when its service books whole days (#193).
        $isMultiDay = $id
            ? $reservation->isMultiDay()
            : in_array((int)$request->getBodyParam('serviceId'), $this->dayServiceIds(), true);
        // Set early, so a form that comes back with an error keeps the service
        // and with it the date fields that fit it.
        $reservation->serviceId = ($v = $request->getBodyParam('serviceId')) ? (int)$v : null;

        $reservation->userName = strip_tags(trim($request->getRequiredBodyParam('userName')));
        $reservation->userEmail = strtolower(strip_tags(trim($request->getRequiredBodyParam('userEmail'))));
        $reservation->userPhone = ($phone = $request->getBodyParam('userPhone')) ? strip_tags(trim($phone)) : null;
        $reservation->bookingDate = FormFieldHelper::extractDateValue($request->getRequiredBodyParam('bookingDate'));
        if ($isMultiDay) {
            $endDate = FormFieldHelper::extractDateValue($request->getBodyParam('endDate'));
            $service = $id ? null : Service::find()->siteId('*')->status(null)->id($reservation->serviceId)->one();
            if ($endDate === null && $service && !$service->isFlexibleDayService() && $service->duration > 0 && $reservation->bookingDate !== null) {
                // A service with a fixed number of days gives the end date.
                $endDate = (new \DateTime($reservation->bookingDate))->modify('+' . ($service->duration - 1) . ' days')->format('Y-m-d');
            }
            $message = match (true) {
                $endDate === null || $reservation->bookingDate === null => Craft::t('booked', 'booking.invalidDate'),
                // A new booking takes as many days as its service allows, as in the wizard.
                $service !== null => $this->dayCountError($service, $reservation->bookingDate, $endDate),
                default => null,
            };
            if ($message !== null) {
                // Keep the stored end date, so the form still shows the multi-day fields.
                // A new booking shows them from its service.
                $reservation->addError($endDate === null ? 'endDate' : ($reservation->bookingDate === null ? 'bookingDate' : 'endDate'), $message);
                Craft::$app->getSession()->setError($message);
                return $this->renderEditForm($reservation);
            }
            $reservation->endDate = $endDate;
        } else {
            $reservation->startTime = FormFieldHelper::extractTimeValue($request->getRequiredBodyParam('startTime'));
            $reservation->endTime = FormFieldHelper::extractTimeValue($request->getRequiredBodyParam('endTime'));
        }
        $submittedStatus = $request->getRequiredBodyParam('status');
        $validStatuses = array_keys(ReservationRecord::getStatuses());
        if (!in_array($submittedStatus, $validStatuses, true)) {
            Craft::$app->getSession()->setError(Craft::t('booked', 'errors.invalidStatus'));
            return $this->renderEditForm($reservation);
        }
        $reservation->status = $submittedStatus;
        $reservation->notes = ($notes = $request->getBodyParam('notes')) ? substr(strip_tags(trim($notes)), 0, 5000) : null;
        $reservation->quantity = (int)($request->getBodyParam('quantity') ?? 1);

        // Session notes — only allow setting if user is admin or assigned employee
        $user = Craft::$app->getUser()->getIdentity();
        $canEditSessionNotes = $user->admin;
        if (!$canEditSessionNotes && $reservation->employeeId) {
            $employees = Booked::getInstance()->getPermission()->getEmployeesForCurrentUser();
            $canEditSessionNotes = in_array($reservation->employeeId, array_column($employees, 'id'), true);
        }
        if ($canEditSessionNotes) {
            $sessionNotes = $request->getBodyParam('sessionNotes');
            $reservation->sessionNotes = $sessionNotes ? substr(strip_tags(trim($sessionNotes)), 0, 10000) : null;
        }

        $reservation->employeeId = ($v = $request->getBodyParam('employeeId')) ? (int)$v : null;
        $reservation->locationId = ($v = $request->getBodyParam('locationId')) ? (int)$v : null;
        $reservation->eventDateId = ($v = $request->getBodyParam('eventDateId')) ? (int)$v : null;
        $reservation->userTimezone = $request->getBodyParam('userTimezone') ?: null;

        if (method_exists($reservation, 'setFieldValuesFromRequest')) {
            $reservation->setFieldValuesFromRequest('fields');
        }

        $canSkipCheck = Craft::$app->getUser()->getIsAdmin() && (bool)$request->getBodyParam('skipAvailabilityCheck');

        // Mutex lock to prevent TOCTOU race between conflict check and save
        $mutex = Craft::$app->getMutex();
        // A multi-day range can overlap another one that starts on another day,
        // so it locks the whole service rather than its start day.
        $lockKey = $isMultiDay
            ? 'booked-cp-save-range-' . ($reservation->serviceId ?? 'none')
            : 'booked-cp-save-' . $reservation->bookingDate . '-' . ($reservation->employeeId ?? 'any');
        if (!$mutex->acquire($lockKey, 10)) {
            Craft::$app->getSession()->setError(Craft::t('booked', 'errors.slotAlreadyBooked'));
            return $this->renderEditForm($reservation);
        }

        try {
            // Every status that holds its time is checked, not only confirmed (#194).
            if (!$canSkipCheck && in_array($reservation->status, ReservationRecord::HOLDING_STATUSES, true)) {
                $conflictResponse = $this->checkForBookingConflicts($reservation, $id, $before);
                if ($conflictResponse !== null) {
                    return $conflictResponse;
                }
            }

            $reservation->skipResourceCheck = $canSkipCheck;
            try {
                $saved = $reservation->save();
                $error = Craft::t('booked', 'messages.bookingNotSaved');
            } catch (BookingConflictException $e) {
                $saved = false;
                $error = $e->getMessage();
            }

            if (!$saved) {
                Craft::$app->getSession()->setError($error);
                return $this->renderEditForm($reservation);
            }
        } finally {
            $mutex->release($lockKey);
        }

        if ($oldStatus !== null && $oldStatus !== $reservation->status) {
            Booked::getInstance()->getAudit()->logStatusChange($reservation->id, $oldStatus, $reservation->status);
        }

        Craft::$app->getSession()->setNotice(Craft::t('booked', 'messages.bookingSaved'));
        return $this->redirect('booked/bookings');
    }

    /**
     * @param array<string, mixed>|null $before The stored values of an edited booking
     */
    private function checkForBookingConflicts($reservation, ?int $id, ?array $before = null): ?\yii\web\Response
    {
        if ($reservation->endDate
            ? $this->rangeHasRoomFor($reservation, $id, $before)
            : $this->slotHasRoomFor($reservation, $id, $before)
        ) {
            return null;
        }

        Craft::$app->getSession()->setError($reservation->endDate
            ? Craft::t('booked', 'errors.daysUnavailable')
            : Craft::t('booked', 'errors.slotAlreadyBooked', [
                'date' => $reservation->bookingDate,
                'time' => $reservation->startTime,
            ]));

        return $this->renderEditForm($reservation);
    }

    /**
     * Whether the days of a multi-day booking still have room for it, besides
     * its own place, with the same day check as the booking wizard (schedule,
     * blackouts, capacity and buffer days). A booking that already held these
     * days, for the same service, employee and location and with no more
     * people, is always fine. A range in the wrong order is left to the
     * element's validation.
     *
     * @param array<string, mixed>|null $before The stored values of an edited booking
     */
    private function rangeHasRoomFor($reservation, ?int $id, ?array $before): bool
    {
        if (!$reservation->serviceId || $reservation->endDate < $reservation->bookingDate) {
            return true;
        }
        if ($this->keepsWhatItHeld($reservation, $before)) {
            return true;
        }

        $service = Service::find()->siteId('*')->status(null)->id($reservation->serviceId)->one();
        if (!$service) {
            return true;
        }
        $plugin = Booked::getInstance();

        return $plugin->getMultiDayAvailability()->isStartDateAvailable(
            $reservation->bookingDate,
            $reservation->endDate,
            $reservation->serviceId,
            $reservation->employeeId,
            $reservation->locationId,
            (int)$reservation->quantity,
            (int)$service->bufferBefore,
            (int)$service->bufferAfter,
            $plugin->getBlackoutDate(),
            $plugin->scheduleResolver,
            $id,
        );
    }

    /**
     * The booking already held these days or this time, for the same service,
     * employee and location, and takes no more seats now. Then a save without
     * such a change needs no check. A cancelled booking that comes back is
     * checked again, as its time may be taken since.
     *
     * @param array<string, mixed>|null $before The stored values of an edited booking
     */
    private function keepsWhatItHeld($reservation, ?array $before): bool
    {
        $time = static fn(?string $t): string => $t ? substr($t, 0, 5) : '';

        return $before !== null
            && in_array($before['status'], ReservationRecord::HOLDING_STATUSES, true)
            && $before['bookingDate'] === $reservation->bookingDate
            && $before['endDate'] === $reservation->endDate
            && $time($before['startTime']) === $time($reservation->startTime)
            && $time($before['endTime']) === $time($reservation->endTime)
            && $before['quantity'] >= (int)$reservation->quantity
            && $before['serviceId'] === $reservation->serviceId
            && $before['employeeId'] === $reservation->employeeId
            && $before['locationId'] === $reservation->locationId;
    }

    /**
     * Whether the slot still has room for this booking.
     *
     * Split out from the response above so the rule can be exercised without a
     * session, and so the Control Panel measures a booking against the same
     * per-day capacity the booking wizard does.
     *
     * @param array<string, mixed>|null $before The stored values of an edited booking
     */
    private function slotHasRoomFor($reservation, ?int $id, ?array $before = null): bool
    {
        $normTime = static fn(?string $t): string => $t ? substr($t, 0, 5) : '';

        if ($this->keepsWhatItHeld($reservation, $before)) {
            return true;
        }

        // Every booking that holds its time takes seats (#194).
        $conflictQuery = ReservationFactory::find()->bookingDate($reservation->bookingDate)->status(ReservationRecord::HOLDING_STATUSES);
        if ($reservation->employeeId) {
            $conflictQuery->employeeId($reservation->employeeId);
        } elseif ($reservation->serviceId) {
            // Without staff, the seats belong to the service, as in the wizard.
            $conflictQuery->serviceId($reservation->serviceId);
        }
        if ($id) {
            $conflictQuery->andWhere(['!=', 'id', $id]);
        }

        // A slot holds as many bookings as its schedule grants, so an overlap is
        // only a conflict once the seats are gone. Counting overlaps instead
        // refused the second booking of a group slot here while the booking
        // wizard was still selling the third — the Control Panel contradicting
        // the front end on the same rule.
        //
        // An unresolvable capacity falls back to one seat, keeping the stricter
        // answer rather than waving the booking through.
        $seats = max(1, Booked::getInstance()->getCapacity()->getCapacityForSlot(
            $reservation->bookingDate,
            $normTime($reservation->startTime),
            $reservation->employeeId ?: null,
            $reservation->serviceId ?: null,
        ) ?? 1);

        $rStart = $normTime($reservation->startTime);
        $rEnd = $normTime($reservation->endTime);
        $seatsTaken = 0;

        foreach ($conflictQuery->all() as $conflict) {
            $cStart = $normTime($conflict->getStartTime());
            $cEnd = $normTime($conflict->getEndTime());
            if ($rStart < $cEnd && $rEnd > $cStart) {
                $seatsTaken += max(1, (int)($conflict->quantity ?? 1));
            }
        }

        return $seatsTaken + max(1, (int)($reservation->quantity ?? 1)) <= $seats;
    }

    public function actionDelete(): Response
    {
        $this->requirePostRequest();

        $reservation = $this->findScopedReservation((int) Craft::$app->request->getRequiredBodyParam('id'))
            ?? throw new NotFoundHttpException(Craft::t('booked', 'errors.bookingNotFound'));

        $reservation->delete()
            ? Craft::$app->getSession()->setNotice(Craft::t('booked', 'messages.bookingDeleted'))
            : Craft::$app->getSession()->setError(Craft::t('booked', 'messages.bookingNotDeleted'));

        return $this->redirect('booked/bookings');
    }

    public function actionBulkDelete(): Response
    {
        $this->requirePostRequest();

        $ids = Craft::$app->request->getRequiredBodyParam('ids');
        if (!is_array($ids) || empty($ids)) {
            Craft::$app->getSession()->setError(Craft::t('booked', 'errors.noBookingsSelected'));
            return $this->redirect('booked/bookings');
        }

        $deleted = $failed = 0;
        foreach ($ids as $id) {
            $reservation = $this->findScopedReservation((int) $id);
            ($reservation && $reservation->delete()) ? $deleted++ : $failed++;
        }

        if ($deleted > 0) {
            Craft::$app->getSession()->setNotice(Craft::t('booked', 'messages.bookingsDeleted', ['count' => $deleted]));
        }
        if ($failed > 0) {
            Craft::$app->getSession()->setError(Craft::t('booked', 'messages.bookingsNotDeleted', ['count' => $failed]));
        }

        return $this->redirect('booked/bookings');
    }

    public function actionUpdateStatus(): Response
    {
        $this->requirePostRequest();

        $request = Craft::$app->request;
        $reservation = $this->findScopedReservation((int) $request->getRequiredBodyParam('id'))
            ?? throw new NotFoundHttpException(Craft::t('booked', 'errors.bookingNotFound'));

        try {
            $submittedStatus = $request->getRequiredBodyParam('status');
            $validStatuses = array_keys(ReservationRecord::getStatuses());
            if (!in_array($submittedStatus, $validStatuses, true)) {
                if ($request->getAcceptsJson()) {
                    return $this->jsonError(Craft::t('booked', 'errors.invalidStatus'));
                }
                Craft::$app->getSession()->setError(Craft::t('booked', 'errors.invalidStatus'));
                return $this->redirectToPostedUrl();
            }

            $this->bookingService->updateReservation(
                $reservation->getId(),
                ['status' => $submittedStatus]
            );

            if ($request->getAcceptsJson()) {
                return $this->jsonSuccess(Craft::t('booked', 'messages.statusUpdated'));
            }
            Craft::$app->getSession()->setNotice(Craft::t('booked', 'messages.statusUpdated'));
        } catch (\Throwable $e) {
            return $this->handleException($e);
        }

        return $this->redirectToPostedUrl();
    }

    public function actionResendConfirmation(): Response
    {
        $this->requirePostRequest();

        $reservation = $this->findScopedReservation((int) Craft::$app->request->getRequiredBodyParam('id'))
            ?? throw new NotFoundHttpException(Craft::t('booked', 'errors.bookingNotFound'));

        // Reset the idempotency flag so the CAS guard in SendBookingEmailJob allows re-sending
        Craft::$app->db->createCommand()->update(
            '{{%booked_reservations}}',
            ['notificationSent' => false],
            ['id' => $reservation->getId()],
        )->execute();

        Booked::getInstance()->getBookingNotification()->queueBookingEmail($reservation->getId(), 'confirmation');
        Craft::$app->getSession()->setNotice(Craft::t('booked', 'messages.emailSent'));

        return $this->redirectToPostedUrl();
    }

    public function actionResendSms(): Response
    {
        $this->requirePostRequest();

        $reservation = $this->findScopedReservation((int)Craft::$app->request->getRequiredBodyParam('id'))
            ?? throw new NotFoundHttpException(Craft::t('booked', 'errors.bookingNotFound'));

        if (!Booked::getInstance()->getSettings()->isSmsConfigured()) {
            Craft::$app->getSession()->setError(Craft::t('booked', 'messages.smsNotConfigured'));
            return $this->redirectToPostedUrl();
        }

        Booked::getInstance()->getTwilioSms()->sendConfirmation($reservation)
            ? Craft::$app->getSession()->setNotice(Craft::t('booked', 'messages.smsConfirmationSent'))
            : Craft::$app->getSession()->setError(Craft::t('booked', 'messages.smsConfirmationFailed'));

        return $this->redirectToPostedUrl();
    }

    public function actionExport(): Response
    {
        $request = Craft::$app->request;
        $keys = ['status', 'serviceId', 'employeeId', 'locationId', 'dateFrom', 'dateTo', 'userEmail'];
        $criteria = [];
        foreach ($keys as $k) {
            $criteria[$k] = $request->getParam($k);
        }

        $query = ReservationFactory::find();
        Booked::getInstance()->getPermission()->scopeReservationQuery($query);

        if (!empty($criteria['status'])) {
            $query->status($criteria['status']);
        }
        if (!empty($criteria['serviceId'])) {
            $query->serviceId((int) $criteria['serviceId']);
        }
        if (!empty($criteria['employeeId'])) {
            $query->employeeId((int) $criteria['employeeId']);
        }
        if (!empty($criteria['locationId'])) {
            $query->locationId((int) $criteria['locationId']);
        }
        if (!empty($criteria['dateFrom'])) {
            $query->andWhere(['>=', 'booked_reservations.bookingDate', $criteria['dateFrom']]);
        }
        if (!empty($criteria['dateTo'])) {
            $query->andWhere(['<=', 'booked_reservations.bookingDate', $criteria['dateTo']]);
        }
        if (!empty($criteria['userEmail'])) {
            $query->userEmail($criteria['userEmail']);
        }

        $query->orderBy(['bookingDate' => SORT_DESC, 'startTime' => SORT_DESC]);

        // Direct-payment provenance columns are added only when the install is in
        // direct mode; free/unpaid rows within it just leave those cells blank.
        $directMode = Booked::getInstance()->getSettings()->isDirectPayment();
        $currency = $directMode ? Booked::getInstance()->reports->getCurrency() : 'USD';

        $header = ['ID', 'Name', 'Email', 'Phone', 'Service', 'Employee', 'Location', 'Event', 'Date', 'Start Time', 'End Time', 'Quantity', 'Status', 'Notes', 'Created'];
        if ($directMode) {
            array_push($header, 'Payment Status', 'Gateway', 'External ID', 'Refunded');
        }

        $handle = fopen('php://temp', 'r+');
        fwrite($handle, "\xEF\xBB\xBF");
        fputcsv($handle, $header);

        foreach (ElementBatch::each($query, 100) as $r) {
            $service = $r->serviceId ? Service::find()->id($r->serviceId)->one() : null;
            $employee = $r->employeeId ? Employee::find()->siteId('*')->id($r->employeeId)->one() : null;
            $location = $r->locationId ? Location::find()->siteId('*')->id($r->locationId)->one() : null;
            $eventDate = $r->eventDateId ? EventDate::find()->id($r->eventDateId)->one() : null;

            $row = [
                (string)$r->id,
                CsvHelper::sanitizeValue($r->userName ?? ''),
                CsvHelper::sanitizeValue($r->userEmail ?? ''),
                CsvHelper::sanitizeValue($r->userPhone ?? ''),
                CsvHelper::sanitizeValue($service->title ?? ''),
                CsvHelper::sanitizeValue($employee->title ?? ''),
                CsvHelper::sanitizeValue($location->title ?? ''),
                CsvHelper::sanitizeValue($eventDate->title ?? ''),
                (string)($r->bookingDate ?? ''),
                (string)($r->startTime ?? ''),
                (string)($r->endTime ?? ''),
                (string)($r->quantity ?? 1),
                (string)$r->getStatusLabel(),
                CsvHelper::sanitizeValue($r->notes ?? ''),
                $r->dateCreated ? $r->dateCreated->format('Y-m-d H:i:s') : '',
            ];

            if ($directMode) {
                /** @var PaymentRecord|null $payment */
                $payment = PaymentRecord::find()
                    ->where(['reservationId' => $r->id])
                    ->orderBy(['dateCreated' => SORT_DESC])
                    ->one();
                if ($payment) {
                    $row[] = (string)$payment->status;
                    $row[] = (string)$payment->gateway;
                    $row[] = CsvHelper::sanitizeValue((string)$payment->externalId);
                    $row[] = number_format(PaymentService::fromMinorUnits((int)($payment->refundedAmount ?? 0), $currency), 2, '.', '');
                } else {
                    array_push($row, '', '', '', '');
                }
            }

            fputcsv($handle, $row);
        }

        rewind($handle);
        $content = stream_get_contents($handle);
        fclose($handle);

        return $this->response->sendContentAsFile($content, 'bookings-' . date('Y-m-d') . '.csv', [
            'mimeType' => 'text/csv',
        ]);
    }
}
