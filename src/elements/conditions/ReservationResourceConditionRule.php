<?php

namespace anvildev\booked\elements\conditions;

use anvildev\booked\elements\BookableResource;
use anvildev\booked\elements\Reservation;
use Craft;
use craft\base\conditions\BaseElementSelectConditionRule;
use craft\base\ElementInterface;
use craft\elements\conditions\ElementConditionRuleInterface;
use craft\elements\db\ElementQueryInterface;

class ReservationResourceConditionRule extends BaseElementSelectConditionRule implements ElementConditionRuleInterface
{
    public function getLabel(): string
    {
        return Craft::t('booked', 'element.resource');
    }

    protected function elementType(): string
    {
        return BookableResource::class;
    }

    public function getExclusiveQueryParams(): array
    {
        return ['resourceId'];
    }

    public function modifyQuery(ElementQueryInterface $query): void
    {
        $query->resourceId($this->getElementIds());
    }

    public function matchElement(ElementInterface $element): bool
    {
        /** @var Reservation $element */
        return $this->matchValue(array_column($element->getReservedResources(), 'id'));
    }
}
