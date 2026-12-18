<?php

/**
 * Booked plugin for Craft CMS 5.x
 *
 * A comprehensive booking system for Craft CMS
 *
 * @link      https://anvildev.xyz
 * @copyright Copyright (c) 2025
 */

namespace anvildev\booked;

use anvildev\booked\elements\Reservation;
use anvildev\booked\gql\interfaces\elements\BlackoutDateInterface;
use anvildev\booked\gql\interfaces\elements\EmployeeInterface;
use anvildev\booked\gql\interfaces\elements\EventDateInterface;
use anvildev\booked\gql\interfaces\elements\LocationInterface;
use anvildev\booked\gql\interfaces\elements\ReservationInterface;
use anvildev\booked\gql\interfaces\elements\ResourceInterface;
use anvildev\booked\gql\interfaces\elements\ScheduleInterface;
use anvildev\booked\gql\interfaces\elements\ServiceInterface;
use anvildev\booked\gql\mutations\QuantityMutations;
use anvildev\booked\gql\mutations\ReservationMutations;
use anvildev\booked\gql\mutations\WaitlistMutations;
use anvildev\booked\gql\queries\BlackoutDateQuery;
use anvildev\booked\gql\queries\EmployeeQuery;
use anvildev\booked\gql\queries\EventDateQuery;
use anvildev\booked\gql\queries\LocationQuery;
use anvildev\booked\gql\queries\ReportSummaryQuery;
use anvildev\booked\gql\queries\ReservationQuery;
use anvildev\booked\gql\queries\ResourceQuery;
use anvildev\booked\gql\queries\ScheduleQuery;
use anvildev\booked\gql\queries\ServiceExtrasQuery;
use anvildev\booked\gql\queries\ServiceQuery;
use Craft;
use craft\base\Plugin;
use craft\commerce\elements\Order;
use craft\events\RegisterGqlMutationsEvent;
use craft\events\RegisterGqlQueriesEvent;
use craft\events\RegisterGqlSchemaComponentsEvent;
use craft\events\RegisterGqlTypesEvent;
use craft\events\RegisterTemplateRootsEvent;
use craft\events\RegisterUserPermissionsEvent;
use craft\services\Fields;
use craft\services\Gql;
use craft\services\UserPermissions;
use craft\web\twig\variables\CraftVariable;
use craft\web\View;
use yii\base\Event;

/**
 * Booked plugin for Craft CMS - a comprehensive booking and appointment system.
 *
 * Provides element-based services, employees, locations, schedules, and reservations
 * with subtractive availability, queue-based notifications, calendar sync,
 * and optional Craft Commerce integration.
 *
 * @method static Booked|null getInstance()
 *
 * @property-read \anvildev\booked\services\AvailabilityService $availability
 * @property-read \anvildev\booked\services\BookingService $booking
 * @property-read \anvildev\booked\services\BookingSecurityService $bookingSecurity
 * @property-read \anvildev\booked\services\BookingNotificationService $bookingNotification
 * @property-read \anvildev\booked\services\BookingValidationService $bookingValidation
 * @property-read \anvildev\booked\services\BlackoutDateService $blackoutDate
 * @property-read \anvildev\booked\services\EventDateService $eventDate
 * @property-read \anvildev\booked\services\SoftLockService $softLock
 * @property-read \anvildev\booked\services\CalendarSyncService $calendarSync
 * @property-read \anvildev\booked\services\VirtualMeetingService $virtualMeeting
 * @property-read \anvildev\booked\services\ReminderService $reminder
 * @property-read \anvildev\booked\services\EmailRenderService $emailRender
 * @property-read \anvildev\booked\services\TwilioSmsService $twilioSms
 * @property-read \anvildev\booked\services\WebhookService $webhook
 * @property-read \anvildev\booked\services\WaitlistService $waitlist
 * @property-read \anvildev\booked\services\CommerceService $commerce
 * @property-read \anvildev\booked\services\ServiceExtraService $serviceExtra
 * @property-read \anvildev\booked\services\ServiceLocationService $serviceLocation
 * @property-read \anvildev\booked\services\ResourceService $resources
 * @property-read \anvildev\booked\services\CaptchaService $captcha
 * @property-read \anvildev\booked\services\ScheduleAssignmentService $scheduleAssignment
 * @property-read \anvildev\booked\services\PermissionService $permission
 * @property-read \anvildev\booked\services\AuditService $audit
 * @property-read \anvildev\booked\services\MaintenanceService $maintenance
 * @property-read \anvildev\booked\services\TimezoneService $timezone
 * @property-read \anvildev\booked\services\TimeWindowService $timeWindow
 * @property-read \anvildev\booked\services\SlotGeneratorService $slotGenerator
 * @property-read \anvildev\booked\services\ScheduleResolverService $scheduleResolver
 * @property-read \anvildev\booked\services\CapacityService $capacity
 * @property-read \anvildev\booked\services\ReportsService $reports
 * @property-read \anvildev\booked\services\DashboardService $dashboard
 * @property-read \anvildev\booked\services\RefundService $refund
 * @property-read \anvildev\booked\services\RefundPolicyService $refundPolicy
 * @property-read \anvildev\booked\services\MutexFactory $mutex
 * @property-read \anvildev\booked\services\MultiDayAvailabilityService $multiDayAvailability
 * @property-read \anvildev\booked\services\PaymentGatewayService $paymentGateways
 * @property-read \anvildev\booked\services\PaymentService $payments
 * @property-read \anvildev\booked\services\CustomerService $customers
 */
class Booked extends Plugin
{
    public string $schemaVersion = '1.7.1';
    public bool $hasCpSection = true;
    public bool $hasCpSettings = true;

    public function init(): void
    {
        parent::init();

        Craft::setAlias('@booked', $this->getBasePath());
        Craft::setAlias('@anvildev/booked', $this->getBasePath());

        $this->controllerNamespace = Craft::$app instanceof \craft\console\Application
            ? 'anvildev\\booked\\console\\controllers'
            : 'anvildev\\booked\\controllers';

        $this->registerServices();
        $this->registerCpRoutes();
        $this->registerSiteRoutes();
        $this->registerApiRoutes();
        $this->registerPaymentGateways();
        $this->registerQuantityChangeListeners();
        $this->registerCommerceListeners();
        $this->registerCalendarSyncListeners();
        $this->registerVirtualMeetingListeners();
        $this->registerWebhookListeners();
        $this->registerResourceMemoListeners();
        $this->registerTemplateRoots();
        $this->registerElementTypes();
        $this->registerPermissions();
        $this->registerTemplateVariable();
        $this->registerFieldTypes();
        $this->registerWidgetTypes();
        $this->registerGraphQl();
        $this->registerMcpTools();
    }

    public static function displayName(): string
    {
        return Craft::t('booked', 'plugin.name');
    }

    public static function description(): string
    {
        return Craft::t('booked', 'plugin.description');
    }

    private function registerTemplateRoots(): void
    {
        $templateRoot = $this->getBasePath() . DIRECTORY_SEPARATOR . 'templates';
        $handler = static fn(RegisterTemplateRootsEvent $event) => $event->roots['booked'] = $templateRoot;

        Event::on(View::class, View::EVENT_REGISTER_CP_TEMPLATE_ROOTS, $handler);
        Event::on(View::class, View::EVENT_REGISTER_SITE_TEMPLATE_ROOTS, $handler);
    }

    /**
     * Register Booked's tools with Craft's built-in MCP server (5.12's
     * event-based one, or Craft 6's service-provider-based one) and, when
     * it is installed, with stimmt/craft-mcp. All are soft dependencies.
     */
    private function registerMcpTools(): void
    {
        $this->registerCraftMcpTools();
        $this->registerCraftSixMcpTools();
        $this->registerStimmtMcpTools();
    }

    /**
     * Registers the existing tool classes with Craft 5.12's MCP server.
     * Absent on Craft 6 and older Craft, so the class_exists() guard keeps
     * those installs unchanged. Write tools stay hidden unless the install
     * has opted in, the same switches guardWrite() already enforces when a
     * tool is called.
     */
    private function registerCraftMcpTools(): void
    {
        if (!class_exists(\craft\services\Mcp::class)) {
            return;
        }

        Event::on(
            \craft\services\Mcp::class,
            \craft\services\Mcp::EVENT_REGISTER_CAPABILITY_TYPES,
            static function(\craft\events\RegisterComponentTypesEvent $event): void {
                $event->types[] = \anvildev\booked\mcp\CatalogTools::class;
                $event->types[] = \anvildev\booked\mcp\AvailabilityTools::class;
                $event->types[] = \anvildev\booked\mcp\ReservationTools::class;
                $event->types[] = \anvildev\booked\mcp\EventDateTools::class;
                $event->types[] = \anvildev\booked\mcp\ScheduleTools::class;
                $event->types[] = \anvildev\booked\mcp\BlackoutDateTools::class;
                $event->types[] = \anvildev\booked\mcp\ServiceExtraTools::class;
                $event->types[] = \anvildev\booked\mcp\ReportTools::class;
                $event->types[] = \anvildev\booked\mcp\WaitlistTools::class;
            },
        );

        Event::on(
            \craft\services\Mcp::class,
            \craft\services\Mcp::EVENT_DISCOVERING_CAPABILITY,
            static function(\craft\mcp\events\DiscoveringCapability $event): void {
                $reference = $event->reference;
                if (!$reference instanceof \Mcp\Capability\Registry\ToolReference) {
                    return;
                }
                $name = $reference->tool->name;
                if (!str_starts_with($name, 'booked_')) {
                    return;
                }
                $settings = self::getInstance()->getSettings();
                if ($name === 'booked_refund_reservation' && !$settings->mcpAllowRefunds) {
                    $event->allowed = false;
                    return;
                }
                if ($reference->tool->annotations?->destructiveHint === true && !$settings->mcpWriteEnabled) {
                    $event->allowed = false;
                }
            },
        );

        if (!class_exists(\craft\mcp\AdminInstructions::class)) {
            return;
        }

        Event::on(
            \craft\mcp\AdminInstructions::class,
            \craft\mcp\AdminInstructions::EVENT_COLLECT_INSTRUCTIONS,
            static function(\craft\mcp\events\CollectingAdminInstructions $event): void {
                $event->instructions[] = 'Use the booked_* tools to read the catalog, availability, reservations, schedules, and reports. Writes stay hidden until MCP write operations are enabled in Booked’s settings, and refunds stay hidden until MCP refunds are enabled too.';
            },
        );
    }

    /**
     * Registers the same tool classes with Craft 6's native MCP server.
     *
     * Craft 6 moved this from Yii-style events to a service-provider style:
     * a singleton CapabilityRegistry with a register() method instead of an
     * EVENT_REGISTER_CAPABILITY_TYPES event, resolved straight from the
     * container since Booked's own plugin class isn't itself a Laravel
     * ServiceProvider with a container-injected boot() hook. The two
     * remaining hooks (capability visibility, admin instructions) are still
     * events, but Laravel ones dispatched via the global event() helper, not
     * Yii ones — so they need Illuminate's Event facade, not the yii\base\Event
     * this file already imports for the Craft 5.12 path above and Craft's own
     * (still-real, still-Yii) Gql events elsewhere in this class.
     * MIGRATION_PLAN.md finding #17.
     */
    private function registerCraftSixMcpTools(): void
    {
        if (!class_exists(\CraftCms\Cms\Mcp\CapabilityRegistry::class)) {
            return;
        }

        app(\CraftCms\Cms\Mcp\CapabilityRegistry::class)->register(
            \anvildev\booked\mcp\CatalogTools::class,
            \anvildev\booked\mcp\AvailabilityTools::class,
            \anvildev\booked\mcp\ReservationTools::class,
            \anvildev\booked\mcp\EventDateTools::class,
            \anvildev\booked\mcp\ScheduleTools::class,
            \anvildev\booked\mcp\BlackoutDateTools::class,
            \anvildev\booked\mcp\ServiceExtraTools::class,
            \anvildev\booked\mcp\ReportTools::class,
            \anvildev\booked\mcp\WaitlistTools::class,
        );

        \Illuminate\Support\Facades\Event::listen(
            \CraftCms\Cms\Mcp\Events\DiscoveringCapability::class,
            static function(\CraftCms\Cms\Mcp\Events\DiscoveringCapability $event): void {
                $reference = $event->reference;
                if (!$reference instanceof \Mcp\Capability\Registry\ToolReference) {
                    return;
                }
                $name = $reference->tool->name;
                if (!str_starts_with($name, 'booked_')) {
                    return;
                }
                $settings = self::getInstance()->getSettings();
                if ($name === 'booked_refund_reservation' && !$settings->mcpAllowRefunds) {
                    $event->allowed = false;
                    return;
                }
                if ($reference->tool->annotations?->destructiveHint === true && !$settings->mcpWriteEnabled) {
                    $event->allowed = false;
                }
            },
        );

        if (!class_exists(\CraftCms\Cms\Mcp\AdminInstructions::class)) {
            return;
        }

        \Illuminate\Support\Facades\Event::listen(
            \CraftCms\Cms\Mcp\Events\CollectingAdminInstructions::class,
            static function(\CraftCms\Cms\Mcp\Events\CollectingAdminInstructions $event): void {
                $event->instructions[] = 'Use the booked_* tools to read the catalog, availability, reservations, schedules, and reports. Writes stay hidden until MCP write operations are enabled in Booked’s settings, and refunds stay hidden until MCP refunds are enabled too.';
            },
        );
    }

    /**
     * Registers the tool classes with stimmt/craft-mcp when that plugin is
     * installed. Soft dependency (class_exists-guarded), so Booked runs
     * unchanged when craft-mcp is absent.
     */
    private function registerStimmtMcpTools(): void
    {
        if (!class_exists(\stimmt\craft\Mcp\Mcp::class)) {
            return;
        }

        Event::on(
            \stimmt\craft\Mcp\Mcp::class,
            \stimmt\craft\Mcp\Mcp::EVENT_REGISTER_TOOLS,
            static function(\stimmt\craft\Mcp\events\RegisterToolsEvent $event): void {
                $event->addTool(\anvildev\booked\mcp\CatalogTools::class, 'booked');
                $event->addTool(\anvildev\booked\mcp\AvailabilityTools::class, 'booked');
                $event->addTool(\anvildev\booked\mcp\ReservationTools::class, 'booked');
                $event->addTool(\anvildev\booked\mcp\EventDateTools::class, 'booked');
                $event->addTool(\anvildev\booked\mcp\ScheduleTools::class, 'booked');
                $event->addTool(\anvildev\booked\mcp\BlackoutDateTools::class, 'booked');
                $event->addTool(\anvildev\booked\mcp\ServiceExtraTools::class, 'booked');
                $event->addTool(\anvildev\booked\mcp\ReportTools::class, 'booked');
                $event->addTool(\anvildev\booked\mcp\WaitlistTools::class, 'booked');
            },
        );
    }

    private function registerServices(): void
    {
        $this->setComponents([
            'availability' => \anvildev\booked\services\AvailabilityService::class,
            'timeWindow' => \anvildev\booked\services\TimeWindowService::class,
            'slotGenerator' => \anvildev\booked\services\SlotGeneratorService::class,
            'scheduleResolver' => \anvildev\booked\services\ScheduleResolverService::class,
            'capacity' => \anvildev\booked\services\CapacityService::class,
            'booking' => \anvildev\booked\services\BookingService::class,
            'bookingSecurity' => \anvildev\booked\services\BookingSecurityService::class,
            'bookingNotification' => \anvildev\booked\services\BookingNotificationService::class,
            'bookingValidation' => \anvildev\booked\services\BookingValidationService::class,
            'blackoutDate' => \anvildev\booked\services\BlackoutDateService::class,
            'eventDate' => \anvildev\booked\services\EventDateService::class,
            'softLock' => \anvildev\booked\services\SoftLockService::class,
            'commerce' => \anvildev\booked\services\CommerceService::class,
            'calendarSync' => \anvildev\booked\services\CalendarSyncService::class,
            'virtualMeeting' => \anvildev\booked\services\VirtualMeetingService::class,
            'reminder' => \anvildev\booked\services\ReminderService::class,
            'emailRender' => \anvildev\booked\services\EmailRenderService::class,
            'twilioSms' => \anvildev\booked\services\TwilioSmsService::class,
            'webhook' => \anvildev\booked\services\WebhookService::class,
            'waitlist' => \anvildev\booked\services\WaitlistService::class,
            'maintenance' => \anvildev\booked\services\MaintenanceService::class,
            'timezone' => \anvildev\booked\services\TimezoneService::class,
            'serviceExtra' => \anvildev\booked\services\ServiceExtraService::class,
            'serviceLocation' => \anvildev\booked\services\ServiceLocationService::class,
            'resources' => \anvildev\booked\services\ResourceService::class,
            'captcha' => \anvildev\booked\services\CaptchaService::class,
            'scheduleAssignment' => \anvildev\booked\services\ScheduleAssignmentService::class,
            'audit' => \anvildev\booked\services\AuditService::class,
            'permission' => \anvildev\booked\services\PermissionService::class,
            'reports' => \anvildev\booked\services\ReportsService::class,
            'dashboard' => \anvildev\booked\services\DashboardService::class,
            'refund' => \anvildev\booked\services\RefundService::class,
            'refundPolicy' => \anvildev\booked\services\RefundPolicyService::class,
            'mutex' => \anvildev\booked\services\MutexFactory::class,
            'multiDayAvailability' => \anvildev\booked\services\MultiDayAvailabilityService::class,
            'paymentGateways' => \anvildev\booked\services\PaymentGatewayService::class,
            'payments' => \anvildev\booked\services\PaymentService::class,
            'customers' => \anvildev\booked\services\CustomerService::class,
        ]);
    }

    /**
     * Register the built-in payment gateway adapters. Available in both editions
     * — direct payments are Lite's anchor feature. Third parties add more via the
     * same EVENT_REGISTER_PAYMENT_GATEWAYS event.
     */
    private function registerPaymentGateways(): void
    {
        Event::on(
            \anvildev\booked\services\PaymentGatewayService::class,
            \anvildev\booked\services\PaymentGatewayService::EVENT_REGISTER_PAYMENT_GATEWAYS,
            function(\anvildev\booked\events\RegisterPaymentGatewaysEvent $event) {
                $event->gateways[] = new \anvildev\booked\gateways\StripeGateway();
            },
        );
    }

    public function getReminder(): \anvildev\booked\services\ReminderService
    {
        return $this->get('reminder');
    }

    public function getAvailability(): \anvildev\booked\services\AvailabilityService
    {
        return $this->get('availability');
    }

    public function getBooking(): \anvildev\booked\services\BookingService
    {
        return $this->get('booking');
    }

    public function getBlackoutDate(): \anvildev\booked\services\BlackoutDateService
    {
        return $this->get('blackoutDate');
    }

    public function getEventDate(): \anvildev\booked\services\EventDateService
    {
        return $this->get('eventDate');
    }

    public function getSoftLock(): \anvildev\booked\services\SoftLockService
    {
        return $this->get('softLock');
    }

    public function getCalendarSync(): \anvildev\booked\services\CalendarSyncService
    {
        return $this->get('calendarSync');
    }

    public function getVirtualMeeting(): \anvildev\booked\services\VirtualMeetingService
    {
        return $this->get('virtualMeeting');
    }

    public function getEmailRender(): \anvildev\booked\services\EmailRenderService
    {
        return $this->get('emailRender');
    }

    public function getTimeWindow(): \anvildev\booked\services\TimeWindowService
    {
        return $this->get('timeWindow');
    }

    public function getSlotGenerator(): \anvildev\booked\services\SlotGeneratorService
    {
        return $this->get('slotGenerator');
    }

    public function getScheduleResolver(): \anvildev\booked\services\ScheduleResolverService
    {
        return $this->get('scheduleResolver');
    }

    public function getCapacity(): \anvildev\booked\services\CapacityService
    {
        return $this->get('capacity');
    }

    public function getBookingSecurity(): \anvildev\booked\services\BookingSecurityService
    {
        return $this->get('bookingSecurity');
    }

    public function getBookingNotification(): \anvildev\booked\services\BookingNotificationService
    {
        return $this->get('bookingNotification');
    }

    public function getBookingValidation(): \anvildev\booked\services\BookingValidationService
    {
        return $this->get('bookingValidation');
    }

    public function getTimezone(): \anvildev\booked\services\TimezoneService
    {
        return $this->get('timezone');
    }

    public function getMultiDayAvailability(): \anvildev\booked\services\MultiDayAvailabilityService
    {
        return $this->get('multiDayAvailability');
    }

    public function getPaymentGateways(): \anvildev\booked\services\PaymentGatewayService
    {
        return $this->get('paymentGateways');
    }

    public function getPayments(): \anvildev\booked\services\PaymentService
    {
        return $this->get('payments');
    }

    public function isCommerceEnabled(): bool
    {
        // Single source of truth: the settings model resolves payment mode +
        // edition gating (commerce is Pro-only).
        return $this->getSettings()->isCommerceEnabled();
    }

    private function registerCommerceListeners(): void
    {
        if (!class_exists(Order::class)) {
            return;
        }

        Event::on(
            Order::class,
            Order::EVENT_AFTER_COMPLETE_ORDER,
            function(Event $event) {
                /** @var Order $order */
                $order = $event->sender;
                $reservation = $this->commerce->getReservationByOrderId($order->id);
                if ($reservation) {
                    $reservation->status = \anvildev\booked\records\ReservationRecord::STATUS_CONFIRMED;
                    $reservation->skipResourceCheck = true; // the customer has paid
                    Craft::$app->elements->saveElement($reservation);
                    Craft::info("Reservation #{$reservation->id} confirmed via Order #{$order->id}", __METHOD__);

                    $this->getWebhook()->dispatch(
                        \anvildev\booked\services\WebhookService::EVENT_BOOKING_CREATED,
                        $reservation
                    );

                    try {
                        $ns = $this->bookingNotification;
                        $ns->queueBookingEmail($reservation->id, 'confirmation', null, 512);
                        $ns->queueOwnerNotification($reservation->id, 512);
                        $ns->queueCalendarSync($reservation->id);
                        $ns->queueSmsConfirmation($reservation);
                    } catch (\Throwable $e) {
                        Craft::error(
                            "Failed to queue notifications for reservation #{$reservation->id} " .
                            "(Order #{$order->id}): " . $e->getMessage(),
                            __METHOD__
                        );
                    }
                }
            }
        );

        Event::on(
            Order::class,
            Order::EVENT_AFTER_REMOVE_LINE_ITEM,
            function(\craft\commerce\events\LineItemEvent $event) {
                // No isCommerceEnabled() guard: if the removed line item maps
                // to a pending reservation element, the reservation came from
                // the Commerce flow and must be cancelled regardless of the
                // current setting, matching the EVENT_AFTER_COMPLETE_ORDER path.
                $lineItem = $event->lineItem;
                if (!$lineItem->purchasableId) {
                    return;
                }

                $reservation = Reservation::findOne($lineItem->purchasableId);
                if (!$reservation) {
                    return;
                }

                if ($reservation->status !== \anvildev\booked\records\ReservationRecord::STATUS_PENDING) {
                    return;
                }

                $reservation->status = \anvildev\booked\records\ReservationRecord::STATUS_CANCELLED;
                Craft::$app->elements->saveElement($reservation);
                Craft::info(
                    "Reservation #{$reservation->id} cancelled — line item removed from cart",
                    __METHOD__
                );
            }
        );

        // Auto-refund on full cancellation
        Event::on(
            \anvildev\booked\services\BookingService::class,
            \anvildev\booked\services\BookingService::EVENT_AFTER_BOOKING_CANCEL,
            function(\anvildev\booked\events\AfterBookingCancelEvent $event) {
                if (!$this->isCommerceEnabled()) {
                    return;
                }

                if ($event->shouldRefund && $this->getSettings()->enableAutoRefund) {
                    $this->refund->processFullRefund($event->reservation);
                }
            }
        );

        // Auto-refund on partial cancellation (quantity reduction)
        Event::on(
            \anvildev\booked\services\BookingService::class,
            \anvildev\booked\services\BookingService::EVENT_AFTER_QUANTITY_CHANGE,
            function(\anvildev\booked\events\AfterQuantityChangeEvent $event) {
                if (!$this->isCommerceEnabled()) {
                    return;
                }

                if ($this->getSettings()->enableAutoRefund) {
                    $this->refund->processPartialRefund(
                        $event->reservation,
                        $event->reduceBy,
                        $event->previousQuantity,
                        $event->originalTotalPrice
                    );
                }

                // Sync Commerce line item quantity and price
                Booked::getInstance()->commerce->syncLineItemQuantity($event->reservation);
            }
        );
    }

    /**
     * Register quantity change integrations that should fire regardless of Commerce status.
     */
    private function registerQuantityChangeListeners(): void
    {
        Event::on(
            \anvildev\booked\services\BookingService::class,
            \anvildev\booked\services\BookingService::EVENT_AFTER_QUANTITY_CHANGE,
            function(\anvildev\booked\events\AfterQuantityChangeEvent $event) {
                $reservationId = $event->reservation->getId();

                // Customer quantity-changed email — a core notification.
                try {
                    $this->bookingNotification->queueQuantityChangedEmail(
                        $reservationId,
                        $event->previousQuantity,
                        $event->newQuantity,
                    );
                } catch (\Throwable $e) {
                    Craft::error("Failed to queue quantity change email for reservation #{$reservationId}: " . $e->getMessage(), __METHOD__);
                }

                try {
                    $webhookEventType = $event->increaseBy > 0
                        ? \anvildev\booked\services\WebhookService::EVENT_BOOKING_QUANTITY_INCREASED
                        : \anvildev\booked\services\WebhookService::EVENT_BOOKING_QUANTITY_REDUCED;

                    $this->getWebhook()->dispatch($webhookEventType, $event->reservation, [
                        'quantityChange' => [
                            'previousQuantity' => $event->previousQuantity,
                            'newQuantity' => $event->newQuantity,
                            'reduceBy' => $event->reduceBy,
                            'increaseBy' => $event->increaseBy,
                            'reason' => $event->reason,
                        ],
                    ]);
                } catch (\Throwable $e) {
                    Craft::error("Failed to dispatch quantity change webhook for reservation #{$reservationId}: " . $e->getMessage(), __METHOD__);
                }

                try {
                    $this->calendarSync->queueCalendarUpdate($reservationId);
                } catch (\Throwable $e) {
                    Craft::error("Failed to queue calendar update for reservation #{$reservationId}: " . $e->getMessage(), __METHOD__);
                }
            }
        );
    }

    /**
     * Register element types.
     *
     * A reservation is an element on every install. Commerce still uses it as
     * a purchasable; without Commerce it is the same element, just not one.
     */
    private function registerElementTypes(): void
    {
        Event::on(
            \craft\services\Elements::class,
            \craft\services\Elements::EVENT_REGISTER_ELEMENT_TYPES,
            function(\craft\events\RegisterComponentTypesEvent $event) {
                $event->types[] = \anvildev\booked\elements\Service::class;
                $event->types[] = \anvildev\booked\elements\ServiceExtra::class;
                $event->types[] = \anvildev\booked\elements\Employee::class;
                $event->types[] = \anvildev\booked\elements\Location::class;
                $event->types[] = \anvildev\booked\elements\BookableResource::class;
                $event->types[] = \anvildev\booked\elements\EventDate::class;
                $event->types[] = \anvildev\booked\elements\Schedule::class;
                $event->types[] = \anvildev\booked\elements\BlackoutDate::class;
                $event->types[] = \anvildev\booked\elements\Reservation::class;
            }
        );
    }

    private function registerFieldTypes(): void
    {
        Event::on(
            Fields::class,
            Fields::EVENT_REGISTER_FIELD_TYPES,
            function(\craft\events\RegisterComponentTypesEvent $event) {
                $event->types[] = \anvildev\booked\fields\BookedServices::class;
                $event->types[] = \anvildev\booked\fields\BookedEventDates::class;
            }
        );
    }

    private function registerWidgetTypes(): void
    {
        Event::on(
            \craft\services\Dashboard::class,
            \craft\services\Dashboard::EVENT_REGISTER_WIDGET_TYPES,
            function(\craft\events\RegisterComponentTypesEvent $event) {
                $event->types[] = \anvildev\booked\widgets\BookedWidget::class;
            }
        );
    }

    private function registerCpRoutes(): void
    {
        Event::on(
            \craft\web\UrlManager::class,
            \craft\web\UrlManager::EVENT_REGISTER_CP_URL_RULES,
            function(\craft\events\RegisterUrlRulesEvent $event) {
                $event->rules = array_merge($event->rules, [
                    // Default redirect to dashboard
                    'booked' => 'booked/cp/dashboard/index',

                    // Dashboard
                    'booked/dashboard' => 'booked/cp/dashboard/index',

                    // Calendar Views
                    'booked/calendar-view/month' => 'booked/cp/calendar-view/month',
                    'booked/calendar-view/week' => 'booked/cp/calendar-view/week',
                    'booked/calendar-view/day' => 'booked/cp/calendar-view/day',
                    'booked/calendar-view/reschedule' => 'booked/cp/calendar-view/reschedule',

                    // Reports
                    'booked/reports' => 'booked/cp/reports/index',
                    'booked/reports/revenue' => 'booked/cp/reports/revenue',
                    'booked/reports/by-service' => 'booked/cp/reports/by-service',
                    'booked/reports/by-employee' => 'booked/cp/reports/by-employee',
                    'booked/reports/cancellations' => 'booked/cp/reports/cancellations',
                    'booked/reports/peak-hours' => 'booked/cp/reports/peak-hours',
                    'booked/reports/utilization' => 'booked/cp/reports/utilization',
                    'booked/reports/by-location' => 'booked/cp/reports/by-location',
                    'booked/reports/day-of-week' => 'booked/cp/reports/day-of-week',
                    'booked/reports/waitlist' => 'booked/cp/reports/waitlist',
                    'booked/reports/event-attendance' => 'booked/cp/reports/event-attendance',

                    // Phase 1.3 - Core element management
                    'booked/services' => 'booked/cp/services/index',
                    'booked/services/new' => 'booked/cp/services/edit',
                    'booked/services/<id:\d+>' => 'booked/cp/services/edit',

                    'booked/employees' => 'booked/cp/employees/index',
                    'booked/employees/new' => 'booked/cp/employees/edit',
                    'booked/employees/<id:\d+>' => 'booked/cp/employees/edit',

                    'booked/schedules' => 'booked/cp/schedules/index',
                    'booked/schedules/new' => 'booked/cp/schedules/edit',
                    'booked/schedules/<id:\d+>' => 'booked/cp/schedules/edit',

                    'booked/locations' => 'booked/cp/locations/index',
                    'booked/locations/new' => 'booked/cp/locations/edit',
                    'booked/locations/<id:\d+>' => 'booked/cp/locations/edit',
                    'booked/resources' => 'booked/cp/resources/index',
                    'booked/resources/new' => 'booked/cp/resources/edit',
                    'booked/resources/<id:\d+>' => 'booked/cp/resources/edit',

                    'booked/blackout-dates' => 'booked/cp/blackout-dates/index',
                    'booked/blackout-dates/new' => 'booked/cp/blackout-dates/new',
                    'booked/blackout-dates/<id:\d+>' => 'booked/cp/blackout-dates/edit',

                    // Event dates
                    'booked/cp/event-dates' => 'booked/cp/event-dates/index',
                    'booked/cp/event-dates/new' => 'booked/cp/event-dates/new',
                    'booked/cp/event-dates/<id:\d+>' => 'booked/cp/event-dates/edit',


                    // Service Extras (Phase 5.4)
                    'booked/service-extras' => 'booked/cp/service-extra/index',
                    'booked/service-extras/new' => 'booked/cp/service-extra/new',
                    'booked/service-extras/<id:\d+>' => 'booked/cp/service-extra/edit',

                    // Bookings
                    'booked/bookings' => 'booked/cp/bookings/index',
                    'booked/bookings/new' => 'booked/cp/bookings/edit',
                    'booked/bookings/<id:\d+>' => 'booked/cp/bookings/edit',
                    'booked/bookings/<id:\d+>/view' => 'booked/cp/bookings/view',
                    'booked/bookings/export' => 'booked/cp/bookings/export',

                    // Customers
                    'booked/customers' => 'booked/cp/customers/index',
                    'booked/customers/<email:.+>' => 'booked/cp/customers/detail',

                    // Settings - with sidebar navigation
                    'booked/settings' => 'booked/cp/settings/booking',
                    'booked/settings/booking' => 'booked/cp/settings/booking',
                    'booked/settings/waitlist' => 'booked/cp/settings/waitlist',
                    'booked/settings/security' => 'booked/cp/settings/security',
                    'booked/settings/notifications' => 'booked/cp/settings/notifications',
                    'booked/settings/sms' => 'booked/cp/settings/sms',
                    'booked/settings/calendar' => 'booked/cp/settings/calendar',
                    'booked/settings/meetings' => 'booked/cp/settings/meetings',
                    'booked/settings/payments' => 'booked/cp/settings/payments',
                    'booked/settings/commerce' => 'booked/cp/settings/commerce',
                    'booked/settings/webhooks' => 'booked/cp/settings/webhooks',

                    // Waitlist Management
                    'booked/waitlist' => 'booked/cp/waitlist/index',
                    'booked/waitlist/<id:\d+>' => 'booked/cp/waitlist/edit',

                    // Webhooks Management
                    'booked/webhooks' => 'booked/cp/webhooks/index',
                    'booked/webhooks/new' => 'booked/cp/webhooks/edit',
                    'booked/webhooks/<id:\d+>' => 'booked/cp/webhooks/edit',
                    'booked/webhooks/<id:\d+>/logs' => 'booked/cp/webhooks/logs',
                    'booked/webhooks/<id:\d+>/test' => 'booked/cp/webhooks/test',
                    'booked/webhooks/<id:\d+>/delete' => 'booked/cp/webhooks/delete',

                    // Calendar Sync (OAuth)
                    'booked/calendar/connect' => 'booked/cp/calendar/connect',
                    'booked/calendar/callback' => 'booked/cp/calendar/callback',
                ]);
            }
        );
    }

    private function registerSiteRoutes(): void
    {
        Event::on(
            \craft\web\UrlManager::class,
            \craft\web\UrlManager::EVENT_REGISTER_SITE_URL_RULES,
            function(\craft\events\RegisterUrlRulesEvent $event) {
                $event->rules = array_merge($event->rules, [
                    'booking/manage/<token:[^\/]+>' => 'booked/booking-management/manage-booking',
                    'booking/cancel/<token:[^\/]+>' => 'booked/booking-management/cancel-booking-by-token',
                    'booking/ics/<token:[^\/]+>' => 'booked/booking-management/download-ics',
                    'account/bookings' => 'booked/booking-management/my-bookings',
                    'employee/schedule' => 'booked/employee-schedule/index',
                    'employee/schedule/<employeeId:\d+>' => 'booked/employee-schedule/index',
                    // Frontend calendar OAuth routes
                    'booked/calendar/connect' => 'booked/calendar-connect/connect',
                    'booked/calendar/frontend-callback' => 'booked/calendar-connect/callback',
                    'booked/calendar/success' => 'booked/calendar-connect/success',
                    'booked/calendar/error' => 'booked/calendar-connect/error',
                    // Customer account portal routes
                    'booked/account' => 'booked/account/index',
                    'booked/account/bookings' => 'booked/account/bookings',
                    'booked/account/upcoming' => 'booked/account/upcoming',
                    'booked/account/past' => 'booked/account/past',
                    'booked/account/<id:\d+>' => 'booked/account/view',
                ]);
            }
        );
    }

    /**
     * Versioned headless API (/booked/api/v1/…).
     *
     * These are thin aliases onto the existing frontend controller actions: the
     * headless wizard core targets only the versioned paths, while the original
     * action routes keep working for any other caller. Route tokens (e.g.
     * serviceId) merge into request params, so the backing actions read them
     * unchanged. Management-mode routes are added when that flow is wired into
     * the core.
     */
    private function registerApiRoutes(): void
    {
        Event::on(
            \craft\web\UrlManager::class,
            \craft\web\UrlManager::EVENT_REGISTER_SITE_URL_RULES,
            function(\craft\events\RegisterUrlRulesEvent $event) {
                $event->rules = array_merge($event->rules, [
                    // Booking data
                    'booked/api/v1/services' => 'booked/booking-data/get-services',
                    'booked/api/v1/services/extras' => 'booked/booking-data/get-service-extras',
                    'booked/api/v1/services/questions' => 'booked/booking-data/get-service-questions',
                    'booked/api/v1/services/questions/upload' => 'booked/booking-data/upload-question-file',
                    'booked/api/v1/services/employees' => 'booked/booking-data/get-employees',
                    'booked/api/v1/commerce-settings' => 'booked/booking-data/get-commerce-settings',
                    // Availability
                    'booked/api/v1/availability/slots' => 'booked/slot/get-available-slots',
                    'booked/api/v1/availability/dates' => 'booked/slot/get-available-dates',
                    'booked/api/v1/availability/end-dates' => 'booked/slot/get-valid-end-dates',
                    'booked/api/v1/availability/range-capacity' => 'booked/slot/get-range-capacity',
                    'booked/api/v1/availability/calendar' => 'booked/slot/get-availability-calendar',
                    'booked/api/v1/events/dates' => 'booked/slot/get-event-dates',
                    // Locks
                    'booked/api/v1/locks/slot' => 'booked/slot/create-lock',
                    'booked/api/v1/locks/range' => 'booked/slot/create-multi-day-lock',
                    'booked/api/v1/locks/event' => 'booked/slot/create-event-lock',
                    'booked/api/v1/locks/extend' => 'booked/slot/extend-lock',
                    'booked/api/v1/locks/release' => 'booked/slot/release-lock',
                    // Booking
                    'booked/api/v1/bookings' => 'booked/booking/create-booking',
                    // Direct payments
                    'booked/api/v1/payment/create' => 'booked/payment/create',
                    'booked/api/v1/payment/confirm' => 'booked/payment/confirm',
                    'booked/api/v1/payment/webhook/<gateway:[\w-]+>' => 'booked/payment/webhook',
                    // Waitlist
                    'booked/api/v1/waitlist/event' => 'booked/waitlist/join-event-waitlist',
                    'booked/api/v1/waitlist/convert' => 'booked/waitlist-conversion/convert',
                    'booked/api/v1/waitlist' => 'booked/waitlist/join-waitlist',
                    // Account
                    'booked/api/v1/me' => 'booked/account/current-user',
                    // Booking management (?manage= token flow)
                    'booked/api/v1/manage' => 'booked/booking-management/manage-booking',
                    'booked/api/v1/manage/reduce' => 'booked/booking-management/reduce-quantity',
                    'booked/api/v1/manage/increase' => 'booked/booking-management/increase-quantity',
                    'booked/api/v1/manage/reschedule' => 'booked/booking-management/reschedule-booking',
                    // Cancel needs its own POST route: a POST to the bare
                    // `manage` rule above does not resolve (Craft site URL rules
                    // route GET only for that pattern), so the headless wizard
                    // cancels here, passing the token in the body.
                    'booked/api/v1/manage/cancel' => 'booked/booking-management/cancel-booking-by-token',
                ]);
            }
        );
    }

    private function registerPermissions(): void
    {
        Event::on(
            UserPermissions::class,
            UserPermissions::EVENT_REGISTER_PERMISSIONS,
            function(RegisterUserPermissionsEvent $event) {
                $event->permissions[] = [
                    'heading' => Craft::t('booked', 'permissions.heading'),
                    'permissions' => [
                        'booked-accessPlugin' => [
                            'label' => Craft::t('booked', 'permissions.accessPlugin'),
                            'nested' => [
                                'booked-viewBookings' => [
                                    'label' => Craft::t('booked', 'permissions.viewBookings'),
                                    'nested' => [
                                        'booked-manageBookings' => [
                                            'label' => Craft::t('booked', 'permissions.manageBookings'),
                                        ],
                                        'booked-manageRefunds' => [
                                            'label' => Craft::t('booked', 'permissions.manageRefunds'),
                                        ],
                                    ],
                                ],
                                'booked-viewCalendar' => [
                                    'label' => Craft::t('booked', 'permissions.viewCalendar'),
                                ],
                                'booked-viewReports' => [
                                    'label' => Craft::t('booked', 'permissions.viewReports'),
                                ],
                                'booked-manageServices' => [
                                    'label' => Craft::t('booked', 'permissions.manageServices'),
                                ],
                                'booked-manageEmployees' => [
                                    'label' => Craft::t('booked', 'permissions.manageEmployees'),
                                ],
                                'booked-manageLocations' => [
                                    'label' => Craft::t('booked', 'permissions.manageLocations'),
                                ],
                                'booked-manageResources' => [
                                    'label' => Craft::t('booked', 'permissions.manageResources'),
                                ],
                                'booked-manageEvents' => [
                                    'label' => Craft::t('booked', 'permissions.manageEvents'),
                                ],
                                'booked-manageBlackoutDates' => [
                                    'label' => Craft::t('booked', 'permissions.manageBlackoutDates'),
                                ],
                                'booked-manageWaitlist' => [
                                    'label' => Craft::t('booked', 'permissions.manageWaitlist'),
                                ],
                                'booked-manageSettings' => [
                                    'label' => Craft::t('booked', 'permissions.manageSettings'),
                                ],
                            ],
                        ],
                    ],
                ];
            }
        );
    }

    public function getCpNavItem(): ?array
    {
        $item = parent::getCpNavItem();
        $item['icon'] = '@booked/nav-icon.svg';
        $item['url'] = 'booked';

        /** @var \craft\elements\User|null $user */
        $user = Craft::$app->getUser()->getIdentity();
        if (!$user) {
            $item['subnav'] = [];
            return $item;
        }

        $isAdmin = $user->admin;
        $can = static fn(string ...$perms): bool => $isAdmin || array_any($perms, fn($perm) => $user->can($perm));

        // [key, translationKey, url, ...permissions]
        $navDefs = [
            ['calendar', 'nav.calendar', 'booked/calendar-view/month', 'booked-viewCalendar', 'booked-viewBookings'],
            ['bookings', 'nav.bookings', 'booked/bookings', 'booked-viewBookings'],
            ['customers', 'nav.customers', 'booked/customers', 'booked-viewBookings'],
            ['services', 'nav.services', 'booked/services', 'booked-manageServices'],
            ['service-extras', 'nav.serviceExtras', 'booked/service-extras', 'booked-manageServices'],
            ['employees', 'nav.employees', 'booked/employees', 'booked-manageEmployees'],
            ['schedules', 'nav.schedules', 'booked/schedules', 'booked-manageEmployees'],
            ['locations', 'nav.locations', 'booked/locations', 'booked-manageLocations'],
            ['resources', 'nav.resources', 'booked/resources', 'booked-manageResources'],
            ['blackout-dates', 'nav.blackoutDates', 'booked/blackout-dates', 'booked-manageBlackoutDates'],
            ['event-dates', 'nav.eventDates', 'booked/cp/event-dates', 'booked-manageEvents'],
            ['waitlist', 'nav.waitlist', 'booked/waitlist', 'booked-manageWaitlist'],
            ['reports', 'nav.reports', 'booked/reports', 'booked-viewReports'],
            ['webhooks', 'nav.webhooks', 'booked/webhooks', 'booked-manageSettings'],
            ['settings', 'nav.settings', 'booked/settings', 'booked-manageSettings'],
        ];

        $subnav = [];
        foreach ($navDefs as $def) {
            $key = $def[0];
            if ($can(...array_slice($def, 3))) {
                $subnav[$key] = ['label' => Craft::t('booked', $def[1]), 'url' => $def[2]];
            }
        }

        $item['subnav'] = $subnav;
        return $item;
    }

    protected function createSettingsModel(): ?\craft\base\Model
    {
        return new \anvildev\booked\models\Settings();
    }

    public function getSettings(): \anvildev\booked\models\Settings
    {
        return \anvildev\booked\models\Settings::loadSettings();
    }

    public function getSettingsResponse(): mixed
    {
        return Craft::$app->getResponse()->redirect(
            \craft\helpers\UrlHelper::cpUrl('booked/settings')
        );
    }

    private function registerTemplateVariable(): void
    {
        Event::on(
            CraftVariable::class,
            CraftVariable::EVENT_INIT,
            function(Event $event) {
                /** @var CraftVariable $variable */
                $variable = $event->sender;
                $variable->set('booked', \anvildev\booked\variables\BookingVariable::class);
            }
        );
    }

    private function registerGraphQl(): void
    {
        Event::on(
            Gql::class,
            Gql::EVENT_REGISTER_GQL_TYPES,
            function(RegisterGqlTypesEvent $event) {
                $event->types[] = ServiceInterface::class;
                $event->types[] = ReservationInterface::class;
                $event->types[] = EmployeeInterface::class;
                $event->types[] = ScheduleInterface::class;
                $event->types[] = LocationInterface::class;
                $event->types[] = ResourceInterface::class;
                $event->types[] = EventDateInterface::class;
                $event->types[] = BlackoutDateInterface::class;
            }
        );

        Event::on(
            Gql::class,
            Gql::EVENT_REGISTER_GQL_QUERIES,
            function(RegisterGqlQueriesEvent $event) {
                $event->queries = array_merge(
                    $event->queries,
                    ServiceQuery::getQueries(),
                    ReservationQuery::getQueries(),
                    EmployeeQuery::getQueries(),
                    ServiceExtrasQuery::getQueries(),
                    ScheduleQuery::getQueries(),
                    LocationQuery::getQueries(),
                    ResourceQuery::getQueries(),
                    EventDateQuery::getQueries(),
                    BlackoutDateQuery::getQueries(),
                    ReportSummaryQuery::getQueries()
                );
            }
        );

        Event::on(
            Gql::class,
            Gql::EVENT_REGISTER_GQL_MUTATIONS,
            function(RegisterGqlMutationsEvent $event) {
                $event->mutations = array_merge(
                    $event->mutations,
                    ReservationMutations::getMutations(),
                    QuantityMutations::getMutations(),
                    WaitlistMutations::getMutations()
                );
            }
        );

        Event::on(
            Gql::class,
            Gql::EVENT_REGISTER_GQL_SCHEMA_COMPONENTS,
            function(RegisterGqlSchemaComponentsEvent $event) {
                $event->queries['Booked'] = [
                    'bookedServices:read' => ['label' => Craft::t('booked', 'graphql.queryServices')],
                    'bookedReservations:read' => ['label' => Craft::t('booked', 'graphql.queryReservations')],
                    'bookedEmployees:read' => ['label' => Craft::t('booked', 'graphql.queryEmployees')],
                    'bookedServiceExtras:read' => ['label' => Craft::t('booked', 'graphql.queryServiceExtras')],
                    'bookedSchedules:read' => ['label' => Craft::t('booked', 'graphql.querySchedules')],
                    'bookedLocations:read' => ['label' => Craft::t('booked', 'graphql.queryLocations')],
                    'bookedResources:read' => ['label' => Craft::t('booked', 'graphql.queryResources')],
                    'bookedEventDates:read' => ['label' => Craft::t('booked', 'graphql.queryEventDates')],
                    'bookedBlackoutDates:read' => ['label' => Craft::t('booked', 'graphql.queryBlackoutDates')],
                    'bookedReports:read' => ['label' => Craft::t('booked', 'graphql.queryReports')],
                ];

                $event->mutations['Booked'] = [
                    'bookedReservations:create' => ['label' => Craft::t('booked', 'graphql.createReservations')],
                    'bookedReservations:update' => ['label' => Craft::t('booked', 'graphql.updateReservations')],
                    'bookedReservations:cancel' => ['label' => Craft::t('booked', 'graphql.cancelReservations')],
                ];
            }
        );
    }

    public function getServiceExtra(): \anvildev\booked\services\ServiceExtraService
    {
        return $this->get('serviceExtra');
    }

    public function getServiceLocation(): \anvildev\booked\services\ServiceLocationService
    {
        return $this->get('serviceLocation');
    }

    public function getResources(): \anvildev\booked\services\ResourceService
    {
        return $this->get('resources');
    }

    public function getCaptcha(): \anvildev\booked\services\CaptchaService
    {
        return $this->get('captcha');
    }

    public function getScheduleAssignment(): \anvildev\booked\services\ScheduleAssignmentService
    {
        return $this->get('scheduleAssignment');
    }

    public function getAudit(): \anvildev\booked\services\AuditService
    {
        return $this->get('audit');
    }

    public function getPermission(): \anvildev\booked\services\PermissionService
    {
        return $this->get('permission');
    }

    public function getCommerce(): \anvildev\booked\services\CommerceService
    {
        return $this->get('commerce');
    }

    public function getTwilioSms(): \anvildev\booked\services\TwilioSmsService
    {
        return $this->get('twilioSms');
    }

    public function getWebhook(): \anvildev\booked\services\WebhookService
    {
        return $this->get('webhook');
    }

    public function getWaitlist(): \anvildev\booked\services\WaitlistService
    {
        return $this->get('waitlist');
    }

    public function getMaintenance(): \anvildev\booked\services\MaintenanceService
    {
        return $this->get('maintenance');
    }

    public function getReports(): \anvildev\booked\services\ReportsService
    {
        return $this->get('reports');
    }

    public function getDashboard(): \anvildev\booked\services\DashboardService
    {
        return $this->get('dashboard');
    }

    public function getRefund(): \anvildev\booked\services\RefundService
    {
        return $this->get('refund');
    }

    public function getCustomers(): \anvildev\booked\services\CustomerService
    {
        return $this->get('customers');
    }

    public function getRefundPolicy(): \anvildev\booked\services\RefundPolicyService
    {
        return $this->get('refundPolicy');
    }

    public function getMutex(): \anvildev\booked\services\MutexFactory
    {
        return $this->get('mutex');
    }

    private function registerCalendarSyncListeners(): void
    {
        Event::on(
            \anvildev\booked\services\CalendarSyncService::class,
            \anvildev\booked\services\CalendarSyncService::EVENT_AFTER_CALENDAR_SYNC,
            function(\anvildev\booked\events\AfterCalendarSyncEvent $event) {
                if ($event->success && $event->externalEventId) {
                    $column = match ($event->provider) {
                        'google' => 'googleEventId',
                        'outlook' => 'outlookEventId',
                        default => null,
                    };

                    if ($column === null) {
                        return;
                    }

                    try {
                        \Craft::$app->db->createCommand()->update(
                            '{{%booked_reservations}}',
                            [$column => $event->externalEventId],
                            ['id' => $event->reservation->id],
                        )->execute();
                    } catch (\Throwable $e) {
                        \Craft::error("Failed to save calendar event ID for reservation #{$event->reservation->id}: {$e->getMessage()}", __METHOD__);
                    }
                }
            }
        );
    }

    private function registerVirtualMeetingListeners(): void
    {
        Event::on(
            \anvildev\booked\services\BookingService::class,
            \anvildev\booked\services\BookingService::EVENT_AFTER_BOOKING_CANCEL,
            function(\anvildev\booked\events\AfterBookingCancelEvent $event) {
                if ($event->success) {
                    $this->getVirtualMeeting()->deleteMeeting($event->reservation);
                }
            }
        );

        Event::on(
            \anvildev\booked\services\BookingService::class,
            \anvildev\booked\services\BookingService::EVENT_AFTER_BOOKING_SAVE,
            function(\anvildev\booked\events\AfterBookingSaveEvent $event) {
                if ($event->success && !$event->isNew) {
                    $this->getVirtualMeeting()->updateMeeting($event->reservation);
                }
            }
        );
    }

    /**
     * Forget the memoized resource requirements and employee-less answers
     * (#181). They hold for one request; a long-running process (the MCP stdio
     * server, a queue listener) calls this at each tool call or job.
     */
    public function clearResourceMemos(): void
    {
        $this->getResources()->clearRequirementsCache();
        $this->getBooking()->clearEmployeeLessCache();
    }

    /** The memos depend on services, resources and the enabled employees of a service. */
    private function registerResourceMemoListeners(): void
    {
        $clear = fn() => $this->clearResourceMemos();
        foreach ([\anvildev\booked\elements\Employee::class, \anvildev\booked\elements\BookableResource::class, \anvildev\booked\elements\Service::class] as $class) {
            foreach ([\craft\base\Element::EVENT_AFTER_SAVE, \craft\base\Element::EVENT_AFTER_DELETE, \craft\base\Element::EVENT_AFTER_RESTORE] as $name) {
                Event::on($class, $name, $clear);
            }
        }
        // GC hard-deletes elements with SQL, without their events.
        Event::on(\craft\services\Gc::class, \craft\services\Gc::EVENT_RUN, $clear);
        // A queue listener runs many jobs in one process.
        Event::on(\yii\queue\Queue::class, \yii\queue\Queue::EVENT_BEFORE_EXEC, $clear);
    }

    private function registerWebhookListeners(): void
    {
        Event::on(
            \anvildev\booked\services\BookingService::class,
            \anvildev\booked\services\BookingService::EVENT_AFTER_BOOKING_SAVE,
            function(\anvildev\booked\events\AfterBookingSaveEvent $event) {
                if ($event->success) {
                    $this->getReports()->invalidateReportCaches();
                    if ($event->isNew) {
                        // Skip webhook for pending Commerce reservations — fire on order completion instead
                        if ($event->reservation->getStatus() !== \anvildev\booked\records\ReservationRecord::STATUS_PENDING) {
                            $this->getWebhook()->dispatch(
                                \anvildev\booked\services\WebhookService::EVENT_BOOKING_CREATED,
                                $event->reservation
                            );
                        }
                    } else {
                        $this->getWebhook()->dispatch(
                            \anvildev\booked\services\WebhookService::EVENT_BOOKING_UPDATED,
                            $event->reservation
                        );

                        // An update can move the reservation's date/time (customer
                        // self-service reschedule, or a staff drag-reschedule in the
                        // CP calendar) — an already-synced external calendar event
                        // needs to follow, the same way a quantity change already
                        // re-syncs it. Safe to call unconditionally: the job itself
                        // no-ops when the employee has no connected calendar.
                        try {
                            $this->calendarSync->queueCalendarUpdate($event->reservation->getId());
                        } catch (\Throwable $e) {
                            Craft::error(
                                "Failed to queue calendar update for reservation #{$event->reservation->getId()}: " . $e->getMessage(),
                                __METHOD__,
                            );
                        }

                        // Customer notification for an actual reschedule — gated on
                        // isReschedule (not every update: a notes-only or
                        // status-only edit must not send a "rescheduled" email).
                        // Fired here rather than from the caller so both reschedule
                        // entry points — the customer manage link and the CP's drag
                        // calendar — notify the customer the same way, instead of
                        // only the one that happened to queue it itself (#136).
                        if ($event->isReschedule) {
                            try {
                                $this->bookingNotification->queueRescheduledNotification(
                                    $event->reservation->getId(),
                                    (string) $event->previousBookingDate,
                                    (string) $event->previousStartTime,
                                );
                            } catch (\Throwable $e) {
                                Craft::error(
                                    "Failed to queue rescheduled notification for reservation #{$event->reservation->getId()}: " . $e->getMessage(),
                                    __METHOD__,
                                );
                            }
                        }
                    }
                }
            }
        );

        Event::on(
            \anvildev\booked\services\BookingService::class,
            \anvildev\booked\services\BookingService::EVENT_AFTER_BOOKING_CANCEL,
            function(\anvildev\booked\events\AfterBookingCancelEvent $event) {
                if ($event->success) {
                    $this->getReports()->invalidateReportCaches();
                    $this->getWebhook()->dispatch(
                        \anvildev\booked\services\WebhookService::EVENT_BOOKING_CANCELLED,
                        $event->reservation,
                        ['cancellation' => ['reason' => $event->reason ?? null]]
                    );
                }
            }
        );

        Event::on(
            \craft\services\Gc::class,
            \craft\services\Gc::EVENT_RUN,
            function(\yii\base\Event $event) {
                // GC hard-deletes trashed services with SQL, without afterDelete(),
                // so their reservation field layouts would stay (#197).
                /** @var \craft\services\Gc $gc */
                $gc = $event->sender;
                $gc->deleteOrphanedFieldLayouts(\anvildev\booked\elements\Reservation::class, '{{%booked_services}}', 'reservationFieldLayoutId');
                // GC hard-deleted elements with SQL, so blackout scopes may be gone (#202).
                $this->getBlackoutDate()->deactivateLostScopes();

                $results = $this->getMaintenance()->runAll();
                $total = array_sum(array_filter($results, 'is_int'));
                if ($total > 0) {
                    Craft::info("Maintenance cleanup completed: " . json_encode($results), __METHOD__);
                }
            }
        );
    }
}
