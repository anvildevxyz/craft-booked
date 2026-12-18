<?php

namespace anvildev\booked\elements;

use anvildev\booked\Booked;
use anvildev\booked\elements\db\BookableResourceQuery;
use anvildev\booked\records\ResourceRecord;
use anvildev\booked\traits\HasElementPermissions;
use anvildev\booked\traits\HasEnabledStatus;
use anvildev\booked\validators\LegacyElementRules;
use Craft;
use craft\base\Element;
use craft\elements\actions\Delete;
use craft\elements\actions\SetStatus;
use craft\elements\ElementCollection;
use craft\elements\User;
use CraftCms\RulesetValidation\Attributes\Ruleset;

/**
 * A bookable resource: a room, a station or a piece of equipment (#147).
 *
 * `quantity` is the number of identical units in the pool, for example three
 * projectors. A booking reserves units of a resource, never a named unit.
 *
 * The class is not called `Resource` because `resource` is a soft-reserved
 * word in PHP. Everywhere else (table, handle, labels) the name is "resource".
 *
 * Not localized: services must query it with `siteId('*')`.
 */
#[Ruleset(LegacyElementRules::class)]
class BookableResource extends Element
{
    use \anvildev\booked\elements\traits\ScopesBlackoutDates;
    use HasEnabledStatus;
    use HasElementPermissions;

    public int $quantity = 1;
    public ?int $locationId = null;

    public static function displayName(): string
    {
        return Craft::t('booked', 'element.resource');
    }

    public static function pluralDisplayName(): string
    {
        return Craft::t('booked', 'element.resources');
    }

    public static function refHandle(): ?string
    {
        return 'bookedResource';
    }

    public static function gqlTypeNameByContext(mixed $context): string
    {
        return 'BookedResource';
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

    /** @return BookableResourceQuery */
    public static function find(): BookableResourceQuery
    {
        return new BookableResourceQuery(static::class);
    }

    protected static function defineActions(?string $source = null): array
    {
        return [SetStatus::class, Delete::class];
    }

    protected static function defineSources(string $context): array
    {
        return [['key' => '*', 'label' => Craft::t('booked', 'element.allResources'), 'defaultSort' => ['title', 'asc']]];
    }

    protected static function defineTableAttributes(): array
    {
        return [
            'quantity' => ['label' => Craft::t('booked', 'labels.quantity')],
            'location' => ['label' => Craft::t('booked', 'labels.location')],
            'dateCreated' => ['label' => Craft::t('app', 'Date Created')],
        ];
    }

    protected static function defineDefaultTableAttributes(string $source): array
    {
        return ['title', 'quantity', 'location'];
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
                'label' => Craft::t('booked', 'labels.quantity'),
                'orderBy' => 'booked_resources.quantity',
                'attribute' => 'quantity',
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
        if ($attribute === 'location') {
            $location = $this->getLocation();
            return $location ? \craft\helpers\Html::encode((string)$location->title) : '';
        }

        return parent::attributeHtml($attribute);
    }

    protected function permissionKey(): string
    {
        return 'booked-manageResources';
    }

    protected function defineRules(): array
    {
        // No parent::defineRules(): Craft 6's Element has none. The legacy
        // bridge (LegacyElementRules) adds the base element rules itself.
        return [
            [['quantity'], 'required'],
            [['quantity'], 'integer', 'min' => 1],
            [['locationId'], 'integer'],
        ];
    }

    protected function cpEditUrl(): ?string
    {
        return 'booked/resources/' . $this->id;
    }

    // Craft 6-only: see Location::getErrors(). Without this override the
    // legacy defineRules() bridge silently drops every validation error.
    public function getErrors(?string $attribute = null): array
    {
        return $attribute === null ? $this->errors()->getMessages() : $this->errors()->get($attribute);
    }

    public function getLocation(): ?Location
    {
        return $this->locationId
            ? Location::find()->siteId('*')->id($this->locationId)->status(null)->one()
            : null;
    }

    /**
     * Tell the CP's delete dialog (Craft 5.10+) why a resource cannot go.
     * Craft's Delete action ignores the result of beforeDelete(), so without a
     * blocker the user would only see a generic "Couldn't delete" message.
     */
    public static function deletionBlockers(ElementCollection $elements, bool $hardDelete): array
    {
        return array_merge(
            parent::deletionBlockers($elements, $hardDelete),
            [new \anvildev\booked\elements\deletionblockers\ResourceBookingsBlocker($elements, $hardDelete)],
        );
    }

    /**
     * Refuse to delete a resource that future bookings still hold. This is the
     * server-side guard; it also covers Craft versions before 5.10, deletes
     * from code, and the console.
     * Without the resource, nothing would stop those units being double-booked.
     */
    public function beforeDelete(): bool
    {
        if (!parent::beforeDelete()) {
            return false;
        }

        $held = Booked::getInstance()->getResources()->countFutureHoldingBookings((int)$this->id);
        if ($held > 0) {
            $message = Craft::t('booked', 'resource.deleteBlocked', ['count' => $held]);
            $this->addError('id', $message);
            Craft::warning("Refused to delete resource {$this->id}: {$held} future booking(s) hold it", __METHOD__);
            return false;
        }

        $this->rememberScopedBlackouts();

        return true;
    }

    public function afterSave(bool $isNew): void
    {
        $record = $isNew ? new ResourceRecord() : (ResourceRecord::findOne($this->id)
            ?? throw new \Exception('Invalid resource ID: ' . $this->id));
        if ($isNew) {
            $record->id = (int)$this->id;
        }

        $record->quantity = $this->quantity;
        $record->locationId = $this->locationId;
        $record->save(false);

        parent::afterSave($isNew);
    }

    public function afterDelete(): void
    {
        $this->deactivateLostBlackouts();
        parent::afterDelete();
    }
}
