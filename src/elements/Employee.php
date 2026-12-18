<?php

namespace anvildev\booked\elements;

use anvildev\booked\elements\db\EmployeeQuery;
use anvildev\booked\elements\traits\HasWeeklySchedule;
use anvildev\booked\records\EmployeeRecord;
use anvildev\booked\traits\HasEnabledStatus;
use anvildev\booked\validators\LegacyElementRules;
use Craft;
use craft\base\Element;
use craft\elements\actions\Delete;
use craft\elements\actions\SetStatus;
use craft\elements\User;
use craft\helpers\Html;
use CraftCms\RulesetValidation\Attributes\Ruleset;

#[Ruleset(LegacyElementRules::class)]
class Employee extends Element
{
    use \anvildev\booked\elements\traits\ScopesBlackoutDates;
    use HasEnabledStatus;
    use HasWeeklySchedule;

    public ?int $userId = null;
    public ?int $locationId = null;
    public ?string $email = null;
    // Craft 6-only: property hooks replace the Craft 5 init()-based
    // normalization below - see Schedule::$workingHours for the full
    // explanation (init() is never called at all under Craft 6;
    // MIGRATION_PLAN.md finding #15).
    public array $workingHours = [] {
        set(array | string | null $value) {
            $this->workingHours = $this->normalizeWorkingHours($value);
        }
    }

    public array $serviceIds = [] {
        set(array | string | null $value) {
            $this->serviceIds = is_string($value) ? (json_decode($value, true) ?? []) : ($value ?? []);
        }
    }

    private ?User $_user = null;
    private ?Location $_location = null;

    public static function displayName(): string
    {
        return Craft::t('booked', 'element.employee');
    }
    public static function pluralDisplayName(): string
    {
        return Craft::t('booked', 'element.employees');
    }
    public static function refHandle(): ?string
    {
        return 'bookedEmployee';
    }
    public static function gqlTypeNameByContext(mixed $context): string
    {
        return 'BookedEmployee';
    }
    public function getGqlTypeName(): string
    {
        return static::gqlTypeNameByContext(null);
    }
    public static function hasTitles(): bool
    {
        return true;
    }
    /** @return EmployeeQuery */
    public static function find(): EmployeeQuery
    {
        return new EmployeeQuery(static::class);
    }

    protected static function defineActions(?string $source = null): array
    {
        return [SetStatus::class, Delete::class];
    }

    protected static function defineExporters(string $source): array
    {
        $exporters = parent::defineExporters($source);
        $exporters[] = exporters\EmployeeScheduleCsvExporter::class;
        return $exporters;
    }

    protected static function defineSources(string $context): array
    {
        return [['key' => '*', 'label' => Craft::t('booked', 'element.allEmployees'), 'defaultSort' => ['title', 'asc']]];
    }

    protected static function defineTableAttributes(): array
    {
        return [
            'title' => ['label' => Craft::t('app', 'Title')],
            'user' => ['label' => Craft::t('booked', 'labels.user')],
            'location' => ['label' => Craft::t('booked', 'labels.location')],
            'dateCreated' => ['label' => Craft::t('app', 'Date Created')],
            'serviceIds' => ['label' => Craft::t('booked', 'labels.services')],
        ];
    }

    protected static function defineDefaultTableAttributes(string $source): array
    {
        return ['user', 'location'];
    }

    protected static function defineSearchableAttributes(): array
    {
        return ['email'];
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
                'label' => Craft::t('app', 'Date Created'),
                'orderBy' => 'elements.dateCreated',
                'attribute' => 'dateCreated',
            ],
        ];
    }

    public static function eagerLoadingMap(array $sourceElements, string $handle): array|null|false
    {
        if ($handle === 'user' || $handle === 'location') {
            $prop = $handle === 'user' ? 'userId' : 'locationId';
            $elementType = $handle === 'user' ? User::class : Location::class;
            $map = [];
            foreach ($sourceElements as $el) {
                if ($el->$prop) {
                    $map[] = ['source' => $el->id, 'target' => $el->$prop];
                }
            }
            return ['elementType' => $elementType, 'map' => $map];
        }
        return parent::eagerLoadingMap($sourceElements, $handle);
    }

    // $plan is intentionally untyped: its class moved namespaces in Craft 6,
    // and an overriding method's parameter type can't narrow below the base
    // class's own type, so no single type-hint satisfies both Craft 5 and 6.
    public function setEagerLoadedElements(string $handle, array $elements, $plan): void
    {
        switch ($handle) {
            case 'user':
                $el = $elements[0] ?? null;
                $this->_user = $el instanceof User ? $el : null;
                break;
            case 'location':
                $el = $elements[0] ?? null;
                $this->_location = $el instanceof Location ? $el : null;
                break;
            default:
                parent::setEagerLoadedElements($handle, $elements, $plan);
        }
    }

    protected function defineRules(): array
    {
        return [
            [['userId', 'locationId'], 'integer'],
            [['email'], 'email', 'skipOnEmpty' => true],
            [['email'], 'string', 'max' => 255],
            [['email'], 'safe'],
        ];
    }

    protected function attributeHtml(string $attribute): string
    {
        $dash = Html::tag('span', '–', ['class' => 'light']);
        return match ($attribute) {
            'user' => ($u = $this->getUser()) ? Html::encode($u->getName()) : $dash,
            'location' => ($l = $this->getLocation()) ? Html::encode($l->title) : $dash,
            'serviceIds' => ($s = $this->getServices())
                ? implode(', ', array_map(fn($svc) => Html::encode($svc->title), $s))
                : $dash,
            default => parent::attributeHtml($attribute),
        };
    }

    protected function cpEditUrl(): ?string
    {
        return 'booked/employees/' . $this->id;
    }
    public function canDuplicate(User $user): bool
    {
        return true;
    }

    public function canView(User $user): bool
    {
        return $user->admin || $this->userId === $user->id || $user->can('booked-manageEmployees');
    }

    public function canSave(User $user): bool
    {
        return $user->admin || $user->can('booked-manageEmployees');
    }

    public function canDelete(User $user): bool
    {
        return $user->admin || $user->can('booked-manageEmployees');
    }

    public function afterSave(bool $isNew): void
    {
        $record = $isNew ? new EmployeeRecord() : (EmployeeRecord::findOne($this->id)
            ?? throw new \Exception('Invalid employee ID: ' . $this->id));
        if ($isNew) {
            $record->id = (int)$this->id;
        }

        $record->userId = $this->userId;
        $record->locationId = $this->locationId;
        $record->email = $this->email;

        $record->workingHours = $this->normalizeWorkingHours($this->workingHours);

        $sids = is_string($this->serviceIds) ? json_decode($this->serviceIds, true) : $this->serviceIds;
        $record->serviceIds = !empty($sids) ? $sids : null;

        $record->save(false);
        parent::afterSave($isNew);
    }

    public function beforeDelete(): bool
    {
        if (!parent::beforeDelete()) {
            return false;
        }
        $this->rememberScopedBlackouts();

        return true;
    }

    public function afterDelete(): void
    {
        // Only a hard delete removes the data. A soft delete keeps it for a
        // restore; Craft's garbage collection cascades it later (#197).
        if ($this->hardDelete) {
            EmployeeRecord::findOne($this->id)?->delete();
            \Craft::$app->db->createCommand()->delete('{{%booked_employee_managers}}', ['or', ['employeeId' => $this->id], ['managedEmployeeId' => $this->id]])->execute();
        }
        $this->deactivateLostBlackouts();
        parent::afterDelete();
    }

    public function extraFields(): array
    {
        return [
            'user' => 'getUser',
            'location' => 'getLocation',
            'services' => 'getServices',
            'schedules' => 'getSchedules',
            'serviceIds' => 'getServiceIds',
        ];
    }

    public function getScheduleData(): ?array
    {
        return is_array($this->workingHours) ? $this->workingHours : null;
    }

    /** @return int[] */
    public function getServiceIds(): array
    {
        $ids = is_string($this->serviceIds) ? (json_decode($this->serviceIds, true) ?? []) : ($this->serviceIds ?? []);
        return array_map('intval', $ids);
    }

    public function hasService(int $serviceId): bool
    {
        return in_array($serviceId, $this->getServiceIds(), true);
    }

    public function getUser(): ?User
    {
        if ($this->_user === null && $this->userId) {
            $this->_user = Craft::$app->users->getUserById($this->userId);
        }
        return $this->_user;
    }

    public function getLocation(): ?Location
    {
        if ($this->_location === null && $this->locationId) {
            $this->_location = Location::find()->id($this->locationId)->siteId('*')->one();
        }
        return $this->_location;
    }

    /** @return Service[] */
    public function getServices(): array
    {
        return ($ids = $this->getServiceIds()) ? Service::find()->id($ids)->siteId('*')->status(null)->all() : [];
    }

    /** @return Schedule[] */
    public function getSchedules(): array
    {
        return $this->id ? Schedule::find()->employeeId($this->id)->siteId('*')->status(null)->all() : [];
    }

    /** @return Schedule[] */
    public function getEnabledSchedules(): array
    {
        return $this->id ? Schedule::find()->employeeId($this->id)->siteId('*')->enabled()->all() : [];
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
