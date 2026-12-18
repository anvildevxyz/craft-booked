<?php

namespace anvildev\booked\elements;

use anvildev\booked\elements\db\ServiceQuery;
use anvildev\booked\elements\traits\HasWeeklySchedule;
use anvildev\booked\records\ReservationRecord;
use anvildev\booked\records\ServiceRecord;
use anvildev\booked\traits\HasElementPermissions;
use anvildev\booked\traits\HasEnabledStatus;
use anvildev\booked\traits\HasPropagation;
use anvildev\booked\validators\LegacyElementRules;
use Craft;
use craft\base\Element;
use craft\elements\actions\Delete;
use craft\elements\actions\SetStatus;
use craft\elements\User;
use craft\helpers\Html;
use craft\models\FieldLayout;
use CraftCms\RulesetValidation\Attributes\Ruleset;

#[Ruleset(LegacyElementRules::class)]
class Service extends Element
{
    use HasEnabledStatus;
    use HasElementPermissions;
    use HasPropagation;
    use HasWeeklySchedule;

    public ?string $description = null;
    public ?int $duration = null;
    public string $durationType = 'minutes';
    public string $pricingMode = 'flat';
    public ?int $minDays = null;
    public ?int $maxDays = null;
    public ?int $bufferBefore = null;
    public ?int $bufferAfter = null;
    public ?float $price = null;
    public ?string $virtualMeetingProvider = null;
    public ?int $minTimeBeforeBooking = null;
    public ?int $timeSlotLength = null;
    public array|string|null $availabilitySchedule = null;
    public bool $customerLimitEnabled = false;
    public ?int $customerLimitCount = null;
    public ?string $customerLimitPeriod = null;
    public ?string $customerLimitPeriodType = null;
    public ?bool $enableWaitlist = null;
    public bool $allowCancellation = true;
    public ?int $cancellationPolicyHours = null;
    public bool $allowRefund = false;
    public array|string|null $refundTiers = null;
    public ?int $taxCategoryId = null;
    public ?string $deletedAt = null;
    public ?int $reservationFieldLayoutId = null;

    private ?FieldLayout $_reservationFieldLayout = null;

    public function isDayService(): bool
    {
        return $this->durationType === 'days' || $this->durationType === 'flexible_days';
    }

    public function isFlexibleDayService(): bool
    {
        return $this->durationType === 'flexible_days';
    }

    /**
     * The field layout for this service's custom booking questions (#146).
     *
     * Distinct from the element's own inherited `fieldLayoutId`/
     * `getFieldLayout()` (reserved for Service's own future custom fields,
     * unused today) — this layout belongs to Reservation, via
     * Reservation::getFieldLayout() resolving to whichever service was
     * booked. Always returns a layout, creating an empty one on the fly so
     * the CP designer always has something to render.
     */
    public function getReservationFieldLayout(): FieldLayout
    {
        if ($this->_reservationFieldLayout !== null) {
            return $this->_reservationFieldLayout;
        }

        if ($this->reservationFieldLayoutId) {
            $layout = Craft::$app->getFields()->getLayoutById($this->reservationFieldLayoutId);
            if ($layout !== null) {
                return $this->_reservationFieldLayout = $layout;
            }
        }

        return $this->_reservationFieldLayout = new FieldLayout(['type' => Reservation::class]);
    }

    public function setReservationFieldLayout(FieldLayout $layout): void
    {
        $layout->type = Reservation::class;
        $this->_reservationFieldLayout = $layout;
    }

    public function isPerUnitPricing(): bool
    {
        return $this->pricingMode === 'per_unit';
    }

    public function getDurationLabel(): string
    {
        if ($this->duration === null) {
            return '';
        }

        if ($this->isDayService()) {
            $unit = $this->duration === 1
                ? \Craft::t('booked', 'labels.day')
                : \Craft::t('booked', 'labels.days');
        } else {
            $unit = \Craft::t('booked', 'labels.min');
        }

        return $this->duration . ' ' . $unit;
    }

    public function softDelete(): void
    {
        $this->deletedAt = (new \DateTime('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');
    }

    public function isSoftDeleted(): bool
    {
        return $this->deletedAt !== null;
    }

    public function beforeDelete(): bool
    {
        if (!parent::beforeDelete()) {
            return false;
        }

        $activeCount = $this->getActiveReservationCount();

        if ($activeCount > 0) {
            $this->addError('id', Craft::t('booked', 'error.cannotDeleteServiceWithReservations', ['count' => $activeCount]));
            return false;
        }

        return true;
    }

    public function canDelete(User $user): bool
    {
        return ($user->admin || $user->can($this->permissionKey()))
            && $this->getActiveReservationCount() === 0;
    }

    public static function displayName(): string
    {
        return Craft::t('booked', 'labels.service');
    }

    public static function pluralDisplayName(): string
    {
        return Craft::t('booked', 'labels.services');
    }

    public static function refHandle(): ?string
    {
        return 'bookedService';
    }

    public static function gqlTypeNameByContext(mixed $context): string
    {
        return 'BookedService';
    }

    public function getGqlTypeName(): string
    {
        return static::gqlTypeNameByContext(null);
    }

    public static function createCondition(): \craft\elements\conditions\ElementConditionInterface
    {
        return \Craft::createObject(conditions\ServiceCondition::class, [static::class]);
    }

    public static function hasTitles(): bool
    {
        return true;
    }
    public static function isLocalized(): bool
    {
        return true;
    }
    /** @return ServiceQuery */
    public static function find(): ServiceQuery
    {
        return new ServiceQuery(static::class);
    }

    protected static function defineActions(?string $source = null): array
    {
        return [SetStatus::class, Delete::class];
    }

    protected static function defineExporters(string $source): array
    {
        $exporters = parent::defineExporters($source);
        $exporters[] = exporters\ServiceCatalogCsvExporter::class;
        return $exporters;
    }

    protected function decodeAvailabilitySchedule(): void
    {
        if (is_string($this->availabilitySchedule) && $this->availabilitySchedule !== '') {
            $decoded = json_decode($this->availabilitySchedule, true);
            if (json_last_error() === JSON_ERROR_NONE) {
                $this->availabilitySchedule = $decoded;
            }
        }
    }

    protected static function defineSources(string $context): array
    {
        return [['key' => '*', 'label' => Craft::t('booked', 'element.allServices')]];
    }

    protected static function defineTableAttributes(): array
    {
        return [
            'title' => ['label' => Craft::t('app', 'Title')],
            'duration' => ['label' => Craft::t('booked', 'labels.duration')],
            'price' => ['label' => Craft::t('booked', 'labels.price')],
            'timeSlotLength' => ['label' => Craft::t('booked', 'labels.timeSlotLength')],
            'dateCreated' => ['label' => Craft::t('app', 'Date Created')],
        ];
    }

    protected static function defineDefaultTableAttributes(string $source): array
    {
        return ['title', 'duration', 'price', 'timeSlotLength'];
    }

    protected static function defineSearchableAttributes(): array
    {
        return ['description'];
    }

    protected static function defineSortOptions(): array
    {
        return [
            [
                'label' => Craft::t('app', 'Title'),
                'orderBy' => 'elements_sites.title',
                'attribute' => 'title',
            ],
            [
                'label' => Craft::t('booked', 'labels.duration'),
                'orderBy' => 'booked_services.duration',
                'attribute' => 'duration',
            ],
            [
                'label' => Craft::t('booked', 'labels.price'),
                'orderBy' => 'booked_services.price',
                'attribute' => 'price',
            ],
            [
                'label' => Craft::t('app', 'Date Created'),
                'orderBy' => 'elements.dateCreated',
                'attribute' => 'dateCreated',
            ],
        ];
    }


    protected function attributeHtml(string $attribute): string
    {
        $dash = Html::tag('span', '–', ['class' => 'light']);
        return match ($attribute) {
            'duration' => $this->duration !== null ? Html::encode($this->getDurationLabel()) : $dash,
            'price' => $this->price !== null ? Craft::$app->formatter->asCurrency($this->price) : $dash,
            default => parent::attributeHtml($attribute),
        };
    }

    protected function cpEditUrl(): ?string
    {
        return 'booked/services/' . $this->id;
    }

    protected function defineRules(): array
    {
        return [
            [['description'], 'string'],
            [['duration'], 'required', 'when' => fn($model) => $model->durationType !== 'flexible_days'],
            [['duration'], 'integer', 'min' => 1],
            [['durationType'], 'in', 'range' => ['minutes', 'days', 'flexible_days']],
            [['pricingMode'], 'in', 'range' => ['flat', 'per_unit']],
            [['minDays'], 'required', 'when' => fn($model) => $model->durationType === 'flexible_days'],
            [['minDays'], 'integer', 'min' => 1, 'when' => fn($model) => $model->durationType === 'flexible_days'],
            [['maxDays'], 'required', 'when' => fn($model) => $model->durationType === 'flexible_days'],
            [['maxDays'], 'integer', 'min' => 1, 'when' => fn($model) => $model->durationType === 'flexible_days'],
            [['maxDays'], 'compare', 'compareAttribute' => 'minDays', 'operator' => '>=', 'type' => 'number', 'when' => fn($model) => $model->durationType === 'flexible_days'],
            [['bufferBefore', 'bufferAfter'], 'integer', 'min' => 0],
            [['price'], 'number', 'min' => 0],
            [['virtualMeetingProvider'], 'string'],
            [['minTimeBeforeBooking'], 'integer', 'min' => 0],
            [['timeSlotLength'], 'integer', 'min' => 5],
            [['customerLimitEnabled'], 'boolean'],
            [['customerLimitCount'], 'integer', 'min' => 1],
            [['customerLimitPeriod'], 'string', 'max' => 20],
            [['customerLimitPeriodType'], 'in', 'range' => ['fixed', 'rolling']],
            [['enableWaitlist'], 'boolean'],
            [['allowCancellation'], 'boolean'],
            [['cancellationPolicyHours'], 'integer', 'min' => 0],
            [['allowRefund'], 'boolean'],
            [['taxCategoryId'], 'integer', 'skipOnEmpty' => true],
        ];
    }

    private function getActiveReservationCount(): int
    {
        return (int)ReservationRecord::find()
            ->where(['serviceId' => $this->id])
            ->andWhere(['not', ['status' => ReservationRecord::STATUS_CANCELLED]])
            ->count();
    }

    public function canDuplicate(User $user): bool
    {
        return true;
    }

    public function afterPopulate(): void
    {
        parent::afterPopulate();
        $this->decodeAvailabilitySchedule();
        if (is_string($this->refundTiers)) {
            $this->refundTiers = json_decode($this->refundTiers, true);
        }
    }

    protected function permissionKey(): string
    {
        return 'booked-manageServices';
    }

    /**
     * Persists a pending reservation field layout (set via
     * setReservationFieldLayout()) before the element itself saves, so
     * reservationFieldLayoutId is already resolved by the time afterSave()
     * syncs it onto the record. Same call CP settings pages such as
     * TagsController::actionSaveTagGroup() already make to save a field
     * layout owned by something other than the element being edited.
     */
    public function beforeSave(bool $isNew): bool
    {
        if ($this->_reservationFieldLayout !== null) {
            Craft::$app->getFields()->saveLayout($this->_reservationFieldLayout);
            $this->reservationFieldLayoutId = $this->_reservationFieldLayout->id;
        }

        return parent::beforeSave($isNew);
    }

    public function afterSave(bool $isNew): void
    {
        if (!$this->propagating) {
            $record = (!$isNew ? ServiceRecord::findOne($this->id) : null) ?? new ServiceRecord();
            if (!$record->id) {
                $record->id = (int)$this->id;
            }

            $record->propagationMethod = $this->propagationMethod->value;
            $record->description = $this->description;
            $record->durationType = $this->durationType;
            $record->pricingMode = $this->pricingMode;
            $record->minDays = $this->minDays;
            $record->maxDays = $this->maxDays;
            $record->duration = $this->duration;
            $record->bufferBefore = $this->bufferBefore;
            $record->bufferAfter = $this->bufferAfter;
            $record->price = $this->price;
            $record->allowCancellation = $this->allowCancellation;
            $record->cancellationPolicyHours = $this->cancellationPolicyHours;
            $record->allowRefund = $this->allowRefund;
            $record->refundTiers = $this->refundTiers ? json_encode($this->refundTiers) : null;
            $record->virtualMeetingProvider = $this->virtualMeetingProvider;
            $record->minTimeBeforeBooking = $this->minTimeBeforeBooking;
            $record->timeSlotLength = $this->timeSlotLength;
            $record->customerLimitEnabled = $this->customerLimitEnabled;
            $record->customerLimitCount = $this->customerLimitCount;
            $record->customerLimitPeriod = $this->customerLimitPeriod;
            $record->customerLimitPeriodType = $this->customerLimitPeriodType;
            $record->enableWaitlist = $this->enableWaitlist;
            $record->taxCategoryId = $this->taxCategoryId;
            $record->reservationFieldLayoutId = $this->reservationFieldLayoutId;
            $record->deletedAt = $this->deletedAt;
            $record->availabilitySchedule = match (true) {
                is_array($this->availabilitySchedule) => $this->availabilitySchedule,
                is_string($this->availabilitySchedule) => json_decode($this->availabilitySchedule, true),
                default => null,
            };
            $record->save(false);
        }
        parent::afterSave($isNew);
    }

    public function afterDelete(): void
    {
        // Only a hard delete removes the data. A soft delete keeps it for a
        // restore; Craft's garbage collection cascades it later (#197).
        if ($this->hardDelete) {
            if ($this->reservationFieldLayoutId) {
                Craft::$app->getFields()->deleteLayoutById($this->reservationFieldLayoutId);
            }
            ServiceRecord::findOne($this->id)?->delete();
        }
        parent::afterDelete();
    }

    public function hasAvailabilitySchedule(): bool
    {
        return $this->id && !empty(
            \anvildev\booked\Booked::getInstance()->getScheduleAssignment()->getSchedulesForService($this->id)
        );
    }

    public function getScheduleData(): ?array
    {
        $s = is_string($this->availabilitySchedule) ? json_decode($this->availabilitySchedule, true) : $this->availabilitySchedule;
        return is_array($s) ? $s : null;
    }

    public function extraFields(): array
    {
        return [
            'schedules' => 'getSchedules',
            'hasAvailabilitySchedule' => 'hasAvailabilitySchedule',
        ];
    }

    /** @return Schedule[] */
    public function getSchedules(): array
    {
        return $this->id ? \anvildev\booked\Booked::getInstance()->scheduleAssignment->getSchedulesForService($this->id) : [];
    }

    // Craft 6-only: getErrors()/hasErrors()/addError() are no longer real
    // declared methods on the base Element/Component — the adapter only
    // backfills them as dynamic runtime macros (__call()-based). The legacy
    // defineRules() validation bridge
    // (anvildev\booked\validators\LegacyElementRules) checks method_exists()
    // before forwarding a validator's errors, which is blind to
    // __call()-based macros — so without a real override here, every
    // defineRules() validation error on this element is silently swallowed.
    // Mirrors Reservation's own override, added for an unrelated reason
    // (ReservationInterface's `implements` check) in an earlier fix.
    // Not dual-compatible: errors() doesn't exist on Craft 5.
    public function getErrors(?string $attribute = null): array
    {
        return $attribute === null ? $this->errors()->getMessages() : $this->errors()->get($attribute);
    }

    public function hasErrors(?string $attribute = null): bool
    {
        return $attribute === null ? $this->errors()->isNotEmpty() : $this->errors()->has($attribute);
    }

    public function addError(string $attribute, string $error = ''): void
    {
        $this->errors()->add($attribute, $error);
    }
}
