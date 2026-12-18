<?php

namespace anvildev\booked\controllers;

use anvildev\booked\Booked;
use anvildev\booked\controllers\traits\BookingHelpersTrait;
use anvildev\booked\controllers\traits\HandlesExceptionsTrait;
use anvildev\booked\controllers\traits\JsonResponseTrait;
use anvildev\booked\elements\EventDate;
use anvildev\booked\elements\Service;
use anvildev\booked\factories\ReservationFactory;
use anvildev\booked\helpers\DateHelper;
use anvildev\booked\helpers\SiteHelper;
use anvildev\booked\services\MultiDayAvailabilityService;
use Craft;
use craft\web\Controller;
use craft\web\Response;
use yii\web\BadRequestHttpException;

/**
 * Frontend availability/slot endpoints: time slots, calendar data, event dates, soft locks.
 */
class SlotController extends Controller
{
    /** The availability calendar shows at most this many days after its start date. */
    private const MAX_CALENDAR_DAYS = 90;

    use JsonResponseTrait;
    use HandlesExceptionsTrait;
    use BookingHelpersTrait;

    protected array|bool|int $allowAnonymous = [
        'get-available-slots',
        'get-available-dates',
        'get-availability-calendar',
        'get-event-dates',
        'get-valid-end-dates',
        'get-range-capacity',
        'create-lock',
        'create-multi-day-lock',
        'create-event-lock',
        'extend-lock',
        'release-lock',
    ];

    public $enableCsrfValidation = true;

    private \anvildev\booked\services\AvailabilityService $availabilityService;

    public function init(): void
    {
        parent::init();
        $this->availabilityService = Booked::getInstance()->availability;
        $this->closeSession();
    }

    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }
        return true;
    }

    public function actionGetAvailableSlots(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();

        if (!$this->checkRateLimit('booked_slots_throttle', 120)) {
            return $this->jsonError(Craft::t('booked', 'booking.rateLimitIP'), statusCode: 429);
        }

        $date = Craft::$app->request->getRequiredBodyParam('date');
        if (!$this->validateDate($date)) {
            throw new BadRequestHttpException(Craft::t('booked', 'booking.invalidDate'));
        }

        $excludeReservationId = null;
        $manageToken = Craft::$app->request->getBodyParam('manageToken');
        if ($manageToken) {
            $manageContext = $this->resolveManageTokenContext((string) $manageToken);
            if ($manageContext === null) {
                return $this->jsonError(Craft::t('booked', 'errors.bookingNotFound'));
            }
            ['serviceId' => $serviceId, 'employeeId' => $employeeId, 'locationId' => $locationId,
                'quantity' => $quantity, 'extrasDuration' => $extrasDuration,
                'excludeReservationId' => $excludeReservationId] = $manageContext;
        } else {
            $quantity = $this->normalizeQuantity((int)(Craft::$app->request->getBodyParam('quantity') ?? 1));
            $employeeId = $this->normalizeId(Craft::$app->request->getBodyParam('employeeId'));
            $locationId = $this->normalizeId(Craft::$app->request->getBodyParam('locationId'));
            $serviceId = $this->normalizeId(Craft::$app->request->getBodyParam('serviceId'));
            $extrasDuration = max(0, (int)(Craft::$app->request->getBodyParam('extrasDuration') ?? 0));
        }

        return $this->jsonSuccess('', [
            'slots' => $this->availabilityService->getAvailableSlots(
                $date, $employeeId, $locationId, $serviceId, $quantity, null, null, $extrasDuration,
                excludeReservationId: $excludeReservationId,
            ),
            'waitlistAvailable' => $this->isWaitlistAvailable($serviceId, $date, $employeeId),
        ]);
    }

    /**
     * Get available start dates for day-based (multi-day) services.
     */
    public function actionGetAvailableDates(): Response
    {
        $this->requireAcceptsJson();

        if (!$this->checkRateLimit('booked_dates_throttle', 120)) {
            return $this->jsonError(Craft::t('booked', 'booking.rateLimitIP'), statusCode: 429);
        }

        $request = Craft::$app->request;
        $serviceId = $this->normalizeId($request->getParam('serviceId'));
        if (!$serviceId) {
            throw new BadRequestHttpException(Craft::t('booked', 'errors.serviceRequired'));
        }

        $month = $request->getParam('month'); // YYYY-MM
        if (!$month || !preg_match('/^\d{4}-\d{2}$/', $month)) {
            throw new BadRequestHttpException(Craft::t('booked', 'booking.invalidDate'));
        }

        $rangeStart = $month . '-01';
        $rangeEnd = (new \DateTime($rangeStart))->modify('last day of this month')->format('Y-m-d');

        $today = DateHelper::today();
        if ($rangeStart < $today) {
            $rangeStart = $today;
        }

        $employeeId = $this->normalizeId($request->getParam('employeeId'));
        $locationId = $this->normalizeId($request->getParam('locationId'));
        $quantity = $this->normalizeQuantity((int)($request->getParam('quantity') ?? 1));
        $extrasDuration = max(0, (int)($request->getParam('extrasDuration') ?? 0));

        $availableDates = Booked::getInstance()->getMultiDayAvailability()->getAvailableStartDates(
            $rangeStart,
            $rangeEnd,
            $serviceId,
            $employeeId,
            $locationId,
            $quantity,
            $extrasDuration,
        );

        return $this->jsonSuccess('', [
            'availableDates' => $availableDates,
            'month' => $month,
        ]);
    }

    public function actionGetRangeCapacity(): Response
    {
        $this->requireAcceptsJson();

        if (!$this->checkRateLimit('booked_dates_throttle', 120)) {
            return $this->jsonError(Craft::t('booked', 'booking.rateLimitIP'), statusCode: 429);
        }

        $request = Craft::$app->request;
        $serviceId = $this->normalizeId($request->getParam('serviceId'));
        if (!$serviceId) {
            throw new BadRequestHttpException(Craft::t('booked', 'errors.serviceRequired'));
        }

        $startDate = $request->getParam('startDate');
        $endDate = $request->getParam('endDate');
        if (!$startDate || !$this->validateDate($startDate) || !$endDate || !$this->validateDate($endDate)) {
            throw new BadRequestHttpException(Craft::t('booked', 'booking.invalidDate'));
        }

        $employeeId = $this->normalizeId($request->getParam('employeeId'));
        $locationId = $this->normalizeId($request->getParam('locationId'));

        $remaining = Booked::getInstance()->getMultiDayAvailability()->getRemainingCapacityForRange(
            $startDate,
            $endDate,
            $serviceId,
            $employeeId,
            $locationId,
        );

        return $this->jsonSuccess('', [
            'remainingCapacity' => $remaining,
            'startDate' => $startDate,
            'endDate' => $endDate,
        ]);
    }

    public function actionGetValidEndDates(): Response
    {
        $this->requireAcceptsJson();

        if (!$this->checkRateLimit('booked_dates_throttle', 120)) {
            return $this->jsonError(Craft::t('booked', 'booking.rateLimitIP'), statusCode: 429);
        }

        $request = Craft::$app->request;
        $serviceId = $this->normalizeId($request->getParam('serviceId'));
        if (!$serviceId) {
            throw new BadRequestHttpException(Craft::t('booked', 'errors.serviceRequired'));
        }

        $startDate = $request->getParam('startDate');
        if (!$startDate || !$this->validateDate($startDate)) {
            throw new BadRequestHttpException(Craft::t('booked', 'booking.invalidDate'));
        }

        $service = \anvildev\booked\elements\Service::find()->id($serviceId)->siteId('*')->one();
        if (!$service || !$service->isFlexibleDayService()) {
            throw new BadRequestHttpException('Service is not a flexible day service');
        }

        $minDays = $service->minDays ?? 1;
        $maxDays = $service->maxDays ?? 7;
        $employeeId = $this->normalizeId($request->getParam('employeeId'));
        $locationId = $this->normalizeId($request->getParam('locationId'));
        $quantity = $this->normalizeQuantity((int)($request->getParam('quantity') ?? 1));

        $multiDay = Booked::getInstance()->getMultiDayAvailability();
        $blackoutService = Booked::getInstance()->getBlackoutDate();
        $scheduleResolver = Booked::getInstance()->scheduleResolver;
        $bufferBefore = $service->bufferBefore ?? 0;
        $bufferAfter = $service->bufferAfter ?? 0;

        $validEndDates = [];
        for ($days = $minDays; $days <= $maxDays; $days++) {
            $candidateEnd = MultiDayAvailabilityService::calculateEndDate($startDate, $days);
            if ($multiDay->isStartDateAvailable(
                $startDate, $candidateEnd, $serviceId, $employeeId, $locationId,
                $quantity, $bufferBefore, $bufferAfter, $blackoutService, $scheduleResolver,
            )) {
                $validEndDates[] = $candidateEnd;
            } else {
                break;
            }
        }

        return $this->jsonSuccess('', [
            'validEndDates' => $validEndDates,
            'startDate' => $startDate,
            'minDays' => $minDays,
            'maxDays' => $maxDays,
        ]);
    }

    public function actionGetEventDates(): Response
    {
        $this->requireAcceptsJson();

        if (!$this->checkRateLimit('booked_event_dates_throttle', 120)) {
            return $this->jsonError(Craft::t('booked', 'booking.rateLimitIP'), statusCode: 429);
        }

        $request = Craft::$app->request;
        $dateFrom = $request->getParam('dateFrom');
        $dateTo = $request->getParam('dateTo');

        $datePattern = '/^\d{4}-\d{2}-\d{2}$/';
        if ($dateFrom && !preg_match($datePattern, $dateFrom)) {
            return $this->jsonError(Craft::t('booked', 'booking.invalidDate'));
        }
        if ($dateTo && !preg_match($datePattern, $dateTo)) {
            return $this->jsonError(Craft::t('booked', 'booking.invalidDate'));
        }

        $site = SiteHelper::getSiteForRequest($request);
        $siteId = $site->id;

        $eventDateService = Booked::getInstance()->eventDate;
        $globalWaitlistEnabled = Booked::getInstance()->getSettings()->enableWaitlist;

        if ($dateFrom || $dateTo) {
            // This is the public booking wizard, so a range query must never surface
            // a past date — nobody can book one (EventDate::isAvailable() rejects it
            // at submit time regardless), and the booking flow's merged calendar
            // queries whole months, which may start before today.
            $dateFrom = max($dateFrom ?? DateHelper::today(), DateHelper::today());
            $events = $eventDateService->getEventDates($dateFrom, $dateTo, $siteId);
        } else {
            // Include fully booked events when waitlist is available so users can join
            $allFuture = $eventDateService->getEventDates(DateHelper::today(), null, $siteId);
            $events = array_values(array_filter($allFuture, function(EventDate $event) use ($globalWaitlistEnabled) {
                if ($event->isAvailable()) {
                    return true;
                }
                // Show fully booked events if waitlist is enabled for them
                $waitlistEnabled = $event->enableWaitlist ?? $globalWaitlistEnabled;
                return $waitlistEnabled && $event->isFullyBooked() && !$event->isSoftDeleted();
            }));
        }

        return $this->jsonSuccess('', [
            'hasEvents' => !empty($events),
            'eventDates' => array_map(function(EventDate $event) use ($globalWaitlistEnabled) {
                $waitlistEnabled = $event->enableWaitlist ?? $globalWaitlistEnabled;
                return [
                    'id' => $event->id,
                    'title' => $event->title,
                    'description' => $event->description,
                    'date' => $event->eventDate,
                    'startTime' => $event->startTime,
                    'endTime' => $event->endTime,
                    'capacity' => $event->capacity,
                    'remainingCapacity' => $event->getRemainingCapacity(),
                    'isFullyBooked' => $event->isFullyBooked(),
                    'waitlistEnabled' => $waitlistEnabled && $event->isFullyBooked(),
                    'locationId' => $event->locationId,
                    'price' => $event->price,
                    'formattedDate' => $event->getFormattedDate(),
                    'formattedTimeRange' => $event->getFormattedTimeRange(),
                ];
            }, $events),
        ]);
    }

    /**
     * Availability calendar data: which dates are bookable, blacked out, or have slots
     */
    public function actionGetAvailabilityCalendar(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();

        if (!$this->checkRateLimit('booked_calendar_throttle', 120)) {
            return $this->jsonError(Craft::t('booked', 'booking.rateLimitIP'), statusCode: 429);
        }

        $request = Craft::$app->request;
        $startDate = $request->getParam('startDate', DateHelper::today());
        $endDate = $request->getParam('endDate', DateHelper::relativeDate('+90 days'));

        // Validate date formats
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $startDate) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $endDate)) {
            throw new BadRequestHttpException(Craft::t('booked', 'booking.invalidDate'));
        }

        if (!DateHelper::isValidDate($startDate) || !DateHelper::isValidDate($endDate)) {
            throw new BadRequestHttpException(Craft::t('booked', 'booking.invalidDate'));
        }

        // Cap the range to prevent DoS: the start date plus MAX_CALENDAR_DAYS days.
        $dates = DateHelper::datesInRange($startDate, $endDate, self::MAX_CALENDAR_DAYS + 1);
        if ($dates !== []) {
            $endDate = end($dates);
        }

        $excludeReservationId = null;
        $manageToken = $request->getParam('manageToken');
        if ($manageToken) {
            $manageContext = $this->resolveManageTokenContext((string) $manageToken);
            if ($manageContext === null) {
                return $this->jsonError(Craft::t('booked', 'errors.bookingNotFound'));
            }
            ['serviceId' => $serviceId, 'employeeId' => $employeeId, 'locationId' => $locationId,
                'quantity' => $quantity, 'extrasDuration' => $extrasDuration,
                'excludeReservationId' => $excludeReservationId] = $manageContext;
        } else {
            $employeeId = $this->normalizeId($request->getParam('employeeId') ?: $request->getParam('entryId'));
            $locationId = $this->normalizeId($request->getParam('locationId'));
            $serviceId = $this->normalizeId($request->getParam('serviceId'));
            $quantity = $this->normalizeQuantity((int)($request->getParam('quantity') ?? 1));
            $extrasDuration = max(0, (int)($request->getParam('extrasDuration') ?? 0));
        }

        $blackoutService = Booked::getInstance()->getBlackoutDate();
        $cache = Craft::$app->getCache();

        $site = SiteHelper::getSiteForRequest($request);
        $cacheKey = 'booked_avail_cal_' . md5(json_encode([
            $site->id, $startDate, $endDate, $employeeId, $locationId, $serviceId, $quantity, $extrasDuration, $excludeReservationId,
        ]));

        $calendar = $cache->getOrSet($cacheKey, function() use ($dates, $employeeId, $locationId, $serviceId, $quantity, $extrasDuration, $excludeReservationId, $blackoutService) {
            $calendar = [];
            $withoutStaff = !$employeeId && $serviceId && Booked::getInstance()->getResources()->isResourceOnlyService((int)$serviceId);

            foreach ($dates as $dateStr) {
                $empId = $employeeId ? (int)$employeeId : null;
                $locId = $locationId ? (int)$locationId : null;

                $isBlackedOut = $withoutStaff
                    ? $blackoutService->isDateBlackedOutWithoutStaff($dateStr, $locId)
                    : $blackoutService->isDateBlackedOut($dateStr, $empId, $locId);
                $hasSlots = !$isBlackedOut && !empty($this->availabilityService->getAvailableSlots(
                    $dateStr, $empId, $locId,
                    $serviceId ? (int)$serviceId : null,
                    $quantity,
                    null,
                    null,
                    $extrasDuration,
                    excludeReservationId: $excludeReservationId,
                ));

                $calendar[$dateStr] = [
                    'hasAvailability' => $hasSlots,
                    'isBlackedOut' => $isBlackedOut,
                    'isBookable' => $hasSlots && !$isBlackedOut,
                ];
            }

            return $calendar;
        }, 300);

        return $this->jsonSuccess('', ['calendar' => $calendar]);
    }

    public function actionCreateLock(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();

        if (!$this->checkRateLimit('booked_lock_throttle', 30)) {
            return $this->jsonError(Craft::t('booked', 'booking.rateLimitIP'), statusCode: 429);
        }

        $request = Craft::$app->request;
        $date = $request->getRequiredBodyParam('date');
        $startTime = $request->getRequiredBodyParam('startTime');
        $serviceId = $this->normalizeId($request->getRequiredBodyParam('serviceId'));
        if ($serviceId === null) {
            return $this->jsonError(Craft::t('booked', 'errors.serviceNotFound'));
        }

        if (!$this->validateDate($date)) {
            return $this->jsonError(Craft::t('booked', 'booking.invalidDate'));
        }

        if (!preg_match('/^\d{2}:\d{2}(:\d{2})?$/', $startTime)) {
            return $this->jsonError(Craft::t('booked', 'errors.invalidTime'));
        }

        $service = Service::findOne($serviceId);
        if (!$service) {
            return $this->jsonError(Craft::t('booked', 'errors.serviceNotFound'));
        }

        $extrasDuration = max(0, (int)($request->getBodyParam('extrasDuration') ?? 0));

        try {
            $totalDuration = $service->duration + $extrasDuration;
            $start = new \DateTime($date . ' ' . $startTime);
            $end = (clone $start)->add(new \DateInterval('PT' . $totalDuration . 'M'));
            // A slot crossing midnight clamps to '24:00': the times are
            // string-compared, so a wrapped '00:00' would overlap nothing and
            // hide every booking from the seat math (mirrors
            // BookingService::calculateEndTime()).
            $endTime = $end->format('Y-m-d') !== $start->format('Y-m-d') ? '24:00' : $end->format('H:i');
        } catch (\Throwable $e) {
            Craft::error("Error calculating end time for lock: " . $e->getMessage(), __METHOD__);
            return $this->jsonError(Craft::t('booked', 'errors.invalidTime'));
        }

        $durationMinutes = Booked::getInstance()->getSettings()->softLockDurationMinutes ?? 5;
        $employeeId = $this->normalizeId($request->getBodyParam('employeeId'));
        $locationId = $this->normalizeId($request->getBodyParam('locationId'));

        $quantity = max(1, (int)($request->getBodyParam('quantity') ?? 1));

        // No 'capacity' key: createLock() resolves the slot's remaining seats
        // itself, under its mutex. A client-sent capacity is never read — it
        // could inflate the slot and bypass the hold check (#117).
        $lockData = [
            'date' => $date,
            'startTime' => $startTime,
            'endTime' => $endTime,
            'serviceId' => (int)$serviceId,
            'employeeId' => $employeeId ? (int)$employeeId : null,
            'locationId' => $locationId ? (int)$locationId : null,
            'quantity' => $quantity,
        ];

        $softLock = Booked::getInstance()->getSoftLock();
        $token = $softLock->createLock($lockData, $durationMinutes);

        if ($token === false) {
            return $this->jsonError(Craft::t('booked', 'booking.slotReserved', [
                'minutes' => $softLock->getRetryAfterMinutes($lockData, $durationMinutes),
            ]));
        }

        return $this->jsonSuccess('', [
            'token' => $token,
            'expiresIn' => $durationMinutes * 60,
        ]);
    }

    public function actionCreateMultiDayLock(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();

        if (!$this->checkRateLimit('booked_lock_throttle', 30)) {
            return $this->jsonError(Craft::t('booked', 'booking.rateLimitIP'), statusCode: 429);
        }

        $request = Craft::$app->request;
        $date = $request->getRequiredBodyParam('date');
        $endDate = $request->getRequiredBodyParam('endDate');
        $serviceId = $this->normalizeId($request->getRequiredBodyParam('serviceId'));
        if ($serviceId === null) {
            return $this->jsonError(Craft::t('booked', 'errors.serviceNotFound'));
        }

        if (!$this->validateDate($date) || !$this->validateDate($endDate)) {
            return $this->jsonError(Craft::t('booked', 'booking.invalidDate'));
        }

        if ($endDate < $date) {
            return $this->jsonError(Craft::t('booked', 'booking.invalidDate'));
        }

        // Cap date range to prevent abuse (max 365 days)
        $rangeDays = (int)(new \DateTime($date))->diff(new \DateTime($endDate))->days + 1;
        if ($rangeDays > 365) {
            return $this->jsonError(Craft::t('booked', 'booking.invalidDate'));
        }

        $durationMinutes = Booked::getInstance()->getSettings()->softLockDurationMinutes ?? 5;
        $employeeId = $this->normalizeId($request->getBodyParam('employeeId'));
        $locationId = $this->normalizeId($request->getBodyParam('locationId'));
        $quantity = max(1, (int)($request->getBodyParam('quantity') ?? 1));

        // No 'capacity' key: createLock() resolves the range's remaining
        // seats itself, under its mutex (#117).
        $lockData = [
            'date' => $date,
            'endDate' => $endDate,
            'startTime' => null,
            'endTime' => null,
            'serviceId' => (int)$serviceId,
            'employeeId' => $employeeId ? (int)$employeeId : null,
            'locationId' => $locationId ? (int)$locationId : null,
            'quantity' => $quantity,
        ];

        $softLock = Booked::getInstance()->getSoftLock();
        $token = $softLock->createLock($lockData, $durationMinutes);

        if ($token === false) {
            return $this->jsonError(Craft::t('booked', 'booking.slotReserved', [
                'minutes' => $softLock->getRetryAfterMinutes($lockData, $durationMinutes),
            ]));
        }

        return $this->jsonSuccess('', [
            'token' => $token,
            'expiresIn' => $durationMinutes * 60,
        ]);
    }

    public function actionCreateEventLock(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();

        if (!$this->checkRateLimit('booked_lock_throttle', 30)) {
            return $this->jsonError(Craft::t('booked', 'booking.rateLimitIP'), statusCode: 429);
        }

        $eventDateId = $this->normalizeId(Craft::$app->request->getRequiredBodyParam('eventDateId'));
        $eventDate = $eventDateId ? EventDate::find()->id($eventDateId)->siteId('*')->one() : null;
        if (!$eventDate) {
            return $this->jsonError(Craft::t('booked', 'errors.eventNotFound'));
        }

        $durationMinutes = Booked::getInstance()->getSettings()->softLockDurationMinutes ?? 5;
        $quantity = max(1, (int)(Craft::$app->request->getBodyParam('quantity') ?? 1));

        // Events keep their explicit capacity: their seat model lives on the
        // event date, not on schedules, so createLock() must not resolve it.
        $lockData = [
            'date' => $eventDate->eventDate,
            'startTime' => $eventDate->startTime,
            'endTime' => $eventDate->endTime,
            'serviceId' => 0,
            'employeeId' => null,
            'locationId' => $eventDate->locationId,
            'quantity' => $quantity,
            'capacity' => $eventDate->getRemainingCapacity(),
        ];

        $softLock = Booked::getInstance()->getSoftLock();
        $token = $softLock->createLock($lockData, $durationMinutes);

        if ($token === false) {
            return $this->jsonError(Craft::t('booked', 'booking.slotReserved', [
                'minutes' => $softLock->getRetryAfterMinutes($lockData, $durationMinutes),
            ]));
        }

        return $this->jsonSuccess('', [
            'token' => $token,
            'expiresIn' => $durationMinutes * 60,
        ]);
    }

    public function actionExtendLock(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();

        if (!$this->checkRateLimit('booked_lock_throttle', 30)) {
            return $this->jsonError(Craft::t('booked', 'booking.rateLimitIP'), statusCode: 429);
        }

        $token = Craft::$app->request->getBodyParam('token');
        if (!is_string($token) || $token === '') {
            return $this->jsonError(Craft::t('booked', 'slot.noTokenProvided'));
        }

        $settings = Booked::getInstance()->getSettings();
        $durationMinutes = $settings->softLockDurationMinutes ?? 5;
        $maxLifetimeMinutes = $settings->softLockMaxLifetimeMinutes ?? 30;
        $softLockService = Booked::getInstance()->getSoftLock();
        $newExpiry = $softLockService->extendLock($token, $durationMinutes, $softLockService->getSessionHash(), $maxLifetimeMinutes);

        // A gone/expired lock returns 410 so the client can drop into its
        // expired flow. This customer's OWN hold lapsed — the slot is likely
        // free right now, so the "reserved, try later" copy would be false.
        if ($newExpiry === false) {
            return $this->jsonError(Craft::t('booked', 'booking.lockExpired'), statusCode: 410);
        }

        // Report the REAL remaining seconds: extendLock clamps the new expiry to
        // the lock's max lifetime, so near the ceiling the grant is shorter than
        // durationMinutes. Sending durationMinutes*60 would show a countdown that
        // outlives the lock and drop the slot mid-checkout with no warning.
        $expiresIn = max(0, $newExpiry->getTimestamp() - time());

        return $this->jsonSuccess('', [
            'token' => $token,
            'expiresIn' => $expiresIn,
        ]);
    }

    public function actionReleaseLock(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();

        if (!$this->checkRateLimit('booked_lock_throttle', 30)) {
            return $this->jsonError(Craft::t('booked', 'booking.rateLimitIP'), statusCode: 429);
        }

        $token = Craft::$app->request->getBodyParam('token');
        if (!$token) {
            return $this->jsonError(Craft::t('booked', 'slot.noTokenProvided'));
        }

        $softLockService = Booked::getInstance()->getSoftLock();
        return $this->jsonSuccess('', [
            'released' => $softLockService->releaseLock($token, $softLockService->getSessionHash()),
        ]);
    }

    protected function isWaitlistAvailable(?int $serviceId, string $date, ?int $employeeId = null): bool
    {
        $waitlistEnabled = Booked::getInstance()->getSettings()->enableWaitlist;

        $service = $serviceId ? Service::findOne($serviceId) : null;
        if ($service && $service->enableWaitlist !== null) {
            $waitlistEnabled = $service->enableWaitlist;
        }

        if (!$waitlistEnabled) {
            return false;
        }
        if (!$service) {
            return true;
        }

        $dateObj = \DateTime::createFromFormat('Y-m-d', $date);
        if (!$dateObj) {
            return false;
        }

        return Booked::getInstance()->scheduleResolver->hasScheduleForDay(
            $serviceId, $employeeId, $date, (int)$dateObj->format('N')
        );
    }

    /**
     * Resolves a manage-flow reschedule request's own service/employee/location
     * and quantity from its token, instead of trusting whatever the client sends
     * — a customer rescheduling never gets to query availability for a service
     * other than the one they already booked. Also returns the reservation's own
     * id to exclude from capacity, so its own slot doesn't read as taken by
     * itself. Null means the token didn't resolve to a reschedulable booking
     * (not found, or an event booking, which has no slot grid to move within).
     *
     * @return array{serviceId: ?int, employeeId: ?int, locationId: ?int, quantity: int, extrasDuration: int, excludeReservationId: int}|null
     */
    private function resolveManageTokenContext(string $manageToken): ?array
    {
        $reservation = ReservationFactory::findByToken($manageToken);
        if (!$reservation
            || $reservation->getEventDateId() !== null
            || $reservation->isMultiDay()
            || $reservation->getStatus() === \anvildev\booked\records\ReservationRecord::STATUS_NO_SHOW
            || !$reservation->canBeRescheduled()
        ) {
            return null;
        }

        return [
            'serviceId' => $reservation->getServiceId(),
            'employeeId' => $reservation->getEmployeeId(),
            'locationId' => $reservation->getLocationId(),
            'quantity' => $reservation->getQuantity(),
            // Beyond the service's own duration — getAvailableSlots() adds this on
            // top of the base slot length, the same as a fresh booking's extras do.
            'extrasDuration' => $reservation->getTotalDuration() - $reservation->getDurationMinutes(),
            'excludeReservationId' => $reservation->getId(),
        ];
    }
}
