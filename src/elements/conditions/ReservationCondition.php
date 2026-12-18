<?php

namespace anvildev\booked\elements\conditions;

use craft\elements\conditions\ElementCondition;

class ReservationCondition extends ElementCondition
{
    protected function selectableConditionRules(): array
    {
        return array_merge(parent::selectableConditionRules(), [
            ReservationServiceConditionRule::class,
            ReservationEmployeeConditionRule::class,
            ReservationLocationConditionRule::class,
            ReservationResourceConditionRule::class,
            ReservationEventDateConditionRule::class,
            ReservationBookingDateConditionRule::class,
        ]);
    }
}
