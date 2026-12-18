<?php

namespace anvildev\booked\elements;

use anvildev\booked\elements\db\LocationQuery;
use anvildev\booked\records\LocationRecord;
use anvildev\booked\traits\HasElementPermissions;
use anvildev\booked\traits\HasEnabledStatus;
use anvildev\booked\validators\LegacyElementRules;
use Craft;
use craft\base\Element;
use craft\elements\actions\Delete;
use craft\elements\actions\SetStatus;
use craft\elements\User;
use CraftCms\RulesetValidation\Attributes\Ruleset;

#[Ruleset(LegacyElementRules::class)]
class Location extends Element
{
    use \anvildev\booked\elements\traits\ScopesBlackoutDates;
    use HasEnabledStatus;
    use HasElementPermissions;

    public ?string $timezone = null;
    public ?string $addressLine1 = null;
    public ?string $addressLine2 = null;
    public ?string $locality = null;
    public ?string $administrativeArea = null;
    public ?string $postalCode = null;
    public ?string $countryCode = null;

    public static function displayName(): string
    {
        return Craft::t('booked', 'element.location');
    }
    public static function pluralDisplayName(): string
    {
        return Craft::t('booked', 'element.locations');
    }
    public static function refHandle(): ?string
    {
        return 'bookedLocation';
    }
    public static function gqlTypeNameByContext(mixed $context): string
    {
        return 'BookedLocation';
    }
    public function getGqlTypeName(): string
    {
        return static::gqlTypeNameByContext(null);
    }
    public static function hasTitles(): bool
    {
        return true;
    }
    public function canDuplicate(User $user): bool
    {
        return true;
    }

    /** @return LocationQuery */
    public static function find(): LocationQuery
    {
        return new LocationQuery(static::class);
    }

    protected static function defineActions(?string $source = null): array
    {
        return [SetStatus::class, Delete::class];
    }

    protected static function defineSources(string $context): array
    {
        return [['key' => '*', 'label' => Craft::t('booked', 'element.allLocations'), 'defaultSort' => ['title', 'asc']]];
    }

    protected static function defineTableAttributes(): array
    {
        return [
            'timezone' => ['label' => Craft::t('booked', 'labels.timezone')],
            'dateCreated' => ['label' => Craft::t('app', 'Date Created')],
        ];
    }

    protected static function defineDefaultTableAttributes(string $source): array
    {
        return ['title', 'timezone'];
    }

    protected static function defineSearchableAttributes(): array
    {
        return ['addressLine1', 'addressLine2', 'locality', 'administrativeArea', 'postalCode', 'countryCode'];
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
                'label' => Craft::t('booked', 'labels.timezone'),
                'orderBy' => 'booked_locations.timezone',
                'attribute' => 'timezone',
            ],
            [
                'label' => Craft::t('app', 'Date Created'),
                'orderBy' => 'elements.dateCreated',
                'attribute' => 'dateCreated',
            ],
        ];
    }

    protected function permissionKey(): string
    {
        return 'booked-manageLocations';
    }

    protected function defineRules(): array
    {
        return [
            [['timezone', 'addressLine1', 'addressLine2', 'locality', 'administrativeArea', 'postalCode', 'countryCode'], 'string'],
            [['timezone'], 'string', 'max' => 50],
            [['postalCode'], 'string', 'max' => 20],
            [['countryCode'], 'string', 'max' => 2],
            [['addressLine1', 'addressLine2', 'locality', 'administrativeArea'], 'string', 'max' => 255],
        ];
    }

    protected function cpEditUrl(): ?string
    {
        return 'booked/locations/' . $this->id;
    }

    public function getAddress(): string
    {
        return implode(', ', array_filter([
            $this->addressLine1, $this->addressLine2, $this->locality,
            $this->administrativeArea, $this->postalCode, $this->countryCode,
        ]));
    }

    public function afterSave(bool $isNew): void
    {
        $record = $isNew ? new LocationRecord() : (LocationRecord::findOne($this->id)
            ?? throw new \Exception('Invalid location ID: ' . $this->id));
        if ($isNew) {
            $record->id = (int)$this->id;
        }

        $record->timezone = $this->timezone;
        $record->addressLine1 = $this->addressLine1;
        $record->addressLine2 = $this->addressLine2;
        $record->locality = $this->locality;
        $record->administrativeArea = $this->administrativeArea;
        $record->postalCode = $this->postalCode;
        $record->countryCode = $this->countryCode;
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
            LocationRecord::findOne($this->id)?->delete();
        }
        $this->deactivateLostBlackouts();
        parent::afterDelete();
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
